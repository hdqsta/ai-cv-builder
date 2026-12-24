<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\Certification;
use App\Models\Education;
use App\Models\Experience;
use App\Models\GeneratedCv;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ConfirmModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_native_confirm_dialogs_remain_in_views(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $contents = File::get($file->getPathname());

            // window.confirm( / return confirm( / alert-style native dialogs; appConfirm( is the in-page helper.
            if (preg_match('/(?<![A-Za-z])(confirm|alert|prompt)\s*\(/', $contents)
                || preg_match('/\bon(?:click|submit)\s*=\s*["\'][^"\']*\bconfirm\b/i', $contents)) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Native browser dialogs found in: ' . implode(', ', $offenders));
    }

    public function test_layout_includes_the_global_confirm_modal_with_stable_hooks(): void
    {
        $html = $this->get(route('projects.index'))->assertOk()->getContent();

        $this->assertStringContainsString('id="confirm-modal"', $html);
        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('data-testid="confirm-cancel"', $html);
        $this->assertStringContainsString('data-testid="confirm-ok"', $html);
        $this->assertStringContainsString('window.appConfirm', $html);
    }

    public function test_delete_forms_use_data_confirm_with_the_original_messages(): void
    {
        Project::create(['name' => 'SIPANTAU', 'tech_stack' => ['Laravel']]);
        Certification::create(['name' => 'Laravel Certified', 'issuer' => 'Laravel LLC', 'year' => '2025']);
        Experience::create(['company' => 'PT Contoh', 'position' => 'Staf', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01']);
        Education::create(['institution' => 'Politeknik', 'degree' => 'D3', 'start_date' => '2021-01-01', 'end_date' => '2024-01-01']);

        $cases = [
            'projects.index' => 'Are you sure you want to delete this project?',
            'certifications.index' => 'Are you sure you want to delete this certification?',
            'experiences.index' => 'Are you sure you want to delete this experience?',
            'education.index' => 'Are you sure you want to delete this education entry?',
        ];

        foreach ($cases as $route => $message) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('data-confirm="' . $message . '"', false)
                ->assertDontSee('onsubmit=', false);
        }
    }

    public function test_review_page_uses_data_confirm_for_retailor_and_clear_prompt(): void
    {
        Project::create(['name' => 'SIPANTAU', 'tech_stack' => ['Laravel']]);

        $cv = GeneratedCv::create([
            'job_description' => 'Kami mencari Staf IT yang menguasai troubleshooting perangkat dan dokumentasi teknis.',
            'status' => CvStatus::Review,
            'custom_instructions' => 'Fokus pada Laravel',
            'tailored_cv_raw' => ['tailored_cv' => [
                'summary' => 'Ringkasan', 'experiences' => [], 'education' => [], 'skills_highlighted' => [],
                'projects' => [['source_id' => '1', 'name' => 'SIPANTAU', 'tech_stack' => ['Laravel'],
                    'bullet_points' => [['source_bullet_id' => '1', 'content' => 'Poin proyek.']]]],
            ]],
        ]);

        $this->get(route('tailoring.review', $cv))
            ->assertOk()
            ->assertSee('data-confirm="AI akan men-tailor ulang SEMUA key project (terjemah + sesuaikan dengan JD). Editan yang belum disimpan akan hilang. Lanjutkan?"', false)
            ->assertSee('data-confirm="AI akan men-tailor ulang TANPA prompt tambahan dan hasil sebelumnya akan diganti. Lanjutkan?"', false)
            ->assertSee('AI akan men-tailor ulang CV ini dan versi final yang sudah tersimpan akan diganti. Lanjutkan?', false)
            ->assertSee('window.appConfirm(', false);
    }
}
