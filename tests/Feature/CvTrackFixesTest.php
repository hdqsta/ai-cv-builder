<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\Education;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Models\Profile;
use App\Models\Project;
use App\Models\Skill;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CvTrackFixesTest extends TestCase
{
    use RefreshDatabase;

    private const JD = 'Kami mencari IT Support yang teliti untuk membantu operasional harian dan koordinasi dengan tim lintas fungsi.';

    /** @var array<int, Project> */
    private array $projects = [];

    private Experience $experience;

    protected function setUp(): void
    {
        parent::setUp();

        Profile::create(['name' => 'Hatta', 'email' => 'h@example.com', 'phone' => '1', 'location' => 'Palembang', 'summary' => 'Bio', 'links' => []]);
        Education::create(['institution' => 'Polsri', 'degree' => 'D3 Manajemen Informatika', 'start_date' => '2021-01-01']);
        Skill::create(['name' => 'MySQL', 'category' => 'Database']);

        $this->experience = Experience::create(['company' => 'KAI Services', 'position' => 'Coal Loading Inspector', 'start_date' => '2025-01-01', 'end_date' => '2025-12-01', 'track' => 'ops']);
        $this->experience->bulletPoints()->create(['content' => 'Melaporkan status muat secara real-time kepada supervisor.', 'order' => 0]);

        foreach (['SIMONA', 'Prebilling', 'DocSort'] as $name) {
            $project = Project::create(['name' => $name, 'tech_stack' => ['Laravel']]);
            $extra = $name === 'DocSort' ? ' dengan antrean pemrosesan multi-worker' : '';
            $project->bulletPoints()->create(['content' => "Membangun sistem {$name} berbasis Laravel{$extra}.", 'order' => 0]);
            $this->projects[] = $project->load('bulletPoints');
        }
    }

    private function aiPayload(string $summary = 'Lulusan D3 Manajemen Informatika dengan pengalaman pelaporan status real-time.'): array
    {
        $bullet = $this->experience->bulletPoints()->first();

        return ['headline' => 'IT Support', 'gaps' => [], 'suggestions' => [], 'tailored_cv' => [
            'summary' => $summary,
            'experiences' => [[
                'source_id' => (string) $this->experience->id, 'company' => 'KAI Services', 'position' => 'Coal Loading Inspector',
                'start_date' => '2025-01-01', 'end_date' => '2025-12-01',
                'bullet_points' => [['source_bullet_id' => (string) $bullet->id, 'content' => $bullet->content]],
            ]],
            'education' => [],
            'skills_highlighted' => [['category' => 'Database', 'skills' => ['MySQL']]],
            'projects' => array_map(fn (Project $p) => [
                'source_id' => (string) $p->id, 'name' => $p->name, 'tech_stack' => ['Laravel'],
                'bullet_points' => [['source_bullet_id' => (string) $p->bulletPoints->first()->id, 'content' => $p->bulletPoints->first()->content]],
            ], $this->projects),
        ]];
    }

    private function fakeGemini(array $payload): void
    {
        config(['services.gemini.key' => 'real-key', 'services.gemini.keys' => ['real-key']]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]],
        ])]);
    }

    private function makeSession(string $track, array $extra = []): GeneratedCv
    {
        return GeneratedCv::create(array_merge([
            'job_description' => self::JD, 'target_position' => 'IT Support', 'track' => $track,
            'status' => CvStatus::Pending, 'output_language' => 'id',
        ], $extra));
    }

    // ---- 2. ops project cap ------------------------------------------------

    public function test_ops_generation_keeps_first_two_projects_and_warns(): void
    {
        $this->fakeGemini($this->aiPayload());
        $cv = $this->makeSession('ops');

        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        $this->assertSame(['SIMONA', 'Prebilling'], array_column($raw['tailored_cv']['projects'], 'name'));
        $this->assertSame('DocSort', $raw['meta']['projects_capped'][0]['name']);
        $this->assertNotEmpty(array_filter($raw['warnings'], fn ($w) => str_contains($w, 'dipangkas otomatis: DocSort')));
    }

    public function test_dev_generation_keeps_three_projects(): void
    {
        $this->experience->update(['track' => 'all']); // an ops-only experience would be rejected as a fabricated id
        $this->fakeGemini($this->aiPayload());
        $cv = $this->makeSession('dev');

        app(TailoringEngine::class)->generate($cv);
        $raw = $cv->refresh()->tailored_cv_raw;

        $this->assertCount(3, $raw['tailored_cv']['projects']);
        $this->assertArrayNotHasKey('projects_capped', $raw['meta']);
    }

    public function test_mock_refine_and_retailor_respect_the_ops_cap(): void
    {
        config(['services.gemini.key' => 'mock']);
        $cv = $this->makeSession('ops', ['status' => CvStatus::Review]);

        // refine (and promote) go through generate(); mock generation lists every master project
        $this->post(route('tailoring.refine', $cv), ['custom_instructions' => 'Lebih ringkas'])->assertRedirect();
        $this->assertCount(2, $cv->refresh()->tailored_cv_raw['tailored_cv']['projects']);

        // a saved final version with 3 projects is trimmed when re-tailored
        $final = $this->aiPayload()['tailored_cv'];
        $cv->update(['tailored_cv_final' => ['tailored_cv' => $final]]);
        $this->post(route('tailoring.projects.retailor', $cv))->assertRedirect();

        $cv->refresh();
        $this->assertCount(2, $cv->tailored_cv_final['tailored_cv']['projects']);
        $this->assertNotEmpty(array_filter($cv->tailored_cv_raw['warnings'], fn ($w) => str_contains($w, 'DocSort')));
    }

    // ---- 3. summary competence claims -------------------------------------

    private const QUEUE_SUMMARY = 'Lulusan D3 Manajemen Informatika dengan pengalaman pelaporan status real-time dan manajemen antrean kerja.';

    private function summaryClaimWarnings(GeneratedCv $cv): array
    {
        return array_values(array_filter($cv->refresh()->tailored_cv_raw['warnings'], fn ($w) => str_starts_with($w, 'Summary memuat kompetensi')));
    }

    public function test_summary_competence_only_backed_by_a_dropped_project_is_warned_not_blocked(): void
    {
        // Session #66 shape: "antrean" exists only in DocSort, which is not in the CV.
        $this->fakeGemini($this->aiPayload(self::QUEUE_SUMMARY));
        $cv = $this->makeSession('ops');

        app(TailoringEngine::class)->generate($cv);

        $this->assertSame(CvStatus::Review, $cv->refresh()->status);
        $this->assertCount(1, $this->summaryClaimWarnings($cv));
        $this->assertStringContainsString('"antrean"', $this->summaryClaimWarnings($cv)[0]);
        Http::assertSentCount(1); // warning only: no correction retry
    }

    public function test_summary_competence_backed_by_a_used_project_is_not_warned(): void
    {
        $this->experience->update(['track' => 'all']);
        $this->fakeGemini($this->aiPayload(self::QUEUE_SUMMARY)); // dev keeps DocSort in the CV
        $cv = $this->makeSession('dev');

        app(TailoringEngine::class)->generate($cv);

        $this->assertSame([], $this->summaryClaimWarnings($cv));
    }

    public function test_summary_competence_absent_from_master_is_warned_with_synonyms(): void
    {
        $engine = app(TailoringEngine::class);
        $method = new \ReflectionMethod($engine, 'unsupportedSummaryCompetences');
        $master = ['skills' => [['name' => 'MySQL']], 'experiences' => [], 'projects' => [], 'education' => []];

        $terms = $method->invoke($engine, $master, ['summary' => 'Berpengalaman troubleshooting jaringan, helpdesk, dan SLA.']);
        $this->assertSame(['troubleshooting', 'jaringan', 'helpdesk', 'sla'], $terms);

        // synonyms count as evidence; word boundaries avoid hits like "slack" or "translation"
        $master['skills'][] = ['name' => 'Computer Networking'];
        $this->assertSame([], $method->invoke($engine, $master, ['summary' => 'Paham jaringan; memakai Slack untuk translation.']));
    }
}
