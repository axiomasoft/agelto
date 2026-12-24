<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Logical boundaries only, never a second copy of the source text. A physical
 * PDF line wrap must not turn the second half of a clause into a new paragraph.
 *
 * @phpstan-type Block array{'row'|'heading'|'paragraph',int,list<int>}
 */
final class DocxStructure
{
    private const string WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** @return array{blocks:list<Block>,sizes:list<int>,digest:string}|null */
    public static function read(string $path): ?array
    {
        $zip = new ZipArchive;
        if (str_contains($path, '://') || ! is_file($path) || $zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            $name = 'word/document.xml';
            $info = $zip->statName($name);
            if (! $info || $info['size'] < 1 || $info['size'] > 1048576 || $info['size'] > 100 * $info['comp_size']
                || $zip->numFiles > 10000) {
                return null;
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (preg_match('~^word/(?:footnotes|endnotes|comments|header\d+|footer\d+)\.xml$~iD', (string) $zip->getNameIndex($i))) {
                    return null;
                }
            }
            $xml = $zip->getFromName($name, $info['size'] + 1);
            if (! is_string($xml) || strlen($xml) !== $info['size'] || crc32($xml) !== $info['crc']
                || ! mb_check_encoding($xml, 'UTF-8') || str_contains($xml, "\0")
                || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                return null;
            }
        } finally {
            $zip->close();
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | (defined('LIBXML_NO_XXE') ? constant('LIBXML_NO_XXE') : 0)) || $dom->doctype !== null) {
            return null;
        }
        $xpath = new DOMXPath($dom, false);
        $xpath->registerNamespace('w', self::WORD);
        $nodes = $xpath->query('/w:document/w:body/*');
        if (! $nodes || $xpath->evaluate('count(//w:vMerge | //w:gridSpan | //w:tbl//w:tbl | //w:altChunk | //w:fldSimple | //w:instrText | //w:del | //w:ins | //w:vanish | //w:drawing | //w:object)') !== 0.0) {
            return null;
        }
        $blocks = [];
        $words = [];
        $table = 0;
        $cells = 0;
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || $node->namespaceURI !== self::WORD) {
                return null;
            }
            if ($node->localName === 'sectPr') {
                continue;
            }
            if (! in_array($node->localName, ['p', 'tbl'], true)) {
                return null;
            }
            $grid = $node->localName === 'tbl';
            if ($grid) {
                $table++;
            }
            $rows = $grid ? $xpath->query('w:tr', $node) : [$node];
            if (! $rows) {
                return null;
            }
            foreach ($rows as $row) {
                if (! $row instanceof DOMElement) {
                    return null;
                }
                $columns = $grid ? $xpath->query('w:tc', $row) : [$row];
                if (! $columns) {
                    return null;
                }
                $widths = [];
                foreach ($columns as $cell) {
                    if (! $cell instanceof DOMElement) {
                        return null;
                    }
                    $runs = $xpath->query('.//w:t | .//w:tab | .//w:br', $cell);
                    if (! $runs || ++$cells > 8192 || ($grid && $xpath->evaluate('count(w:p)', $cell) !== 1.0)) {
                        return null;
                    }
                    $text = '';
                    foreach ($runs as $run) {
                        if (! $run instanceof DOMElement) {
                            return null;
                        }
                        $text .= $run->localName === 't' ? $run->textContent : ' ';
                    }
                    $tokens = self::tokens($text);
                    if (count($words) + count($tokens) > 32768) {
                        return null;
                    }
                    $widths[] = count($tokens);
                    array_push($words, ...$tokens);
                }
                if (array_sum($widths) > 0) {
                    $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $row);
                    $heading = is_string($style) && preg_match('/^(?:heading[1-9]|title)$/iD', $style);
                    $blocks[] = [$grid ? 'row' : ($heading ? 'heading' : 'paragraph'), $grid ? $table : 0, $widths];
                }
            }
        }

        return $blocks === [] ? null : ['blocks' => $blocks, 'sizes' => array_map('strlen', $words), 'digest' => hash('sha256', implode(' ', $words))];
    }

    /**
     * Never project a row across page boundaries or onto text with different
     * content. Keep rendered text, page geometry and offsets intact.
     *
     * @param  list<array<string,mixed>>  $parts
     */
    public static function bind(array &$parts, mixed $shape): bool
    {
        if (! is_array($shape) || ! is_array($shape['blocks'] ?? null) || ! array_is_list($shape['blocks'])) {
            return false;
        }

        return self::ordered($parts, $shape) || DocxWordMap::bind($parts, $shape);
    }

    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  array{blocks:list<mixed>,digest?:mixed}  $shape
     */
    private static function ordered(array &$parts, array $shape): bool
    {
        $words = [];
        $mapped = [];
        $offset = 0;
        foreach ($parts as $i => $part) {
            if (($part['kind'] ?? null) !== 'flow') {
                continue;
            }
            $tokens = self::pageTokens($part);
            if (count($words) + count($tokens) > 32768) {
                return false;
            }
            array_push($words, ...$tokens);
            $left = count($tokens);
            while ($left > 0) {
                $block = $shape['blocks'][$offset++] ?? null;
                if (! is_array($block) || ! array_is_list($block) || count($block) !== 3
                    || ! in_array($block[0], ['row', 'paragraph', 'heading'], true) || ! is_int($block[1])
                    || ! is_array($block[2]) || ! array_is_list($block[2])
                    || ! array_all($block[2], static fn (mixed $n): bool => is_int($n) && $n >= 0 && $n <= 32768)) {
                    return false;
                }
                $width = array_sum($block[2]);
                if ($width < 1 || $width > $left) {
                    return false;
                }
                $left -= $width;
                $mapped[$i][] = $block;
            }
        }
        if ($offset === 0 || $offset !== count($shape['blocks']) || hash('sha256', implode(' ', $words)) !== ($shape['digest'] ?? null)) {
            return false;
        }
        foreach ($mapped as $i => $bound) {
            $parts[$i]['word_rows'] = $bound;
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $part
     * @return iterable<int,array<int,string>>
     */
    public static function rows(array $part): iterable
    {
        $tokens = self::pageTokens($part);
        if (isset($part['word_rows_v2'])) {
            $tokens = DocxWordMap::restore($tokens, $part['word_map'] ?? null);
        }
        $offset = 0;
        $blocks = $part['word_rows_v2'] ?? $part['word_rows'] ?? throw new \InvalidArgumentException('Missing DOCX structure.');
        if (! is_array($blocks) || ! array_is_list($blocks) || count($blocks) > 8192) {
            throw new \UnexpectedValueException('Invalid DOCX rows.');
        }
        $remaining = count($tokens);
        $cellsLeft = 8192;
        foreach ($blocks as $block) {
            if (! is_array($block) || ! array_is_list($block) || count($block) !== 3
                || ! in_array($block[0], ['row', 'paragraph', 'heading'], true) || ! is_int($block[1])
                || ! is_array($block[2]) || ! array_is_list($block[2]) || ($cellsLeft -= count($block[2])) < 0
                || ! array_all($block[2], static fn (mixed $n): bool => is_int($n) && $n >= 0 && $n <= 32768)
                || ($size = array_sum($block[2])) < 1 || ($remaining -= $size) < 0) {
                throw new \UnexpectedValueException('Invalid DOCX cells.');
            }
        }
        if ($remaining !== 0) {
            throw new \UnexpectedValueException('Unbound DOCX words.');
        }
        /** @var list<Block> $blocks */
        foreach ($blocks as $i => [, , $widths]) {
            $cells = [];
            foreach ($widths as $column => $width) {
                $cells[$column + 1] = implode(' ', array_slice($tokens, $offset, $width));
                $offset += $width;
            }
            yield $i + 1 => $cells;
        }
    }

    /**
     * @param  array<string,mixed>  $part
     * @return list<string>
     */
    private static function pageTokens(array $part): array
    {
        /** @var list<array{text:string}> $lines */
        $lines = $part['blocks'] ?? throw new \InvalidArgumentException('Missing DOCX text blocks.');

        return self::tokens(implode(' ', array_column($lines, 'text')));
    }

    /** @return list<string> */
    private static function tokens(string $text): array
    {
        return preg_split('/\s+/u', $text, 32769, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
