<?php

namespace Tests\Feature;

use App\Http\Controllers\CvComposerController;
use App\Models\CvBlock;
use App\Models\CvDocument;
use App\Models\CvSection;
use App\Services\CvComposer\CvDocumentImporter;
use App\Services\CvComposer\HtmlCvParser;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CvComposerTest extends TestCase
{
    use RefreshDatabase;

    // 1x1 transparent PNG
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private function fixtureHtml(): string
    {
        return file_get_contents(base_path('tests/fixtures/composer_cv_sample.html'));
    }

    private function importFixture(string $name = 'Dev'): CvDocument
    {
        $html = $this->fixtureHtml();

        return app(CvDocumentImporter::class)->import(app(HtmlCvParser::class)->parse($html), $name, 'composer_cv_sample.html', $html);
    }

    private function block(CvDocument $document, string $title): CvBlock
    {
        return CvBlock::whereIn('cv_section_id', $document->sections()->pluck('id'))->where('title', $title)->firstOrFail();
    }

    public function test_parser_recognises_every_section_and_block_count(): void
    {
        $parsed = app(HtmlCvParser::class)->parse($this->fixtureHtml());

        $this->assertSame('Budi Contoh', $parsed['header']['name']);
        $this->assertSame('Junior Web Developer · Laravel / PHP', $parsed['header']['headline']);
        $this->assertCount(4, $parsed['header']['contact']);

        $summary = array_map(fn ($s) => [$s['type'], count($s['blocks'])], $parsed['sections']);
        $this->assertSame([
            ['summary', 1],
            ['experience', 2],
            ['project', 3],
            ['education', 1],
            ['certification', 2],
            ['other', 1],
            ['skills', 3],
        ], $summary);

        $experience = $parsed['sections'][1]['blocks'][0];
        $this->assertSame('PT Satu Contoh', $experience['title']);
        $this->assertSame('Jul 2025 – Des 2025', $experience['date']);
        $this->assertSame('Staf Administrasi Proyek (Magang)', $experience['subtitle']);
        $this->assertCount(2, $experience['body']['bullets']);

        $project = $parsed['sections'][2]['blocks'][0];
        $this->assertSame('Laravel · MySQL · Tailwind', $project['stack']);
        $this->assertNull($project['date']);

        $skill = $parsed['sections'][6]['blocks'][0];
        $this->assertSame(['Backend', 'PHP, Laravel, MySQL'], [$skill['title'], $skill['body']['paragraph']]);
    }

    public function test_parser_does_not_change_the_source_text(): void
    {
        $html = $this->fixtureHtml();
        $parsed = app(HtmlCvParser::class)->parse($html);

        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($dom);
        $strip = fn (string $s) => preg_replace('/\s+/u', '', $s);

        foreach ($parsed['sections'] as $i => $section) {
            $n = $i + 1;
            $sourceText = '';
            foreach ($xpath->query("//body/h2[{$n}]/following-sibling::*[not(self::h2)][count(preceding-sibling::h2) = {$n}]") as $node) {
                $sourceText .= $node->textContent;
            }

            $blockText = '';
            foreach ($section['blocks'] as $block) {
                $blockText .= $block['title'] . $block['date'] . $block['subtitle'] . $block['stack']
                    . ($block['body']['paragraph'] ?? '') . implode('', $block['body']['bullets'] ?? []);
            }

            $this->assertSame($strip($sourceText), $strip($blockText), "Teks section \"{$section['heading']}\" berubah.");
        }
    }

    public function test_stray_text_inside_an_item_is_kept_in_order(): void
    {
        $parse = fn (string $item) => app(HtmlCvParser::class)
            ->parse('<body><h2>Proyek</h2><div class="item">' . $item . '</div></body>')['sections'][0]['blocks'][0];

        $block = $parse('<div class="row"><span class="title">A</span><span>Remote</span></div><div class="sub">Peran</div>'
            . '<p>Teks <b>lepas</b> awal</p><ul><li><b>Satu</b> <b>dua</b></li><li>Induk <ul><li>anak</li></ul></li></ul><div class="sub">Sub kedua</div>akhir');
        $this->assertSame(['A', 'Peran'], [$block['title'], $block['subtitle']]);
        $this->assertSame(['Remote', 'Teks lepas awal', 'Satu dua', 'Induk anak', 'Sub kedua', 'akhir'], $block['body']['bullets']);

        $this->assertSame(['paragraph' => 'Satu. Dua.'], $parse('<div class="title">A</div><p>Satu.</p><p>Dua.</p>')['body']);
        $this->assertNull($parse('<div class="title">A</div>')['body']);
    }

    public function test_unknown_heading_is_kept_as_other(): void
    {
        $parsed = app(HtmlCvParser::class)->parse($this->fixtureHtml());
        $other = collect($parsed['sections'])->firstWhere('heading', 'Organisasi');

        $this->assertSame('other', $other['type']);
        $this->assertSame('Anggota Himpunan Mahasiswa Contoh (2023 – 2025).', $other['blocks'][0]['body']['paragraph']);
        $this->assertSame('project', HtmlCvParser::typeFor('  Proyek   Teknis '));
        $this->assertSame('experience', HtmlCvParser::typeFor('WORK EXPERIENCE'));
    }

    public function test_import_route_creates_document_sections_and_blocks(): void
    {
        $response = $this->post(route('composer.import'), [
            'cv_file' => UploadedFile::fake()->createWithContent('CV-Contoh-Dev.html', $this->fixtureHtml()),
        ]);

        $document = CvDocument::firstOrFail();
        $response->assertRedirect(route('composer.edit', $document));
        $this->assertSame('CV-Contoh-Dev', $document->name);
        $this->assertSame(7, CvSection::count());
        $this->assertSame(13, CvBlock::count());

        $this->get(route('composer.edit', $document))->assertOk()->assertSee('Sistem Inventaris Gudang');
    }

    public function test_import_is_atomic_when_it_fails_halfway(): void
    {
        $parsed = app(HtmlCvParser::class)->parse($this->fixtureHtml());
        $parsed['sections'][3]['type'] = null; // NOT NULL column: fails after earlier sections were written

        try {
            app(CvDocumentImporter::class)->import($parsed, 'Rusak');
            $this->fail('Import seharusnya gagal.');
        } catch (QueryException) {
        }

        $this->assertSame(0, CvDocument::count());
        $this->assertSame(0, CvSection::count());
        $this->assertSame(0, CvBlock::count());
    }

    public function test_reorder_rejects_ids_from_another_document(): void
    {
        $mine = $this->importFixture('A');
        $other = $this->importFixture('B');
        $mineIds = $mine->sections()->pluck('id')->all();
        $otherIds = $other->sections()->pluck('id')->all();

        $this->post(route('composer.reorder', $mine), ['section_order' => $otherIds])
            ->assertSessionHasErrors('section_order');

        $otherProject = $other->sections()->where('type', 'project')->first();
        $this->post(route('composer.reorder', $mine), [
            'section_id' => $otherProject->id,
            'block_order' => $otherProject->blocks()->pluck('id')->all(),
        ])->assertSessionHasErrors('block_order');

        // Incomplete order is refused too.
        $this->post(route('composer.reorder', $mine), ['section_order' => array_slice($mineIds, 1)])
            ->assertSessionHasErrors('section_order');

        $this->assertSame($mineIds, $mine->sections()->pluck('id')->all());

        // A valid full order is applied.
        $reversed = array_reverse($mineIds);
        $this->post(route('composer.reorder', $mine), ['section_order' => $reversed])->assertSessionHasNoErrors();
        $this->assertSame($reversed, $mine->sections()->pluck('id')->all());
    }

    public function test_pdf_skips_hidden_items_and_follows_db_order(): void
    {
        $document = $this->importFixture();
        $projects = $document->sections()->where('type', 'project')->first();
        [$gudang, $klinik, $portfolio] = $projects->blocks->all();

        $this->post(route('composer.reorder', $document), [
            'section_id' => $projects->id,
            'block_order' => [$portfolio->id, $gudang->id, $klinik->id],
        ])->assertSessionHasNoErrors();
        $this->patch(route('composer.blocks.update', $klinik), ['is_visible' => 0]);
        $this->patch(route('composer.sections.update', $document->sections()->where('type', 'other')->first()), ['is_visible' => 0]);

        $view = $this->view('pdf.composer-template', CvComposerController::pdfViewData($document->fresh()));
        $view->assertSeeInOrder(['Portofolio Pribadi', 'Sistem Inventaris Gudang']);
        $view->assertDontSee('Aplikasi Antrean Klinik');
        $view->assertDontSee('Organisasi');
        $view->assertSee('120+ dokumen');

        $response = $this->get(route('composer.pdf', $document));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertGreaterThanOrEqual(1, $document->fresh()->pdf_stats['pages']);
    }

    public function test_duplicate_is_a_full_independent_copy(): void
    {
        $original = $this->importFixture();

        $this->post(route('composer.duplicate', $original), ['name' => 'Dev - Perusahaan Contoh']);

        $copy = CvDocument::where('name', 'Dev - Perusahaan Contoh')->firstOrFail();
        $this->assertSame($original->id, $copy->parent_id);
        $this->assertSame($original->sections()->count(), $copy->sections()->count());
        $this->assertSame(
            $original->sections()->withCount('blocks')->pluck('blocks_count')->all(),
            $copy->sections()->withCount('blocks')->pluck('blocks_count')->all(),
        );

        $this->patch(route('composer.blocks.update', $this->block($copy, 'PT Satu Contoh')), [
            'title' => 'PT Satu Contoh (diedit)',
            'body_text' => "Bullet baru satu\nBullet baru dua",
        ]);
        $this->patch(route('composer.sections.update', $copy->sections()->first()), ['is_visible' => 0]);

        $edited = $this->block($copy, 'PT Satu Contoh (diedit)');
        $this->assertSame(['Bullet baru satu', 'Bullet baru dua'], $edited->body['bullets']);

        $untouched = $this->block($original, 'PT Satu Contoh');
        $this->assertCount(2, $untouched->body['bullets']);
        $this->assertStringContainsString('120+ dokumen', $untouched->body['bullets'][0]);
        $this->assertTrue($original->sections()->first()->is_visible);
    }

    public function test_photo_only_appears_when_show_photo_is_on(): void
    {
        Storage::fake('public');
        $document = $this->importFixture();

        $save = fn (array $extra) => $this->patch(route('composer.update', $document), ['name' => 'Dev', 'language' => 'id'] + $extra);
        $photo = fn () => UploadedFile::fake()->createWithContent('foto.png', base64_decode(self::PNG));

        $save(['photo' => $photo()])->assertSessionHasNoErrors();

        $document->refresh();
        Storage::disk('public')->assertExists($document->photo_path);
        $this->assertFalse($document->show_photo);

        $this->view('pdf.composer-template', CvComposerController::pdfViewData($document))->assertDontSee('data:image', false);

        $document->update(['show_photo' => true]);
        $this->view('pdf.composer-template', CvComposerController::pdfViewData($document))->assertSee('data:image/png;base64', false);

        // Saving without a file keeps the photo; a new file replaces it.
        $first = $document->photo_path;
        $save(['show_photo' => 1]);
        $this->assertSame($first, $document->fresh()->photo_path);
        $save(['show_photo' => 1, 'photo' => $photo()]);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($document->fresh()->photo_path);

        $save(['photo' => UploadedFile::fake()->create('cv.pdf', 10)])->assertSessionHasErrors('photo');
    }

    public function test_feature_never_calls_gemini_or_any_http_api(): void
    {
        Http::fake();
        Storage::fake('public');

        $this->post(route('composer.import'), [
            'cv_file' => UploadedFile::fake()->createWithContent('cv.html', $this->fixtureHtml()),
        ]);
        $document = CvDocument::firstOrFail();
        $this->get(route('composer.index'))->assertOk();
        $this->get(route('composer.edit', $document))->assertOk();
        $this->patch(route('composer.update', $document), ['name' => 'Ops', 'language' => 'en', 'show_photo' => 1, 'contact' => "a@example.test\n+62 800"]);
        $this->post(route('composer.duplicate', $document));
        $this->get(route('composer.pdf', $document))->assertOk();

        Http::assertNothingSent();
        $this->assertSame(['a@example.test', '+62 800'], $document->fresh()->header['contact']);
    }
}
