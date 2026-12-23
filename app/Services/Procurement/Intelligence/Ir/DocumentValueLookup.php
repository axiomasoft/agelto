<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use InvalidArgumentException;

/** Literal occurrence lookup in the display grid and page blocks. No raw or private fallback. */
final class DocumentValueLookup
{
    public static function valid(#[\SensitiveParameter] string $needle): bool
    {
        return strlen($needle) <= 512 && trim($needle) !== '' && mb_check_encoding($needle, 'UTF-8')
            && preg_match('/[[:cntrl:]]/u', $needle) === 0;
    }

    /** @return array{addresses:list<string>,truncated:bool,scanned:int} */
    public static function locate(DocumentIrEnvelope $ir, #[\SensitiveParameter] string $needle): array
    {
        if ($ir->piiState !== PiiState::Clean || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW
            || ! self::valid($needle)) {
            throw new InvalidArgumentException('Invalid lookup.');
        }

        $needle = trim($needle);
        $addresses = [];
        $scanned = $visited = 0;
        $remaining = 8388608;
        foreach ($ir->parts as $index => $part) {
            $sheet = $part['source_sheet'] ?? null;
            $page = $part['page'] ?? null;
            $grid = ($part['kind'] ?? null) === 'grid' && is_int($sheet) && $sheet > 0;
            if (! $grid && (($part['kind'] ?? null) !== 'flow' || ! is_int($page) || $page < 1
                || isset($part['word_rows_v2']) || isset($part['word_rows']))) {
                continue;
            }
            $copies = $grid ? self::copies($ir, $part) : [];
            foreach ($ir->sourceRows($index) as $row => $values) {
                foreach ($values as $column => $text) {
                    if (++$visited > 100000 || ($remaining -= strlen($text)) < 0) {
                        return ['addresses' => $addresses, 'truncated' => true, 'scanned' => $scanned];
                    }
                    if (isset($copies[$row][$column]) || trim($text) === '') {
                        continue;
                    }
                    $scanned++;
                    if (mb_stripos($text, $needle, encoding: 'UTF-8') === false) {
                        continue;
                    }
                    if (count($addresses) === 40) {
                        return ['addresses' => $addresses, 'truncated' => true, 'scanned' => $scanned];
                    }
                    $addresses[] = $grid ? 'sheet:'.$sheet.'!'.GridAddresses::column($column).$row : 'page:'.$page.'/block:'.$row;
                }
            }
        }

        return ['addresses' => $addresses, 'truncated' => false, 'scanned' => $scanned];
    }

    /**
     * Merge ranges refer to compact columns. Report only the physical anchor.
     *
     * @param  array<string,mixed>  $part
     * @return array<int,array<int,true>>
     */
    private static function copies(DocumentIrEnvelope $ir, array $part): array
    {
        $maps = $ir->meta['grid_merges'] ?? [];
        $number = $part['grid_number'] ?? null;
        $columns = $part['source_columns'] ?? null;
        if (! is_array($maps) || ! is_int($number) || ! is_array($columns)) {
            throw new InvalidArgumentException('Invalid grid.');
        }
        $ranges = $maps[$number - 1] ?? [];
        if (! is_array($ranges)) {
            throw new InvalidArgumentException('Invalid merge map.');
        }
        $copies = [];
        $budget = 100000;
        foreach ($ranges as $range) {
            if (! is_array($range) || ! array_is_list($range) || count($range) !== 4
                || ! array_all($range, static fn ($n) => is_int($n) && $n > 0 && $n <= 1048576)) {
                throw new InvalidArgumentException('Invalid merge.');
            }
            [$top, $left, $bottom, $right] = $range;
            if (! is_int($top) || ! is_int($bottom) || ! is_int($left) || ! is_int($right)
                || $bottom < $top || $right < $left || ($budget -= ($bottom - $top + 1) * ($right - $left + 1)) < 0) {
                throw new InvalidArgumentException('Merge limit.');
            }
            for ($row = $top; $row <= $bottom; $row++) {
                for ($column = $left; $column <= $right; $column++) {
                    if ($row === $top && $column === $left) {
                        continue;
                    }
                    $key = $columns === [] ? $column : ($columns[$column - 1] ?? null);
                    if (! is_int($key)) {
                        throw new InvalidArgumentException('Unknown column.');
                    }
                    $copies[$row][$key] = true;
                }
            }
        }

        return $copies;
    }
}
