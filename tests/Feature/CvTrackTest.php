<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\Education;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Models\Profile;
use App\Models\Project;
use App\Services\MasterProfileFormatter;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CvTrackTest extends TestCase
{
    use RefreshDatabase;

    private const JD = 'Kami mencari kandidat untuk posisi ini dengan pengalaman kerja yang relevan, teliti, dan siap bekerja dalam tim lintas fungsi.';

    protected function setUp(): void
    {
        parent::setUp();

        Profile::create(['name' => 'Budi', 'email' => 'h@example.com', 'phone' => '1', 'location' => 'Kota Contoh', 'summary' => 'Bio', 'links' => []]);

        foreach (['all' => 'Magang Contoh', 'dev' => 'Freelance Dev', 'ops' => 'PT Contoh Logistik'] as $track => $company) {
            $exp = Experience::create(['company' => $company, 'position' => 'Staf', 'start_date' => '2025-01-01', 'track' => $track]);
            $exp->bulletPoints()->create(['content' => "Bullet {$company}", 'order' => 0]);
        }
    }

    private function companies(?string $track): array
    {
        return array_column(app(MasterProfileFormatter::class)->toTailoringPayload($track)['master_profile']['experiences'], 'company');
    }

    private function prompt(string $lang, string $custom, ?string $track = null): string
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $profile = ['experiences' => [['id' => '1', 'company' => 'PT Contoh Logistik', 'position' => 'Staf', 'start_date' => '2025-01-01', 'end_date' => null, 'bullet_points' => [['id' => '1', 'content' => 'Shift malam']]]], 'education' => [['id' => '1', 'institution' => 'Politeknik Contoh', 'degree' => 'D3 Manajemen Informatika', 'notes' => 'IPK 3.50 / 4.00']], 'skills' => [], 'projects' => []];
        $engine = app(TailoringEngine::class);
        $args = [$profile, 'JD contoh: Backend Developer Laravel', $lang, $custom];
        if ($track !== null) {
            $args[] = $track;
        }

        return (new \ReflectionMethod($engine, 'buildSystemPrompt'))->invoke($engine, ...$args);
    }

    public function test_dev_track_excludes_ops_experiences(): void
    {
        $this->assertEqualsCanonicalizing(['Magang Contoh', 'Freelance Dev'], $this->companies('dev'));
    }

    public function test_ops_track_excludes_dev_experiences(): void
    {
        $this->assertEqualsCanonicalizing(['Magang Contoh', 'PT Contoh Logistik'], $this->companies('ops'));
    }

    public function test_all_experiences_appear_in_both_tracks_and_scoring_payload_is_filtered(): void
    {
        $this->assertContains('Magang Contoh', $this->companies('dev'));
        $this->assertContains('Magang Contoh', $this->companies('ops'));

        $scoring = app(MasterProfileFormatter::class)->toScoringPayloadFromMaster('ops')['tailored_cv_data']['experiences'];
        $this->assertEqualsCanonicalizing(['Magang Contoh', 'PT Contoh Logistik'], array_column($scoring, 'company'));
    }

    public function test_dev_prompt_is_byte_identical_to_pre_track_prompt(): void
    {
        // Fixtures were generated from the TailoringEngine before the track feature (commit 601b8d6),
        // then regenerated once to add the rule-11 "TRACEABLE CLAIMS ONLY" line (applies to both tracks).
        foreach (['id', 'en'] as $lang) {
            foreach (['plain' => '', 'custom' => 'Tambahkan semangat belajar'] as $tag => $custom) {
                $expected = file_get_contents(base_path("tests/fixtures/dev_prompt_{$lang}_{$tag}.txt"));
                $this->assertSame($expected, $this->prompt($lang, $custom, 'dev'), "dev {$lang} {$tag}");
                $this->assertSame($expected, $this->prompt($lang, $custom), "default {$lang} {$tag}");
            }
        }
    }

    public function test_ops_prompt_contains_ops_block_and_keeps_anti_fabrication_rules(): void
    {
        $prompt = $this->prompt('id', '', 'ops');

        $this->assertStringContainsString('17. OPS / SUPPORT TRACK', $prompt);
        $this->assertStringContainsString('AT MOST 2 projects', $prompt);
        $this->assertStringContainsString('kerja shift termasuk shift malam', $prompt);
        $this->assertStringContainsString('NOC Staff', $prompt);
        $this->assertStringContainsString('REPLACES the development-role parts', $prompt);
        // dev-oriented rules and anti-fabrication rules stay in the prompt
        $this->assertStringContainsString('for a development role', $prompt);
        $this->assertStringContainsString('NO JOB TITLE FABRICATION', $prompt);
        $this->assertStringContainsString('UNMATCHED JD REQUIREMENTS MUST GO TO "gaps"', $prompt);

        $this->assertStringContainsString('SOP compliance', $this->prompt('en', '', 'ops'));
    }

    public function test_store_saves_track_and_defaults_to_dev(): void
    {
        $base = ['job_description' => self::JD, 'target_position' => 'IT Support', 'output_language' => 'id', 'ai_model' => array_key_first(GeneratedCv::AI_MODELS)];

        $this->post(route('tailoring.store'), $base + ['track' => 'ops'])->assertRedirect();
        $this->assertSame('ops', GeneratedCv::latest('id')->first()->track);

        $this->post(route('tailoring.store'), $base)->assertRedirect();
        $this->assertSame('dev', GeneratedCv::latest('id')->first()->track);

        $this->post(route('tailoring.store'), $base + ['track' => 'qa'])->assertSessionHasErrors('track');
    }

    public function test_refine_and_retailor_use_the_stored_track(): void
    {
        config(['services.gemini.key' => 'mock']);
        Education::create(['institution' => 'Politeknik Contoh', 'degree' => 'D3', 'start_date' => '2020-01-01']);
        $project = Project::create(['name' => 'SIPANTAU', 'tech_stack' => ['Laravel']]);
        $project->bulletPoints()->create(['content' => 'Built monitoring', 'order' => 0]);

        $cv = GeneratedCv::create(['job_description' => self::JD, 'target_position' => 'IT Support', 'track' => 'ops', 'status' => CvStatus::Review]);

        $this->post(route('tailoring.refine', $cv), ['custom_instructions' => 'Lebih ringkas'])->assertRedirect();
        $companies = array_column($cv->refresh()->tailored_cv_raw['tailored_cv']['experiences'], 'company');
        $this->assertEqualsCanonicalizing(['Magang Contoh', 'PT Contoh Logistik'], $companies);

        // Retailor must load the master profile with the session track, not the default.
        $this->partialMock(MasterProfileFormatter::class, function ($mock) {
            $mock->shouldReceive('toTailoringPayload')->with('ops')->atLeast()->once()->passthru();
            $mock->shouldReceive('toTailoringPayload')->with(\Mockery::not('ops'))->never();
        });

        $cv->update(['tailored_cv_final' => ['tailored_cv' => ['summary' => 'x', 'experiences' => [], 'projects' => [['source_id' => (string) $project->id, 'name' => 'SIPANTAU', 'bullet_points' => []]]]]]);
        $this->post(route('tailoring.projects.retailor', $cv))->assertRedirect();
    }
}
