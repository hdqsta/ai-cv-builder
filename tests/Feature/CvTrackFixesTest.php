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

        Profile::create(['name' => 'Budi', 'email' => 'h@example.com', 'phone' => '1', 'location' => 'Kota Contoh', 'summary' => 'Bio', 'links' => []]);
        Education::create(['institution' => 'Politeknik Contoh', 'degree' => 'D3 Manajemen Informatika', 'start_date' => '2021-01-01']);
        Skill::create(['name' => 'MySQL', 'category' => 'Database']);

        $this->experience = Experience::create(['company' => 'PT Contoh Logistik', 'position' => 'Staf Operasional Gudang', 'start_date' => '2025-01-01', 'end_date' => '2025-12-01', 'track' => 'ops']);
        $this->experience->bulletPoints()->create(['content' => 'Melaporkan status muat secara real-time kepada supervisor.', 'order' => 0]);

        foreach (['SIPANTAU', 'Tagihanku', 'ArsipKu'] as $name) {
            $project = Project::create(['name' => $name, 'tech_stack' => ['Laravel']]);
            $extra = $name === 'ArsipKu' ? ' dengan antrean pemrosesan multi-worker' : '';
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
                'source_id' => (string) $this->experience->id, 'company' => 'PT Contoh Logistik', 'position' => 'Staf Operasional Gudang',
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

        $this->assertSame(['SIPANTAU', 'Tagihanku'], array_column($raw['tailored_cv']['projects'], 'name'));
        $this->assertSame('ArsipKu', $raw['meta']['projects_capped'][0]['name']);
        $this->assertNotEmpty(array_filter($raw['warnings'], fn ($w) => str_contains($w, 'dipangkas otomatis: ArsipKu')));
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
        $this->assertNotEmpty(array_filter($cv->tailored_cv_raw['warnings'], fn ($w) => str_contains($w, 'ArsipKu')));
    }

    // ---- 3. summary competence claims -------------------------------------

    private const QUEUE_SUMMARY = 'Lulusan D3 Manajemen Informatika dengan pengalaman pelaporan status real-time dan manajemen antrean kerja.';

    private function summaryClaimWarnings(GeneratedCv $cv): array
    {
        return array_values(array_filter($cv->refresh()->tailored_cv_raw['warnings'], fn ($w) => str_starts_with($w, 'Summary memuat kompetensi')));
    }

    public function test_summary_competence_only_backed_by_a_dropped_project_is_warned_not_blocked(): void
    {
        // Session #66 shape: "antrean" exists only in ArsipKu, which is not in the CV.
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
        $this->fakeGemini($this->aiPayload(self::QUEUE_SUMMARY)); // dev keeps ArsipKu in the CV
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

    // ---- 4. "Mulai AI Tailoring Now" button --------------------------------

    public function test_start_button_is_a_plain_post_form_without_disabled_state(): void
    {
        $cv = $this->makeSession('ops');
        $html = $this->get(route('tailoring.review', $cv))->assertOk()->getContent();

        $this->assertSame(1, preg_match(
            '#<form action="' . preg_quote(route('tailoring.generate', $cv), '#') . '" method="POST" data-busy-form>\s*<input type="hidden" name="_token"[^>]*>\s*<button type="submit"([^>]*)>\s*Mulai AI Tailoring Now#',
            $html,
            $m
        ), 'start button must be a normal submit inside a CSRF POST form');
        $this->assertStringNotContainsString('disabled', $m[1]);
        $this->assertStringContainsString("addEventListener('pageshow', reset)", $html);
    }

    public function test_repeat_generate_while_a_run_is_in_flight_does_not_call_the_ai_again(): void
    {
        config(['services.gemini.key' => 'mock']);
        $cv = $this->makeSession('ops', ['status' => CvStatus::Tailoring]);

        $this->post(route('tailoring.generate', $cv))
            ->assertRedirect(route('tailoring.review', $cv))
            ->assertSessionHas('error');
        $this->assertSame(CvStatus::Tailoring, $cv->refresh()->status);
        $this->assertNull($cv->tailored_cv_raw);

        $this->post(route('tailoring.promote', $cv))->assertSessionHas('error');
        $this->assertSame(CvStatus::Tailoring, $cv->refresh()->status);
    }

    public function test_stale_tailoring_status_can_be_retried(): void
    {
        config(['services.gemini.key' => 'mock']);
        $cv = $this->makeSession('ops', ['status' => CvStatus::Tailoring]);
        GeneratedCv::whereKey($cv->id)->update(['updated_at' => now()->subMinutes(10)]); // crashed run

        $this->post(route('tailoring.generate', $cv))->assertRedirect(route('tailoring.review', $cv));
        $this->assertSame(CvStatus::Review, $cv->refresh()->status);
    }
}
