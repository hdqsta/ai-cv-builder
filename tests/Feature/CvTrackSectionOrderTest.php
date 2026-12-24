<?php

namespace Tests\Feature;

use App\Enums\CvStatus;
use App\Models\GeneratedCv;
use App\Models\Profile;
use App\Services\DocxGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CvTrackSectionOrderTest extends TestCase
{
    use RefreshDatabase;

    // CvLocale headers for lang 'id'
    private const ORDER_DEV = ['RINGKASAN PROFIL', 'PROYEK UTAMA', 'PENGALAMAN KERJA', 'PENDIDIKAN', 'KEAHLIAN & KOMPETENSI'];
    private const ORDER_OPS = ['RINGKASAN PROFIL', 'PENGALAMAN KERJA', 'PROYEK UTAMA', 'PENDIDIKAN', 'KEAHLIAN & KOMPETENSI'];

    private function sample(): array
    {
        return require base_path('tests/fixtures/cv_track_sample.php');
    }

    private function profile(): Profile
    {
        return new Profile(['name' => 'Budi', 'email' => 'h@example.com', 'phone' => '1', 'location' => 'Kota Contoh', 'links' => []]);
    }

    private function pdfHtml(?string $track): string
    {
        $attrs = ['target_position' => 'IT Support'] + ($track ? ['track' => $track] : []);

        return view('pdf.cv-template', [
            'profile' => $this->profile(), 'certifications' => collect(), 'tailoredCv' => $this->sample(),
            'lang' => 'id', 'targetPosition' => 'IT Support', 'generatedCv' => new GeneratedCv($attrs),
        ])->render();
    }

    private function docxText(string $track): string
    {
        $path = app(DocxGeneratorService::class)->generate($this->profile(), collect(), $this->sample(), 'id', 'IT Support', $track);
        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($path);

        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($xml)));
    }

    private function assertHeadingOrder(array $expected, string $text): void
    {
        $positions = [];
        foreach ($expected as $heading) {
            $pos = strpos($text, $heading);
            $this->assertNotFalse($pos, "missing {$heading}");
            $positions[] = $pos;
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Section order: ' . implode(' > ', $expected));
    }

    public function test_pdf_dev_output_is_identical_to_pre_track_snapshot(): void
    {
        // Snapshot rendered from cv-template.blade.php before the section-order change.
        $expected = file_get_contents(base_path('tests/fixtures/pdf_dev_snapshot.html'));
        $squash = fn (string $html) => trim(preg_replace('/\s+/', ' ', $html));

        $this->assertSame($squash($expected), $squash($this->pdfHtml('dev')));
        $this->assertSame($squash($expected), $squash($this->pdfHtml(null)));
    }

    public function test_pdf_section_order_per_track(): void
    {
        $this->assertHeadingOrder(self::ORDER_DEV, html_entity_decode(strip_tags($this->pdfHtml('dev'))));
        $this->assertHeadingOrder(self::ORDER_OPS, html_entity_decode(strip_tags($this->pdfHtml('ops'))));
    }

    public function test_docx_section_order_per_track(): void
    {
        $this->assertHeadingOrder(self::ORDER_DEV, $this->docxText('dev'));
        $this->assertHeadingOrder(self::ORDER_OPS, $this->docxText('ops'));
    }

    public function test_pdf_and_docx_endpoints_follow_the_session_track(): void
    {
        Profile::create(['name' => 'Budi', 'email' => 'h@example.com', 'phone' => '1', 'location' => 'Kota Contoh', 'summary' => 'x', 'links' => []]);
        $cv = GeneratedCv::create([
            'job_description' => 'JD', 'target_position' => 'IT Support', 'status' => CvStatus::Review,
            'output_language' => 'id', 'track' => 'ops',
            'tailored_cv_raw' => ['tailored_cv' => $this->sample()],
            'tailored_cv_final' => ['tailored_cv' => $this->sample()],
        ]);

        $docx = $this->get(route('tailoring.docx', $cv))->assertOk();
        $file = $docx->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $zip->open($file);
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($zip->getFromName('word/document.xml'))));
        $zip->close();
        $this->assertHeadingOrder(self::ORDER_OPS, $text);

        $this->get(route('tailoring.pdf', $cv))->assertOk();
    }

    public function test_review_page_section_order_per_track(): void
    {
        $make = fn (string $track) => GeneratedCv::create([
            'job_description' => 'JD', 'target_position' => 'IT Support', 'status' => CvStatus::Review,
            'output_language' => 'id', 'track' => $track,
            'tailored_cv_raw' => ['tailored_cv' => $this->sample()],
        ]);

        $dev = $this->get(route('tailoring.review', $make('dev')))->assertOk()->getContent();
        $this->assertLessThan(strpos($dev, '3. Pengalaman Kerja'), strpos($dev, '2. Key Projects'));

        $ops = $this->get(route('tailoring.review', $make('ops')))->assertOk()->getContent();
        $this->assertNotFalse(strpos($ops, '2. Pengalaman Kerja'));
        $this->assertLessThan(strpos($ops, '3. Key Projects'), strpos($ops, '2. Pengalaman Kerja'));
        $this->assertSame(1, substr_count($ops, 'Pengalaman Kerja (Tailored Bullets)'));
    }
}
