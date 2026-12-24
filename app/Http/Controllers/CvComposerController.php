<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCvDocumentRequest;
use App\Http\Requests\ReorderCvDocumentRequest;
use App\Http\Requests\UploadCvPhotoRequest;
use App\Models\CvBlock;
use App\Models\CvDocument;
use App\Models\CvSection;
use App\Services\CvComposer\BlockOrderSuggester;
use App\Services\CvComposer\CvDocumentDuplicator;
use App\Services\CvComposer\CvDocumentImporter;
use App\Services\CvComposer\HtmlCvParser;
use App\Services\CvComposer\PdfCvParser;
use App\Services\TextExtractor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * CV Composer: rearranges an existing CV (imported from the personal HTML template or a PDF) per application.
 * No Gemini/LLM calls anywhere in this flow.
 */
class CvComposerController extends Controller
{
    public function index()
    {
        $documents = CvDocument::withCount('sections')->latest()->get();

        return view('composer.index', compact('documents'));
    }

    public function import(ImportCvDocumentRequest $request, HtmlCvParser $htmlParser, PdfCvParser $pdfParser, TextExtractor $extractor, CvDocumentImporter $importer)
    {
        $file = $request->file('cv_file');
        $isPdf = strtolower($file->getClientOriginalExtension()) === 'pdf';
        $html = $text = null;

        try {
            if ($isPdf) {
                $text = $extractor->extract($file->getRealPath(), 'pdf');
                $parsed = $pdfParser->parse($text);
            } else {
                $html = file_get_contents($file->getRealPath());
                $parsed = $htmlParser->parse($html);
            }
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($parsed['sections'] === []) {
            return back()->with('error', $isPdf
                ? 'Tidak ada judul bagian (mis. RINGKASAN, PENGALAMAN) yang terbaca dari PDF ini. PDF hasil scan tidak bisa dibaca.'
                : 'Tidak ada section (<h2>) di file ini. Pastikan file dibuat dari template CV.');
        }

        $name = $request->input('name') ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $document = $importer->import($parsed, $name, $file->getClientOriginalName(), $html, $isPdf ? 'pdf' : 'html', $text);

        return redirect()->route('composer.edit', $document)->with('success', $isPdf
            ? 'CV diimport dari PDF. Cek pembagian blok; pakai "Pecah" dan "Gabung" bila ada yang salah.'
            : 'CV berhasil diimport.');
    }

    public function edit(CvDocument $document)
    {
        $document->load('sections.blocks');

        return view('composer.edit', [
            'document' => $document,
            'photoSrc' => self::photoDataUri($document),
            'hiddenBlocks' => $document->sections->sum(fn ($s) => $s->blocks->where('is_visible', false)->count()),
            // Block bank: sections of the other documents, by type, to copy blocks from.
            'bank' => CvSection::with(['blocks', 'document:id,name'])
                ->where('cv_document_id', '!=', $document->id)->orderBy('cv_document_id')->get()->groupBy('type'),
            'otherHeadlines' => CvDocument::whereKeyNot($document->id)->get()
                ->map(fn ($d) => $d->header['headline'] ?? null)->filter()->unique()->values(),
        ]);
    }

    public function update(Request $request, CvDocument $document)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'header_name' => ['nullable', 'string', 'max:255'],
            'headline' => ['nullable', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:2000'],
            'show_photo' => ['nullable', 'boolean'],
            'language' => ['required', 'in:id,en'],
        ]);

        $document->update([
            'name' => $data['name'],
            'header' => [
                'name' => $data['header_name'] ?? null,
                'headline' => $data['headline'] ?? null,
                'contact' => self::lines($data['contact'] ?? ''),
            ],
            'show_photo' => $request->boolean('show_photo'),
            'language' => $data['language'],
        ]);

        return back()->with('success', 'Dokumen disimpan.');
    }

    public function photo(UploadCvPhotoRequest $request, CvDocument $document)
    {
        $old = $document->photo_path;
        $document->update(['photo_path' => $request->file('photo')->store('cv-photos', 'public')]);

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return back()->with('success', 'Foto diunggah. Nyalakan "Tampilkan foto" untuk memakainya di PDF.');
    }

    public function reorder(ReorderCvDocumentRequest $request, CvDocument $document)
    {
        DB::transaction(function () use ($request) {
            [$model, $ids] = $request->has('section_order')
                ? [CvSection::class, $request->input('section_order')]
                : [CvBlock::class, $request->input('block_order')];

            foreach (array_values($ids) as $position => $id) {
                $model::whereKey($id)->update(['position' => $position]);
            }
        });

        return back();
    }

    public function updateBlock(Request $request, CvBlock $block)
    {
        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'stack' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_text' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'is_visible' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('body_text', $data)) {
            $text = (string) $data['body_text'];
            // Bullets stay bullets (one per line); everything else is one paragraph.
            $data['body'] = isset($block->body['bullets'])
                ? ['bullets' => self::lines($text)]
                : (trim($text) === '' ? null : ['paragraph' => trim($text)]);
            unset($data['body_text']);
        }

        $block->update($data);

        return back()->with('success', 'Blok disimpan.');
    }

    /** Moves bullets from #at onward into a new block right below; optionally the first moved bullet becomes its title. */
    public function splitBlock(Request $request, CvBlock $block)
    {
        $bullets = $block->body['bullets'] ?? [];
        $data = $request->validate([
            'at' => ['required', 'integer', 'min:1', 'max:' . max(1, count($bullets) - 1)],
            'promote_title' => ['nullable', 'boolean'],
        ]);
        if (count($bullets) < 2) {
            return back()->with('error', 'Blok ini tidak punya cukup bullet untuk dipecah.');
        }

        DB::transaction(function () use ($block, $bullets, $data, $request) {
            $moved = array_slice($bullets, $data['at']);
            $title = $request->boolean('promote_title') ? array_shift($moved) : null;

            CvBlock::where('cv_section_id', $block->cv_section_id)->where('position', '>', $block->position)->increment('position');
            $block->update(['body' => ['bullets' => array_slice($bullets, 0, $data['at'])]]);
            $block->section->blocks()->create([
                'title' => $title,
                'body' => $moved ? ['bullets' => $moved] : null,
                'position' => $block->position + 1,
            ]);
        });

        return back()->with('success', 'Blok dipecah.');
    }

    /** Appends the next block's text to this one and removes it. Nothing is dropped: its title/date/etc. become text. */
    public function mergeBlock(CvBlock $block)
    {
        $next = CvBlock::where('cv_section_id', $block->cv_section_id)
            ->where('position', '>', $block->position)->orderBy('position')->first();
        if (! $next) {
            return back()->with('error', 'Tidak ada blok di bawahnya untuk digabung.');
        }

        $pieces = array_values(array_filter([
            $next->title, $next->date, $next->subtitle, $next->stack, $next->body['paragraph'] ?? null,
            ...($next->body['bullets'] ?? []),
        ], fn ($p) => $p !== null && $p !== ''));

        $body = $block->body ?? [];
        if (isset($body['bullets']) || isset($next->body['bullets'])) {
            $own = $body['bullets'] ?? (isset($body['paragraph']) ? [$body['paragraph']] : []);
            $body = ['bullets' => array_merge($own, $pieces)];
        } else {
            $body = ['paragraph' => trim(($body['paragraph'] ?? '') . ' ' . implode(' ', $pieces))];
        }

        DB::transaction(function () use ($block, $next, $body) {
            $block->update(['body' => $body]);
            $next->delete();
        });

        return back()->with('success', 'Blok digabung.');
    }

    /** Block bank: copies a block from any document (usually another version) to the end of this section. */
    public function copyBlock(Request $request, CvSection $section)
    {
        $data = $request->validate(['source_block_id' => ['required', 'integer', 'exists:cv_blocks,id']]);

        $copy = CvBlock::findOrFail($data['source_block_id'])->replicate(['cv_section_id']);
        $copy->position = (int) $section->blocks()->max('position') + 1;
        $copy->is_visible = true;
        $section->blocks()->save($copy);

        return back()->with('success', 'Blok disalin ke "' . $section->heading . '".');
    }

    /** Suggests an order from a job description; applying it is a normal reorder by the user. */
    public function suggestOrder(Request $request, CvSection $section, BlockOrderSuggester $suggester)
    {
        $data = $request->validate(['job_description' => ['required', 'string', 'max:20000']]);

        return back()->withInput()->with('suggestion', [
            'section_id' => $section->id,
            'rows' => $suggester->suggest($section->blocks, $data['job_description']),
        ]);
    }

    public function updateSection(Request $request, CvSection $section)
    {
        $section->update($request->validate(['is_visible' => ['required', 'boolean']]));

        return back();
    }

    public function duplicate(Request $request, CvDocument $document, CvDocumentDuplicator $duplicator)
    {
        $data = $request->validate(['name' => ['nullable', 'string', 'max:255']]);
        $copy = $duplicator->duplicate($document, $data['name'] ?: $document->name . ' (salinan)');

        return redirect()->route('composer.edit', $copy)->with('success', 'Versi baru dibuat.');
    }

    public function destroy(CvDocument $document)
    {
        if ($document->photo_path) {
            Storage::disk('public')->delete($document->photo_path);
        }
        $document->delete();

        return redirect()->route('composer.index')->with('success', 'Dokumen dihapus.');
    }

    public function pdf(CvDocument $document)
    {
        $pdf = Pdf::loadView('pdf.composer-template', self::pdfViewData($document))->setPaper('a4', 'portrait');

        $output = $pdf->output();
        $pages = (int) $pdf->getDomPDF()->getCanvas()->get_page_count();
        $maxPages = (int) config('services.cv_export.max_pages', 2);

        // Warn only; the export is never blocked.
        $document->update(['pdf_stats' => [
            'pages' => $pages,
            'size_bytes' => strlen($output),
            'warnings' => $pages > $maxPages ? ["PDF terdiri dari {$pages} halaman (lebih dari {$maxPages})."] : [],
            'generated_at' => now()->toIso8601String(),
        ]]);

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . (Str::slug($document->name) ?: 'cv') . '.pdf"',
        ]);
    }

    /** Only visible sections and blocks, in DB order. Shared with tests that inspect the PDF HTML. */
    public static function pdfViewData(CvDocument $document): array
    {
        $sections = $document->sections()->visible()
            ->with(['blocks' => fn ($q) => $q->visible()])
            ->get();

        return [
            'document' => $document,
            'sections' => $sections,
            'photoSrc' => $document->show_photo ? self::photoDataUri($document) : null,
        ];
    }

    /** Inlined as a data URI so neither DomPDF nor the editor depends on `storage:link`. */
    private static function photoDataUri(CvDocument $document): ?string
    {
        $disk = Storage::disk('public');
        if (! $document->photo_path || ! $disk->exists($document->photo_path)) {
            return null;
        }

        return 'data:' . $disk->mimeType($document->photo_path) . ';base64,' . base64_encode($disk->get($document->photo_path));
    }

    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), fn ($l) => $l !== ''));
    }
}
