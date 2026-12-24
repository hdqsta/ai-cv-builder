<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\GeneratedCv;
use App\Models\Profile;
use App\Services\TailoringEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MockGuardAndExportTest extends TestCase
{
    use RefreshDatabase;

    private string $saveDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->saveDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cvb-export-' . uniqid();
        mkdir($this->saveDir, 0777, true);
        config(['services.cv_export.save_dir' => $this->saveDir]);

        Profile::create([
            'name' => 'Hatta Siddiq',
            'email' => 'hatta@example.com',
            'phone' => '+628123456789',
            'location' => 'Jakarta',
            'summary' => 'Bio',
            'links' => [],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->saveDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->saveDir);

        parent::tearDown();
    }

    private function finalizedSession(array $overrides = [], ?array $tailored = null): GeneratedCv
    {
        return GeneratedCv::create(array_merge([
            'job_description' => 'Kami mencari Backend Engineer yang berpengalaman untuk merancang aplikasi web dengan Laravel.',
            'status' => CvStatus::Review,
            'tailored_cv_raw' => ['tailored_cv' => ['summary' => 'Raw']],
            'tailored_cv_final' => ['tailored_cv' => $tailored ?? [
                'summary' => 'Ringkasan final.',
                'experiences' => [],
                'education' => [],
                'skills_highlighted' => [],
                'projects' => [],
            ]],
        ], $overrides));
    }

    // ---- is_mock flag ------------------------------------------------------

    public function test_mock_generation_sets_the_is_mock_flag(): void
    {
        config(['services.gemini.key' => 'mock']);

        $cv = GeneratedCv::create([
            'job_description' => 'Kami mencari Backend Engineer yang berpengalaman untuk merancang aplikasi web dengan Laravel.',
            'status' => CvStatus::Pending,
        ]);

        app(TailoringEngine::class)->generate($cv);

        $this->assertTrue($cv->refresh()->is_mock);
    }

    public function test_real_generation_keeps_is_mock_false(): void
    {
        config(['services.gemini.key' => 'real-key', 'services.gemini.keys' => ['real-key']]);

        $payload = ['headline' => 'Dev', 'gaps' => [], 'suggestions' => [], 'tailored_cv' => [
            'summary' => 'Lulusan D3 yang membangun aplikasi Laravel.', 'experiences' => [], 'education' => [],
            'skills_highlighted' => [], 'projects' => [],
        ]];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]],
        ])]);

        $cv = GeneratedCv::create([
            'job_description' => 'Kami mencari Backend Engineer yang berpengalaman untuk merancang aplikasi web dengan Laravel.',
            'status' => CvStatus::Pending,
            'is_mock' => true, // stale flag from an earlier mock run must be reset
        ]);

        app(TailoringEngine::class)->generate($cv);

        $this->assertFalse($cv->refresh()->is_mock);
    }

    // ---- Mock blocking -----------------------------------------------------

    public function test_review_page_shows_red_mock_banner_and_disables_downloads(): void
    {
        $cv = $this->finalizedSession(['is_mock' => true]);

        $response = $this->get(route('tailoring.review', $cv));

        $response->assertOk();
        $response->assertSee('MOCK RESULT');
        $response->assertSee('data-mock-banner', false);
        $response->assertSee('aria-disabled="true"', false);
        $response->assertDontSee('href="' . route('tailoring.pdf', $cv) . '"', false);
        $response->assertDontSee('href="' . route('tailoring.docx', $cv) . '"', false);
    }

    public function test_non_mock_review_page_has_download_links_and_no_banner(): void
    {
        $cv = $this->finalizedSession();

        $response = $this->get(route('tailoring.review', $cv));

        $response->assertOk();
        $response->assertDontSee('data-mock-banner', false);
        $response->assertSee('href="' . route('tailoring.pdf', $cv) . '"', false);
        $response->assertSee('href="' . route('tailoring.docx', $cv) . '"', false);
    }

    public function test_pdf_and_docx_endpoints_return_409_for_mock_sessions(): void
    {
        $cv = $this->finalizedSession(['is_mock' => true]);

        $this->get(route('tailoring.pdf', $cv))->assertStatus(409)->assertSee('MOCK RESULT');
        $this->get(route('tailoring.docx', $cv))->assertStatus(409)->assertSee('MOCK RESULT');

        $this->getJson(route('tailoring.pdf', $cv) . '?save=x&format=json')
            ->assertStatus(409)
            ->assertJson(['is_mock' => true])
            ->assertJsonPath('error', fn ($m) => str_contains($m, 'MOCK RESULT'));

        $this->assertSame([], glob($this->saveDir . DIRECTORY_SEPARATOR . '*'));
    }

    // ---- format=json -------------------------------------------------------

    public function test_pdf_format_json_saves_file_and_returns_metadata(): void
    {
        $cv = $this->finalizedSession();

        $response = $this->get(route('tailoring.pdf', $cv) . '?save=cv-test&format=json');

        $response->assertOk();
        $response->assertJsonStructure(['path', 'size_bytes', 'pages', 'is_mock', 'warnings']);
        $response->assertJson(['is_mock' => false, 'warnings' => []]);

        $path = $response->json('path');
        $this->assertSame($this->saveDir . DIRECTORY_SEPARATOR . 'cv-test.pdf', $path);
        $this->assertFileExists($path);
        $this->assertSame(filesize($path), $response->json('size_bytes'));
        $this->assertGreaterThanOrEqual(1, $response->json('pages'));
        $this->assertStringStartsWith('%PDF', file_get_contents($path));
    }

    public function test_pdf_without_format_json_keeps_the_old_download_behaviour(): void
    {
        $cv = $this->finalizedSession();

        $response = $this->get(route('tailoring.pdf', $cv) . '?save=cv-old');

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertFileExists($this->saveDir . DIRECTORY_SEPARATOR . 'cv-old.pdf');
    }

    public function test_json_without_save_returns_null_path(): void
    {
        $cv = $this->finalizedSession();

        $this->get(route('tailoring.pdf', $cv) . '?format=json')
            ->assertOk()
            ->assertJson(['path' => null]);
    }

    // ---- Size / page warnings ---------------------------------------------

    public function test_warns_when_pdf_exceeds_size_limit(): void
    {
        config(['services.cv_export.max_bytes' => 500]);
        $cv = $this->finalizedSession();

        $response = $this->get(route('tailoring.pdf', $cv) . '?format=json');

        $response->assertOk();
        $this->assertStringContainsString('melebihi batas', implode(' ', $response->json('warnings')));
    }

    public function test_warns_when_pdf_has_more_than_two_pages_and_review_shows_it(): void
    {
        $bullets = [];
        for ($i = 1; $i <= 120; $i++) {
            $bullets[] = ['source_bullet_id' => (string) $i, 'content' => "Poin proyek nomor {$i} yang cukup panjang untuk memenuhi baris halaman PDF dengan teks tambahan agar halaman bertambah."];
        }

        $cv = $this->finalizedSession([], [
            'summary' => 'Ringkasan final.',
            'experiences' => [],
            'education' => [],
            'skills_highlighted' => [],
            'projects' => [['source_id' => '1', 'name' => 'Proyek Panjang', 'tech_stack' => ['Laravel'], 'bullet_points' => $bullets]],
        ]);

        $response = $this->get(route('tailoring.pdf', $cv) . '?format=json');

        $response->assertOk();
        $this->assertGreaterThan(2, $response->json('pages'));
        $this->assertStringContainsString('halaman', implode(' ', $response->json('warnings')));

        // The review page surfaces the stored warning from the last export.
        $this->get(route('tailoring.review', $cv))
            ->assertOk()
            ->assertSee('Peringatan PDF')
            ->assertSee('data-pdf-warnings', false);
    }

    public function test_small_pdf_has_no_warnings(): void
    {
        $cv = $this->finalizedSession();

        $this->get(route('tailoring.pdf', $cv) . '?format=json')->assertOk()->assertJson(['warnings' => []]);
        $this->get(route('tailoring.review', $cv))->assertDontSee('data-pdf-warnings', false);
    }
}
