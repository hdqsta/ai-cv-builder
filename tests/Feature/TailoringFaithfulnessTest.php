<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Models\Project;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class TailoringFaithfulnessTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private Experience $experience;
    private string $projBulletId;
    private string $projBulletId2;
    private string $expBulletId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.key' => 'test-key',
            'services.gemini.keys' => ['test-key'],
        ]);

        $this->project = Project::create(['name' => 'SIMONA', 'tech_stack' => ['Laravel', 'MySQL']]);
        $this->projBulletId = (string) $this->project->bulletPoints()->create([
            'content' => 'Implemented unit tests for the parsing logic.', 'order' => 1,
        ])->id;
        $this->projBulletId2 = (string) $this->project->bulletPoints()->create([
            'content' => 'Built a dashboard that tracks 250 service activations.', 'order' => 2,
        ])->id;

        $this->experience = Experience::create([
            'company' => 'PT Contoh', 'position' => 'Staf Magang', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01',
        ]);
        $this->expBulletId = (string) $this->experience->bulletPoints()->create([
            'content' => 'Memverifikasi dokumen BAST dengan akses level read-only.', 'order' => 1,
        ])->id;
    }

    private function masterProfile(): array
    {
        return app(\App\Services\MasterProfileFormatter::class)->toTailoringPayload()['master_profile'];
    }

    private function cvOutput(string $summary, string $projBullet, ?string $projBullet2 = null, ?string $expBullet = null): array
    {
        return [
            'headline' => 'Backend Developer',
            'gaps' => [],
            'suggestions' => [],
            'tailored_cv' => [
                'summary' => $summary,
                'experiences' => [[
                    'source_id' => (string) $this->experience->id,
                    'company' => 'PT Contoh',
                    'position' => 'Staf Magang',
                    'start_date' => '2025-01-01',
                    'end_date' => '2025-06-01',
                    'bullet_points' => [[
                        'source_bullet_id' => $this->expBulletId,
                        'content' => $expBullet ?? 'Memverifikasi dokumen BAST dengan akses level read-only.',
                    ]],
                ]],
                'education' => [],
                'skills_highlighted' => [],
                'projects' => [[
                    'source_id' => (string) $this->project->id,
                    'name' => 'SIMONA',
                    'tech_stack' => ['Laravel', 'MySQL'],
                    'bullet_points' => array_values(array_filter([
                        ['source_bullet_id' => $this->projBulletId, 'content' => $projBullet],
                        $projBullet2 !== null ? ['source_bullet_id' => $this->projBulletId2, 'content' => $projBullet2] : null,
                    ])),
                ]],
            ],
        ];
    }

    private function geminiReply(array $payload): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]]];
    }

    private function newSession(): GeneratedCv
    {
        return GeneratedCv::create([
            'job_description' => 'Backend Developer: Laravel, REST API, dokumentasi teknis, unit testing.',
            'target_position' => 'Backend Developer',
            'status' => CvStatus::Pending,
            'output_language' => 'en',
        ]);
    }

    private function invokeEngine(string $method, ...$args)
    {
        $engine = app(TailoringEngine::class);

        return (new ReflectionMethod($engine, $method))->invoke($engine, ...$args);
    }

    // ---- Rule 1: prompt ----------------------------------------------------

    public function test_prompt_forbids_verb_drift_and_lists_banned_generic_phrases(): void
    {
        $prompt = $this->invokeEngine('buildSystemPrompt', ['experiences' => [], 'education' => [], 'skills' => [], 'projects' => []], 'JD', 'en');

        $this->assertStringContainsString('NO VERB / ACTIVITY DRIFT', $prompt);
        $this->assertStringContainsString('"documented", "designed", "led", "managed"', $prompt);
        $this->assertStringContainsString('Documented and implemented unit tests', $prompt);
        $this->assertStringContainsString('"proven ability", "proven track record", "highly motivated", "eager to contribute"', $prompt);
        $this->assertStringContainsString('SAME bullet they came from', $prompt);

        $projectPrompt = $this->invokeEngine('buildProjectTailoringPrompt', [['id' => '1', 'name' => 'X', 'bullet_points' => []]], 'JD', 'en');
        $this->assertStringContainsString('NO VERB DRIFT', $projectPrompt);
        $this->assertStringContainsString('proven ability', $projectPrompt);
    }

    // ---- Rule 2: single automatic retry -----------------------------------

    public function test_generic_phrase_triggers_exactly_one_retry_with_location_in_correction(): void
    {
        $bad = $this->cvOutput(
            'Informatics graduate with proven ability in Laravel.',
            'Implemented unit tests for the parsing logic.'
        );
        $good = $this->cvOutput(
            'Informatics graduate who built Laravel applications.',
            'Implemented unit tests for the parsing logic.'
        );

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        Http::assertSentCount(2);
        $correction = Http::recorded()[1][0]->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('CORRECTION ROUND', $correction);
        $this->assertStringContainsString('[summary] "proven ability"', $correction);

        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertSame('Informatics graduate who built Laravel applications.', $cv->tailored_cv_raw['tailored_cv']['summary']);
        $this->assertSame([], $cv->tailored_cv_raw['warnings']);
        $this->assertTrue($cv->tailored_cv_raw['meta']['faithfulness_retry']['applied']);
    }

    public function test_retry_never_loops_and_remaining_issues_become_warnings(): void
    {
        $bad = $this->cvOutput('Informatics graduate with a proven track record.', 'Implemented unit tests for the parsing logic.');

        // Always bad: only 2 calls may be made (original + ONE retry), even though a 3rd reply is queued.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($bad)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        Http::assertSentCount(2);
        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertStringContainsString('proven track record', implode(' | ', $cv->tailored_cv_raw['warnings']));
        $this->assertFalse($cv->tailored_cv_raw['meta']['faithfulness_retry']['applied']);
    }

    public function test_clean_output_is_not_retried(): void
    {
        $good = $this->cvOutput('Informatics graduate who built Laravel applications.', 'Implemented unit tests for the parsing logic.');

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiReply($good))]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);

        Http::assertSentCount(1);
        $this->assertArrayNotHasKey('faithfulness_retry', $cv->refresh()->tailored_cv_raw['meta']);
    }

    public function test_failed_retry_keeps_first_output_with_warnings(): void
    {
        $bad = $this->cvOutput('Informatics graduate with proven ability.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push('not json at all', 200),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);
        $cv->refresh();

        $this->assertEquals(CvStatus::Review, $cv->status);
        $this->assertStringContainsString('proven ability', implode(' | ', $cv->tailored_cv_raw['warnings']));
    }

    // ---- Rule 3: verb drift -----------------------------------------------

    public function test_verb_drift_flags_new_sensitive_verbs_and_documentation_claims(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Documented and implemented unit tests, ensuring documentation of parsing logic.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringContainsString('Verb drift', $warnings);
        $this->assertStringContainsString('"documented"', $warnings);
        $this->assertStringContainsString('projects[SIMONA] bullet #' . $this->projBulletId, $warnings);
    }

    public function test_verb_drift_ignores_verbs_already_in_source_and_plain_rewording(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Wrote unit tests covering the parsing logic.',
            'Built a dashboard tracking 250 service activations.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));
        $this->assertStringNotContainsString('Verb drift', $warnings);

        // The source already contains "Built": a sensitive verb present in the source is allowed
        $this->project->bulletPoints()->whereKey($this->projBulletId)->update(['content' => 'Documented API endpoints and tests.']);
        $out2 = $this->cvOutput('Informatics graduate.', 'Documented the API endpoints and tests.');
        $this->assertStringNotContainsString(
            'Verb drift',
            implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out2, 'en'))
        );
    }

    public function test_verb_drift_triggers_the_retry(): void
    {
        $bad = $this->cvOutput('Informatics graduate.', 'Documented and implemented unit tests.');
        $good = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiReply($bad))
                ->push($this->geminiReply($good)),
        ]);

        $cv = $this->newSession();
        app(TailoringEngine::class)->generate($cv);

        Http::assertSentCount(2);
        $this->assertStringNotContainsString('Verb drift', implode(' | ', $cv->refresh()->tailored_cv_raw['warnings']));
    }

    // ---- Rule 4: numbers must stay in their source bullet -----------------

    public function test_number_in_a_different_bullet_than_its_source_is_flagged(): void
    {
        // 250 belongs to bullet 2, but the output puts it into bullet 1.
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for 250 parsing cases.',
            'Built a dashboard that tracks 250 service activations.'
        );

        $warnings = $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en');
        $joined = implode(' | ', $warnings);

        $this->assertStringContainsString("'250'", $joined);
        $this->assertStringContainsString('bullet #' . $this->projBulletId . ')', $joined);
        $this->assertStringContainsString('berasal dari bullet lain', $joined);

        // 250 in its own bullet stays clean
        $clean = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.', 'Built a dashboard tracking 250 service activations.');
        $this->assertStringNotContainsString("'250'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $clean, 'en')));
    }

    public function test_number_qualifier_percent_must_match_source_context(): void
    {
        // Source says "250 service activations"; output turns it into 250%.
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for the parsing logic.',
            'Built a dashboard that raised activations by 250%.'
        );

        $this->assertStringContainsString("'250%'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en')));
    }

    // ---- Follow-up: extended verb list ------------------------------------

    public function test_extended_sensitive_verbs_are_flagged_when_absent_from_source(): void
    {
        $cases = [
            'ensured' => 'Ensured the unit tests cover the parsing logic.',
            'ensuring' => 'Implemented unit tests, ensuring the parsing logic works.',
            'improved' => 'Improved unit tests for the parsing logic.',
            'enhanced' => 'Enhanced unit tests for the parsing logic.',
            'streamlined' => 'Streamlined unit tests for the parsing logic.',
            'increased' => 'Increased unit tests for the parsing logic.',
            'accelerated' => 'Accelerated unit tests for the parsing logic.',
            'spearheaded' => 'Spearheaded unit tests for the parsing logic.',
            'delivered' => 'Delivered unit tests for the parsing logic.',
            'memastikan' => 'Memastikan unit test untuk logika parsing berjalan.',
        ];

        foreach ($cases as $verb => $bullet) {
            $out = $this->cvOutput('Informatics graduate.', $bullet);
            $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

            $this->assertStringContainsString('Verb drift', $warnings, "'{$verb}' should be flagged");
            $this->assertStringContainsString('"' . $verb . '"', $warnings);
        }
    }

    public function test_extended_verbs_respect_word_kinship_with_the_source(): void
    {
        // Source (Indonesian) already carries the related concept, so the English verb is supported.
        $this->project->bulletPoints()->whereKey($this->projBulletId)->update([
            'content' => 'Menjamin dan meningkatkan kecepatan pengujian, lalu menyerahkan hasilnya ke tim.',
        ]);

        $out = $this->cvOutput('Informatics graduate.', 'Ensured and improved testing speed, then delivered results to the team.');
        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringNotContainsString('Verb drift', $warnings);
    }

    // ---- Follow-up: small numbers with unit words -------------------------

    public function test_small_number_with_unit_word_is_flagged_when_not_in_source(): void
    {
        $out = $this->cvOutput(
            'Informatics graduate.',
            'Implemented unit tests for the parsing logic.',
            null,
            'Memverifikasi dokumen BAST dengan 4 levels of access.'
        );

        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $out, 'en'));

        $this->assertStringContainsString("'4'", $warnings);
        $this->assertStringContainsString('tidak ada di source bullet', $warnings);
        $this->assertStringContainsString('bullet #' . $this->expBulletId, $warnings);

        foreach (['5 user', '7 tahap', '3 modules', '2 roles', '6 dokumen', '9 projects'] as $phrase) {
            $o = $this->cvOutput('Informatics graduate.', "Implemented {$phrase} for the parsing logic.");
            $this->assertStringContainsString(
                '\'' . explode(' ', $phrase)[0] . '\'',
                implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $o, 'en')),
                "'{$phrase}' should be flagged"
            );
        }
    }

    public function test_small_number_is_clean_when_present_in_source_or_without_unit_or_a_year_or_date(): void
    {
        // Present in its own source bullet.
        $this->experience->bulletPoints()->whereKey($this->expBulletId)->update([
            'content' => 'Memverifikasi dokumen BAST dengan 4 level akses.',
        ]);
        $inSource = $this->cvOutput('Informatics graduate.', 'Implemented unit tests for the parsing logic.', null, 'Verified BAST documents across 4 levels of access.');
        $this->assertStringNotContainsString("'4'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $inSource, 'en')));

        // Small number without a unit word keeps being ignored (as before).
        $noUnit = $this->cvOutput('Informatics graduate.', 'Implemented 3 parsing tests.');
        $this->assertStringNotContainsString("'3'", implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $noUnit, 'en')));

        // Years and date parts are ignored even next to a unit word.
        $dates = $this->cvOutput('Informatics graduate.', 'Delivered the 2025 project and a 2025-01-01 project.');
        $warnings = implode(' | ', $this->invokeEngine('checkFaithfulness', $this->masterProfile(), $dates, 'en'));
        $this->assertStringNotContainsString("'2025'", $warnings);
        $this->assertStringNotContainsString("'01'", $warnings);
    }
}
