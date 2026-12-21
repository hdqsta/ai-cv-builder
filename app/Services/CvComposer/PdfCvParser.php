<?php

namespace App\Services\CvComposer;

/**
 * Splits the plain text that TextExtractor pulls out of a CV PDF into the same shape HtmlCvParser returns.
 * PDF text has no structure (bullet markers are gone, lines are wrapped), so this is a best guess:
 * the editor's split/merge buttons fix what it gets wrong. Every character of the text lands in some
 * field; only line breaks become spaces.
 */
class PdfCvParser
{
    /** Item titles and meta lines are shorter than a wrapped, full-width bullet line. */
    private const SHORT_LINE = 110;

    private const ITEM_TYPES = ['experience', 'project', 'education'];

    public function parse(string $text): array
    {
        $lines = array_values(array_filter(
            array_map(fn ($l) => trim(preg_replace('/[^\S\t]+/u', ' ', $l)), preg_split('/\R/u', $text)),
            fn ($l) => $l !== ''
        ));

        $header = ['name' => null, 'headline' => null, 'contact' => []];
        $sections = [];
        $current = null;

        foreach ($lines as $line) {
            if (self::isHeading($line)) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $current = ['type' => HtmlCvParser::typeFor($line), 'heading' => $line, 'lines' => []];
            } elseif ($current !== null) {
                $current['lines'][] = $line;
            } elseif ($header['name'] === null) {
                $header['name'] = $line;
            } elseif ($header['headline'] === null) {
                $header['headline'] = $line;
            } else {
                // Contact items run together in PDF text; keep the line whole rather than guess where to cut.
                $header['contact'][] = str_replace("\t", ' ', $line);
            }
        }

        if ($current !== null) {
            $sections[] = $current;
        }

        foreach ($sections as &$section) {
            $section['blocks'] = $this->blocksFor($section['type'], $section['lines']);
            unset($section['lines']);
        }

        return ['header' => $header, 'sections' => $sections];
    }

    /** A known heading in any case, or an unknown line in capitals ("ORGANISASI"). */
    public static function isHeading(string $line): bool
    {
        if (HtmlCvParser::typeFor($line) !== 'other') {
            return true;
        }

        return ! str_contains($line, "\t")
            && mb_strlen($line) >= 5 && mb_strlen($line) <= 40
            && preg_match('/^[\p{Lu}\s&\/,.-]+$/u', $line) === 1;
    }

    private function blocksFor(string $type, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        if (in_array($type, self::ITEM_TYPES, true)) {
            return $this->itemBlocks($lines);
        }

        if ($type === 'certification' || $type === 'skills') {
            return array_map(function ($l) use ($type) {
                [$label, $value] = $type === 'skills' && str_contains($l, "\t") ? explode("\t", $l, 2) : [null, $l];

                return self::block(title: $label !== null ? trim($label) : null, body: ['paragraph' => trim(str_replace("\t", ' ', $value))]);
            }, self::joinWrappedLines($lines));
        }

        return [self::block(body: ['paragraph' => str_replace("\t", ' ', implode(' ', $lines))])];
    }

    private function itemBlocks(array $lines): array
    {
        $blocks = [];
        $cur = null;
        $expectMeta = false;
        $prevEnded = true;

        foreach ($lines as $line) {
            $hasTab = str_contains($line, "\t");
            $short = mb_strlen($line) < self::SHORT_LINE;
            $ends = self::endsSentence($line);

            if ($cur !== null && $expectMeta && ! $hasTab && $short && ! $ends) {
                // Line under a title: the role/major under a dated item, the tech stack under a project.
                $cur[$cur['date'] !== null ? 'subtitle' : 'stack'] = $line;
                $expectMeta = false;
                $prevEnded = true;
                continue;
            }

            if ($hasTab || ($prevEnded && $short && ! $ends)) {
                if ($cur !== null) {
                    $blocks[] = $cur;
                }
                [$title, $date] = $hasTab ? array_map('trim', explode("\t", $line, 2)) : [$line, null];
                $cur = self::block(title: $title, date: $date !== null ? str_replace("\t", ' ', $date) : null);
                $expectMeta = true;
                $prevEnded = true;
                continue;
            }

            $cur ??= self::block();
            $expectMeta = false;
            $bullets = $cur['body']['bullets'] ?? [];
            if ($prevEnded || $bullets === []) {
                $bullets[] = $line;
            } else {
                $bullets[count($bullets) - 1] .= ' ' . $line;
            }
            $cur['body'] = ['bullets' => $bullets];
            $prevEnded = $ends;
        }

        if ($cur !== null) {
            $blocks[] = $cur;
        }

        return $blocks;
    }

    /**
     * One entry per line, except a line that clearly continues the one above: it starts in lower case or with
     * "(" / "&", or the line above ends with "&" / "," or left a bracket open.
     */
    private static function joinWrappedLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $prev = $out === [] ? null : $out[count($out) - 1];
            $continues = $prev !== null && (
                preg_match('/^[\p{Ll}(&]/u', $line) === 1
                || preg_match('/[&,]$/u', $prev) === 1
                || substr_count($prev, '(') > substr_count($prev, ')')
            );
            if ($continues) {
                $out[count($out) - 1] .= ' ' . $line;
            } else {
                $out[] = $line;
            }
        }

        return $out;
    }

    private static function endsSentence(string $line): bool
    {
        return preg_match('/[.!?]$/u', $line) === 1;
    }

    private static function block(?string $title = null, ?string $subtitle = null, ?string $date = null, ?string $stack = null, ?array $body = null): array
    {
        return compact('title', 'subtitle', 'date', 'stack', 'body');
    }
}
