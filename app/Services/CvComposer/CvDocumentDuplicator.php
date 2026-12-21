<?php

namespace App\Services\CvComposer;

use App\Models\CvDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CvDocumentDuplicator
{
    public function duplicate(CvDocument $source, string $name): CvDocument
    {
        return DB::transaction(function () use ($source, $name) {
            $copy = $source->replicate(['pdf_stats']);
            $copy->name = $name;
            $copy->parent_id = $source->id;

            // Own copy of the photo, so deleting one version never breaks the other.
            if ($source->photo_path && Storage::disk('public')->exists($source->photo_path)) {
                $copy->photo_path = 'cv-photos/' . uniqid('', true) . '.' . pathinfo($source->photo_path, PATHINFO_EXTENSION);
                Storage::disk('public')->copy($source->photo_path, $copy->photo_path);
            }

            $copy->save();

            foreach ($source->sections()->with('blocks')->get() as $section) {
                $newSection = $copy->sections()->save($section->replicate(['cv_document_id']));
                foreach ($section->blocks as $block) {
                    $newSection->blocks()->save($block->replicate(['cv_section_id']));
                }
            }

            return $copy;
        });
    }
}
