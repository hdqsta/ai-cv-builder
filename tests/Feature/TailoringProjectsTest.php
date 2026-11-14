<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\GeneratedCv;
use App\Models\Project;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * tailorProjects(): retry, bullet limits, safe fallback and sanitizer. Gemini is always faked.
 */
class TailoringProjectsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private string $b1;
    private string $b2;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => 'test-key', 'services.gemini.keys' => ['test-key']]);

        $this->project = Project::create(['name' => 'SIMONA', 'tech_stack' => ['Laravel', 'MySQL']]);
        $this->b1 = (string) $this->project->bulletPoints()->create(['content' => 'Implemented unit tests for the parsing logic.', 'order' => 1])->id;
        $this->b2 = (string) $this->project->bulletPoints()->create(['content' => 'Built a dashboard that tracks 250 service activations.', 'order' => 2])->id;
    }

    private function masterProjects(): array
    {
        return app(\App\Services\MasterProfileFormatter::class)->toTailoringPayload()['master_profile']['projects'];
    }

    private function newSession(): GeneratedCv
    {
        return GeneratedCv::create([
            'job_description' => 'Technical Writer: dokumentasi API, UML, PRD.',
            'status' => CvStatus::Review,
            'output_language' => 'en',
            'tailored_cv_raw' => ['tailored_cv' => ['summary' => 'Raw']],
        ]);
    }

    /** Gemini reply for one project with the given [source_bullet_id => content] bullets. */
    private function reply(array $bullets, ?array $techStack = null): array
    {
        $payload = ['projects' => [[
            'source_id' => (string) $this->project->id,
            'name' => 'SIMONA',
            'tech_stack' => $techStack ?? ['Laravel', 'MySQL'],
            'bullet_points' => array_map(
                fn ($id, $content) => ['source_bullet_id' => (string) $id, 'content' => $content],
                array_keys($bullets),
                array_values($bullets)
            ),
        ]]];

        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]]];
    }

    private function fakeSequence(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $body) {
            $sequence->push($body);
        }
        Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);
    }

    private function contents(array $projects): array
    {
        return array_column($projects[0]['bullet_points'], 'content');
    }

    // ---- Retry ------------------------------------------------------------

    public function test_retry_fixes_verb_drift_in_projects_and_records_meta(): void
    {
        $this->fakeSequence(
            $this->reply([
                $this->b1 => 'Documented and implemented unit tests for the parsing logic.',
                $this->b2 => 'Built a dashboard that tracks 250 service activations.',
            ]),
            $this->reply([
                $this->b1 => 'Implemented unit tests for the parsing logic.',
                $this->b2 => 'Built a dashboard that tracks 250 service activations.',
            ])
        );

        $cv = $this->newSession();
        $projects = app(TailoringEngine::class)->tailorProjects($cv, $this->masterProjects());

        Http::assertSentCount(2);
        $correction = Http::recorded()[1][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('CORRECTION ROUND', $correction);
        $this->assertStringContainsString('[projects[SIMONA] bullet #' . $this->b1 . '] "documented"', $correction);

        $this->assertSame(
            ['Implemented unit tests for the parsing logic.', 'Built a dashboard that tracks 250 service activations.'],
            $this->contents($projects)
        );

        $meta = $cv->refresh()->tailored_cv_raw['meta']['projects_faithfulness_retry'][(string) $this->project->id];
        $this->assertTrue($meta['attempted']);
        $this->assertTrue($meta['applied']);
        $this->assertSame(1, $meta['skor_before']);
        $this->assertSame(0, $meta['skor_after']);
        $this->assertArrayNotHasKey('reason', $meta);
    }

    public function test_clean_projects_are_not_retried(): void
    {
        $this->fakeSequence($this->reply([
            $this->b1 => 'Wrote unit tests covering the parsing logic.',
            $this->b2 => 'Built a dashboard that tracks 250 service activations.',
        ]));

        $cv = $this->newSession();
        app(TailoringEngine::class)->tailorProjects($cv, $this->masterProjects());

        Http::assertSentCount(1);
        $meta = $cv->refresh()->tailored_cv_raw['meta']['projects_faithfulness_retry'][(string) $this->project->id];
        $this->assertFalse($meta['attempted']);
    }

    public function test_retry_is_rejected_when_not_better_and_reason_is_recorded(): void
    {
        $this->fakeSequence(
            $this->reply([
                $this->b1 => 'Documented unit tests for the parsing logic.', // verb_drift = 1
                $this->b2 => 'Built a dashboard that tracks 250 service activations.',
            ]),
            $this->reply([
                $this->b1 => 'Documented unit tests for the parsing logic.',
                $this->b2 => 'Built a dashboard tracking 250 activations with proven track record.', // + generic = 3
            ])
        );

        $cv = $this->newSession();
        $projects = app(TailoringEngine::class)->tailorProjects($cv, $this->masterProjects());

        $meta = $cv->refresh()->tailored_cv_raw['meta']['projects_faithfulness_retry'][(string) $this->project->id];
        $this->assertFalse($meta['applied']);
        $this->assertSame('not_better', $meta['reason']);
        $this->assertSame(1, $meta['skor_before']);
        $this->assertSame(1, $meta['skor_after']);
        $this->assertStringContainsString('Documented unit tests', $this->contents($projects)[0]);
    }

    // ---- Bullet limits ------------------------------------------------------

    public function test_prompt_states_the_bullet_limit_and_unique_source_rule(): void
    {
        $this->fakeSequence($this->reply([
            $this->b1 => 'Wrote unit tests covering the parsing logic.',
            $this->b2 => 'Built a dashboard that tracks 250 service activations.',
        ]));

        app(TailoringEngine::class)->tailorProjects($this->newSession(), $this->masterProjects());

        $prompt = Http::recorded()[0][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('BULLET LIMIT', $prompt);
        $this->assertStringContainsString('AT MOST as many bullets as the source project has', $prompt);
        $this->assertStringContainsString('only ONCE per project', $prompt);
        $this->assertStringNotContainsString('Keep at most 4 bullets', $prompt);
    }

    public function test_bullet_count_never_exceeds_the_source_even_when_the_retry_also_overshoots(): void
    {
        // 2 source bullets; AI answers with 4 (two without a source id, one duplicate source).
        $inflated = ['candidates' => [['content' => ['parts' => [['text' => json_encode(['projects' => [[
            'source_id' => (string) $this->project->id,
            'name' => 'SIMONA',
            'tech_stack' => ['Laravel'],
            'bullet_points' => [
                ['source_bullet_id' => $this->b1, 'content' => 'Wrote unit tests covering the parsing logic.'],
                ['source_bullet_id' => $this->b2, 'content' => 'Built a dashboard that tracks 250 service activations.'],
                ['source_bullet_id' => '', 'content' => 'Extra invented bullet without a source.'],
                ['source_bullet_id' => $this->b1, 'content' => 'Second bullet reusing the same source.'],
            ],
        ]]])]]]]]];

        $this->fakeSequence($inflated, $inflated);

        $cv = $this->newSession();
        $projects = app(TailoringEngine::class)->tailorProjects($cv, $this->masterProjects());

        Http::assertSentCount(2); // structural problems trigger the single retry
        $this->assertCount(2, $projects[0]['bullet_points']);
        $this->assertSame([$this->b1, $this->b2], array_column($projects[0]['bullet_points'], 'source_bullet_id'));
        $this->assertSame(['Laravel'], $projects[0]['tech_stack']);
    }

    public function test_duplicate_source_bullet_id_is_rejected_and_retried(): void
    {
        $dup = $this->reply([$this->b1 => 'Wrote unit tests covering the parsing logic.']);
        $decoded = json_decode($dup['candidates'][0]['content']['parts'][0]['text'], true);
        $decoded['projects'][0]['bullet_points'][] = ['source_bullet_id' => $this->b1, 'content' => 'Wrote more unit tests.'];
        $dup['candidates'][0]['content']['parts'][0]['text'] = json_encode($decoded);

        $good = $this->reply([
            $this->b1 => 'Wrote unit tests covering the parsing logic.',
            $this->b2 => 'Built a dashboard that tracks 250 service activations.',
        ]);

        $this->fakeSequence($dup, $good);

        $cv = $this->newSession();
        $projects = app(TailoringEngine::class)->tailorProjects($cv, $this->masterProjects());

        Http::assertSentCount(2);
        $correction = Http::recorded()[1][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('dipakai lebih dari satu kali', $correction);

        $meta = $cv->refresh()->tailored_cv_raw['meta']['projects_faithfulness_retry'][(string) $this->project->id];
        $this->assertTrue($meta['applied']);
        $this->assertSame(3, $meta['skor_before']); // structure = 3
        $this->assertSame(0, $meta['skor_after']);
        $this->assertCount(2, $projects[0]['bullet_points']);
        $this->assertSame([$this->b1, $this->b2], array_column($projects[0]['bullet_points'], 'source_bullet_id'));
    }
}
