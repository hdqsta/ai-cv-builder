<?php

namespace Tests\Feature;

use App\Models\CvBlock;
use App\Models\CvDocument;
use App\Models\CvSection;
use App\Services\CvComposer\BlockOrderSuggester;
use App\Services\CvComposer\CvDocumentImporter;
use App\Services\CvComposer\HtmlCvParser;
use App\Services\CvComposer\PdfCvParser;
use App\Services\TextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** CV Composer phase 2 (PDF import, split/merge) and phase 3 (block bank, JD order suggestion). */
class CvComposerPdfAndBankTest extends TestCase
{
    use RefreshDatabase;

    private function pdfText(): string
    {
        return file_get_contents(base_path('tests/fixtures/composer_cv_sample_pdf.txt'));
    }

    private function importHtmlFixture(string $name = 'Dev'): CvDocument
    {
        $html = file_get_contents(base_path('tests/fixtures/composer_cv_sample.html'));

        return app(CvDocumentImporter::class)->import(app(HtmlCvParser::class)->parse($html), $name);
    }

    private function section(CvDocument $document, string $type): CvSection
    {
        return $document->sections()->where('type', $type)->firstOrFail();
    }

    public function test_pdf_parser_finds_sections_items_and_wrapped_lines(): void
    {
        $parsed = app(PdfCvParser::class)->parse($this->pdfText());

        $this->assertSame('Budi Contoh', $parsed['header']['name']);
        $this->assertSame('Junior Web Developer · Laravel / PHP', $parsed['header']['headline']);
        $this->assertCount(1, $parsed['header']['contact']);

        $this->assertSame(
            [['summary', 1], ['experience', 1], ['project', 2], ['education', 2], ['other', 1], ['certification', 2], ['skills', 3]],
            array_map(fn ($s) => [$s['type'], count($s['blocks'])], $parsed['sections'])
        );

        [, $experience, $projects, $education, , , $skills] = $parsed['sections'];

        $job = $experience['blocks'][0];
        $this->assertSame(['PT Satu Contoh', 'Jul 2025 – Des 2025', 'Staf Administrasi Proyek (Magang)'], [$job['title'], $job['date'], $job['subtitle']]);
        $this->assertCount(2, $job['body']['bullets']);
        $this->assertStringEndsWith('hasil pekerjaan di lapangan.', $job['body']['bullets'][0]);

        $this->assertSame('Aplikasi Antrean Klinik', $projects['blocks'][1]['title']);
        $this->assertSame('PHP, JavaScript', $projects['blocks'][1]['stack']);

        // "IPA" is a short capitalised line, not a heading.
        $this->assertSame('IPA', $education['blocks'][1]['subtitle']);

        $this->assertSame('Backend', $skills['blocks'][0]['title']);
        $this->assertSame('PHP, Laravel, MySQL, REST API, Postman', $skills['blocks'][0]['body']['paragraph']);
        $this->assertSame('Pengujian & Dokumentasi', $skills['blocks'][1]['body']['paragraph']);
    }

    public function test_pdf_parser_keeps_every_character_of_the_text(): void
    {
        $text = $this->pdfText();
        $parsed = app(PdfCvParser::class)->parse($text);

        $all = $parsed['header']['name'] . $parsed['header']['headline'] . implode('', $parsed['header']['contact']);
        foreach ($parsed['sections'] as $section) {
            $all .= $section['heading'];
            foreach ($section['blocks'] as $b) {
                $all .= $b['title'] . $b['date'] . $b['subtitle'] . $b['stack'] . ($b['body']['paragraph'] ?? '') . implode('', $b['body']['bullets'] ?? []);
            }
        }

        $strip = fn (string $s) => preg_replace('/\s+/u', '', $s);
        $this->assertSame($strip($text), $strip($all));
    }

    public function test_pdf_import_route_stores_source_text(): void
    {
        $this->mock(TextExtractor::class, fn ($mock) => $mock->shouldReceive('extract')->once()->andReturn($this->pdfText()));

        $this->post(route('composer.import'), [
            'cv_file' => UploadedFile::fake()->createWithContent('CV-Contoh.pdf', '%PDF-1.4 fake'),
        ])->assertRedirect();

        $document = CvDocument::firstOrFail();
        $this->assertSame('pdf', $document->source_type);
        $this->assertNull($document->source_html);
        $this->assertSame($this->pdfText(), $document->source_text);
        $this->assertSame(7, $document->sections()->count());
    }

    public function test_pdf_without_headings_is_refused(): void
    {
        $this->mock(TextExtractor::class, fn ($mock) => $mock->shouldReceive('extract')->andReturn(''));

        $this->post(route('composer.import'), [
            'cv_file' => UploadedFile::fake()->createWithContent('scan.pdf', '%PDF-1.4 fake'),
        ])->assertSessionHas('error');

        $this->assertSame(0, CvDocument::count());
    }

    public function test_split_moves_bullets_into_a_new_block_below(): void
    {
        $document = $this->importHtmlFixture();
        $projects = $this->section($document, 'project');
        [$first, $second] = $projects->blocks->all();
        $first->update(['body' => ['bullets' => ['Satu.', 'Proyek Baru', 'Dua.', 'Tiga.']]]);

        $this->post(route('composer.blocks.split', $first), ['at' => 1, 'promote_title' => 1])->assertSessionHasNoErrors();

        $blocks = $projects->fresh()->blocks;
        $this->assertCount(4, $blocks);
        $this->assertSame(['Satu.'], $blocks[0]->body['bullets']);
        $this->assertSame('Proyek Baru', $blocks[1]->title);
        $this->assertSame(['Dua.', 'Tiga.'], $blocks[1]->body['bullets']);
        $this->assertSame($second->id, $blocks[2]->id);

        $this->post(route('composer.blocks.split', $blocks[1]), ['at' => 2])->assertSessionHasErrors('at');
        $this->post(route('composer.blocks.split', $blocks[0]), ['at' => 1])->assertSessionHas('error');
        $this->assertCount(4, $projects->fresh()->blocks);
    }

    public function test_merge_appends_the_next_block_without_losing_text(): void
    {
        $document = $this->importHtmlFixture();
        $skills = $this->section($document, 'skills');
        [$backend, $frontend, $tools] = $skills->blocks->all();

        $this->post(route('composer.blocks.merge', $backend))->assertSessionHas('success');

        $merged = $backend->fresh();
        $this->assertSame('PHP, Laravel, MySQL Frontend HTML, CSS, JavaScript', $merged->body['paragraph']);
        $this->assertNull(CvBlock::find($frontend->id));

        $experience = $this->section($document, 'experience');
        [$job1, $job2] = $experience->blocks->all();
        $this->post(route('composer.blocks.merge', $job1));
        $this->assertSame(
            ['CV Dua Contoh', 'Jan 2024 – Mar 2024', 'Web Developer (Freelance)', 'Membangun halaman katalog produk dengan Laravel.'],
            array_slice($job1->fresh()->body['bullets'], 2)
        );

        $this->post(route('composer.blocks.merge', $tools))->assertSessionHas('error');
    }

    public function test_block_bank_copies_a_block_from_another_document(): void
    {
        $dev = $this->importHtmlFixture('Dev');
        $ops = $this->importHtmlFixture('Ops');
        $source = $this->section($dev, 'project')->blocks->first();
        $target = $this->section($ops, 'project');
        $target->blocks->first()->delete();

        $this->post(route('composer.sections.copy-block', $target), ['source_block_id' => $source->id])->assertSessionHasNoErrors();

        $copy = $target->fresh()->blocks->last();
        $this->assertNotSame($source->id, $copy->id);
        $this->assertSame($source->title, $copy->title);
        $this->assertSame($source->body, $copy->body);
        $this->assertSame(3, $this->section($dev, 'project')->blocks()->count());

        $this->get(route('composer.edit', $ops))->assertOk()->assertSee('Ambil blok dari dokumen lain');
    }

    public function test_suggester_ranks_by_job_description_overlap_and_keeps_ties_in_order(): void
    {
        $document = $this->importHtmlFixture();
        $projects = $this->section($document, 'project')->blocks;
        [$gudang, $klinik, $portfolio] = $projects->all();

        $rows = app(BlockOrderSuggester::class)->suggest($projects, 'Dicari PHP developer, paham JavaScript dan antrean real-time.');
        $this->assertSame([$klinik->id, $gudang->id, $portfolio->id], array_column($rows, 'id'));
        $this->assertContains('javascript', $rows[0]['matches']);

        $tie = app(BlockOrderSuggester::class)->suggest($projects, 'tidak ada yang cocok');
        $this->assertSame([$gudang->id, $klinik->id, $portfolio->id], array_column($tie, 'id'));

        $this->assertSame(['next.js', 'c#'], BlockOrderSuggester::terms('Next.js, C#, dan 2 tahun'));
    }

    public function test_suggest_route_only_suggests_and_never_calls_an_api(): void
    {
        Http::fake();
        $document = $this->importHtmlFixture();
        $projects = $this->section($document, 'project');
        $before = $projects->blocks->pluck('id')->all();

        $this->post(route('composer.sections.suggest', $projects), ['job_description' => 'Butuh HTML CSS'])
            ->assertSessionHas('suggestion', fn ($s) => $s['section_id'] === $projects->id && $s['rows'][0]['id'] === end($before));

        $this->assertSame($before, $projects->fresh()->blocks->pluck('id')->all());
        Http::assertNothingSent();
    }
}
