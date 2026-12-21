<?php

namespace App\Services\CvComposer;

use App\Models\CvDocument;
use Illuminate\Support\Facades\DB;

class CvDocumentImporter
{
    /** Stores a parsed document in one transaction: a failure halfway leaves nothing behind. */
    public function import(array $parsed, string $name, ?string $sourceFilename = null, ?string $sourceHtml = null, string $sourceType = 'html', ?string $sourceText = null): CvDocument
    {
        return DB::transaction(function () use ($parsed, $name, $sourceFilename, $sourceHtml, $sourceType, $sourceText) {
            $document = CvDocument::create([
                'name' => $name,
                'source_type' => $sourceType,
                'source_filename' => $sourceFilename,
                'source_html' => $sourceHtml,
                'source_text' => $sourceText,
                'header' => $parsed['header'],
            ]);

            foreach ($parsed['sections'] as $sectionPosition => $section) {
                $model = $document->sections()->create([
                    'type' => $section['type'],
                    'heading' => $section['heading'],
                    'position' => $sectionPosition,
                ]);

                foreach ($section['blocks'] as $blockPosition => $block) {
                    $model->blocks()->create($block + ['position' => $blockPosition]);
                }
            }

            return $document;
        });
    }
}
