<?php

namespace App\Services\CvComposer;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;

/**
 * Splits a CV built from the personal HTML template into header + sections + blocks.
 * Rule-based, no LLM; block text is the source text with whitespace collapsed, nothing else.
 * shortcut: inline formatting (<b>, <i>) is flattened to plain text, add rich text if bold must survive in the PDF.
 */
class HtmlCvParser
{
    /** Normalized heading => section type. Unknown headings become "other". */
    public const HEADING_TYPES = [
        'ringkasan' => 'summary', 'profil' => 'summary', 'summary' => 'summary', 'profile' => 'summary',
        'pengalaman' => 'experience', 'pengalaman kerja' => 'experience', 'experience' => 'experience', 'work experience' => 'experience',
        'proyek' => 'project', 'proyek teknis' => 'project', 'projects' => 'project', 'key projects' => 'project',
        'pendidikan' => 'education', 'education' => 'education',
        'sertifikasi & prestasi' => 'certification', 'sertifikasi' => 'certification', 'certifications' => 'certification', 'achievements' => 'certification',
        'keahlian' => 'skills', 'skills' => 'skills',
    ];

    /**
     * @return array{header: array{name: ?string, headline: ?string, contact: string[]}, sections: array<int, array{type: string, heading: string, blocks: array<int, array>}>}
     */
    public function parse(string $html): array
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The XML prolog makes libxml read the file as UTF-8 instead of Latin-1.
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $dom->getElementsByTagName('body')->item(0);
        if (! $loaded || ! $body) {
            throw new InvalidArgumentException('File HTML tidak bisa dibaca.');
        }

        $xpath = new DOMXPath($dom);
        $header = ['name' => null, 'headline' => null, 'contact' => []];
        $sections = [];
        $current = null;

        foreach ($body->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            if ($tag === 'h1') {
                $header['name'] = self::text($node);
            } elseif (self::hasClass($node, 'headline')) {
                $header['headline'] = self::text($node);
            } elseif (self::hasClass($node, 'contact')) {
                foreach ($xpath->query('.//span', $node) as $span) {
                    $header['contact'][] = self::text($span);
                }
            } elseif ($tag === 'h2') {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $heading = self::text($node);
                $current = ['type' => self::typeFor($heading), 'heading' => $heading, 'blocks' => []];
            } elseif ($current !== null) {
                array_push($current['blocks'], ...$this->blocksFrom($node, $xpath));
            }
        }

        if ($current !== null) {
            $sections[] = $current;
        }

        return ['header' => $header, 'sections' => $sections];
    }

    public static function typeFor(string $heading): string
    {
        $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim($heading)));

        return self::HEADING_TYPES[$key] ?? 'other';
    }

    /** Collapses whitespace only; never rewrites the words. */
    public static function text(DOMNode $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', $node->textContent));
    }

    private function blocksFrom(DOMElement $node, DOMXPath $xpath): array
    {
        $tag = strtolower($node->tagName);

        if (self::hasClass($node, 'item')) {
            return [$this->itemBlock($node, $xpath)];
        }

        if ($tag === 'ul' || $tag === 'ol') {
            $blocks = [];
            foreach ($xpath->query('./li', $node) as $li) {
                $blocks[] = self::block(body: ['paragraph' => self::text($li)]);
            }

            return $blocks;
        }

        if ($tag === 'table') {
            $blocks = [];
            foreach ($xpath->query('.//tr', $node) as $tr) {
                $cells = $xpath->query('./td|./th', $tr);
                if ($cells->length === 0) {
                    continue;
                }
                $label = self::text($cells->item(0));
                $value = $cells->length > 1 ? self::text($cells->item(1)) : '';
                $blocks[] = self::block(title: $label, body: ['paragraph' => $value]);
            }

            return $blocks;
        }

        // Any other element (a <p> summary, an unexpected <div>) is kept as one paragraph block so no text is lost.
        $text = self::text($node);

        return $text === '' ? [] : [self::block(body: ['paragraph' => $text])];
    }

    private function itemBlock(DOMElement $item, DOMXPath $xpath): array
    {
        $fieldNodes = [];
        $field = function (string $class) use ($item, $xpath, &$fieldNodes): ?string {
            $found = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]", $item)->item(0);
            if ($found) {
                $fieldNodes[] = $found;
            }

            return $found ? self::text($found) : null;
        };

        $fields = ['title' => $field('title'), 'subtitle' => $field('sub'), 'date' => $field('date'), 'stack' => $field('stack')];

        // Everything outside those fields, in source order, so stray text (a <p>, a second .sub) is never dropped.
        $pieces = [];
        $lastOwner = null;
        foreach ($xpath->query('.//text()', $item) as $textNode) {
            $li = $xpath->query('ancestor::li', $textNode)->item(0);
            if (! $li && self::isInsideAny($textNode, $fieldNodes)) {
                continue;
            }
            $owner = $li ?? $xpath->query('ancestor::*[self::p or self::div][1]', $textNode)->item(0) ?? $item;
            if (! $lastOwner?->isSameNode($owner)) {
                if (trim($textNode->textContent) === '') {
                    continue; // indentation between elements
                }
                $pieces[] = '';
                $lastOwner = $owner;
            }
            $pieces[count($pieces) - 1] .= $textNode->textContent;
        }
        $pieces = array_map(fn ($p) => trim(preg_replace('/\s+/u', ' ', $p)), $pieces);

        // The editor keeps either bullets or a paragraph, so stray text joins the bullets when there are any.
        $body = match (true) {
            $pieces === [] => null,
            $xpath->query('.//li', $item)->length > 0 => ['bullets' => $pieces],
            default => ['paragraph' => implode(' ', $pieces)],
        };

        return self::block(...$fields, body: $body);
    }

    /** @param DOMNode[] $ancestors */
    private static function isInsideAny(DOMNode $node, array $ancestors): bool
    {
        for ($n = $node->parentNode; $n !== null; $n = $n->parentNode) {
            foreach ($ancestors as $ancestor) {
                if ($n->isSameNode($ancestor)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function block(?string $title = null, ?string $subtitle = null, ?string $date = null, ?string $stack = null, ?array $body = null): array
    {
        return compact('title', 'subtitle', 'date', 'stack', 'body');
    }

    private static function hasClass(DOMElement $node, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', $node->getAttribute('class')), true);
    }
}
