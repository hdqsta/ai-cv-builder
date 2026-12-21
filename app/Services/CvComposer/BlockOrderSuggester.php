<?php

namespace App\Services\CvComposer;

use App\Models\CvBlock;
use Illuminate\Support\Collection;

/**
 * Suggests an order for a section's blocks (usually projects) from a job description by keyword overlap.
 * No LLM: the plan allows AI here only as a suggestion, and plain overlap is explainable and free.
 * It only suggests; the user applies it through the normal reorder.
 */
class BlockOrderSuggester
{
    private const STOPWORDS = [
        'dan', 'yang', 'dengan', 'untuk', 'di', 'ke', 'dari', 'atau', 'serta', 'pada', 'dalam', 'sebagai', 'ini', 'itu',
        'akan', 'kami', 'anda', 'kamu', 'para', 'oleh', 'juga', 'agar', 'bisa', 'dapat', 'memiliki', 'min', 'tahun',
        'the', 'and', 'with', 'for', 'of', 'to', 'in', 'an', 'on', 'as', 'is', 'are', 'be', 'or', 'by', 'at', 'you',
        'our', 'we', 'will', 'have', 'has', 'a', 'your', 'years', 'year', 'plus',
    ];

    /**
     * @param  Collection<int, CvBlock>  $blocks  in their current order
     * @return array<int, array{id: int, score: int, matches: string[]}>  best first; ties keep the current order
     */
    public function suggest(Collection $blocks, string $jobDescription): array
    {
        $wanted = self::terms($jobDescription);

        $rows = $blocks->values()->map(function (CvBlock $block, int $index) use ($wanted) {
            $text = implode(' ', array_filter([
                $block->title, $block->subtitle, $block->body['paragraph'] ?? null, ...($block->body['bullets'] ?? []),
            ]));
            $stackHits = array_values(array_intersect(self::terms((string) $block->stack), $wanted));
            $textHits = array_values(array_intersect(self::terms($text), $wanted));
            $matches = array_values(array_unique([...$stackHits, ...$textHits]));

            // The tech stack line is the strongest signal of fit, so its hits count twice.
            return ['id' => $block->id, 'score' => count($matches) + count($stackHits), 'matches' => $matches, 'index' => $index];
        })->all();

        usort($rows, fn ($a, $b) => [$b['score'], $a['index']] <=> [$a['score'], $b['index']]);

        return array_map(fn ($r) => ['id' => $r['id'], 'score' => $r['score'], 'matches' => $r['matches']], $rows);
    }

    /** Distinct lower-case words; keeps tech spellings like "c#", "next.js", "node.js". */
    public static function terms(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}+#.]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_map(fn ($w) => trim($w, '.'), $words);

        return array_values(array_unique(array_filter(
            $words,
            fn ($w) => mb_strlen($w) >= 2 && ! in_array($w, self::STOPWORDS, true) && ! is_numeric($w)
        )));
    }
}
