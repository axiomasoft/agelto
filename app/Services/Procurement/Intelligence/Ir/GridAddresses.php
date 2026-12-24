<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Services\Procurement\Extraction\Spreadsheet\Input\TextGridCodec;
use UnexpectedValueException;

/** Translate compact prepared grids back into physical source coordinates, once. */
final class GridAddresses
{
    public static function column(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + $number % 26).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }

    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  list<array{name:string,grid:?int,columns:list<int>,row_count:?int}>  $sheets
     * @return list<string>
     */
    public static function bind(array &$parts, array $sheets): array
    {
        $source = [];
        foreach ($sheets as $offset => $sheet) {
            if ($sheet['grid'] !== null) {
                $source[$sheet['grid']] = $offset;
            }
        }
        $grid = 0;
        $gaps = [];
        $escaped = false;
        foreach ($parts as $index => $part) {
            if (($part['kind'] ?? null) !== 'grid') {
                continue;
            }
            if (($part['explicit_sheet'] ?? false) !== true) {
                $escaped = ($part['rows'] ?? null) === [[[0, TextGridCodec::TEXT_GRID_ESCAPED_MARKER, null, null]]];

                continue;
            }
            $grid++;
            $offset = $source[$grid] ?? $grid - 1;
            $sheet = $sheets[$offset] ?? null;
            // Never assign an ordinal by position when name and inventory disagree.
            if ($sheet !== null && ($part['sheet'] ?? null) !== $sheet['name']) {
                $gaps[] = 'sheet_mismatch:'.($offset + 1);

                continue;
            }
            $part['source_sheet'] = $offset + 1;
            $part['source_columns'] = $sheet['columns'] ?? [];
            $part['grid_number'] = $grid;
            $part['escaped'] = $escaped;
            try {
                $count = iterator_count(self::rows($part));
                if (isset($sheet['row_count']) && $count !== $sheet['row_count']) {
                    $gaps[] = 'row_count_mismatch:'.($offset + 1);
                }
                $parts[$index] = $part;
            } catch (UnexpectedValueException) {
                $gaps[] = 'ambiguous_grid_anchors:'.($offset + 1);
            }
        }

        return $gaps;
    }

    /**
     * @param  array<string,mixed>  $part
     * @return \Generator<int,array<int,string>>
     */
    public static function rows(array $part): \Generator
    {
        if (! isset($part['rows'], $part['row_numbers'], $part['source_columns'], $part['grid_number'], $part['escaped'])) {
            throw new UnexpectedValueException('Missing grid coordinates.');
        }
        /** @var list<list<array{int,string,mixed,mixed}>> $rows */
        $rows = $part['rows'];
        /** @var list<int> $numbers */
        $numbers = $part['row_numbers'];
        /** @var list<int> $columns */
        $columns = $part['source_columns'];
        $previous = 0;
        $anchor = null;
        foreach ($rows as $index => $row) {
            if (count($row) === 1 && preg_match('/^\[sheet:(\d+):row:(\d+)\]$/D', $row[0][1], $match)) {
                if ($anchor !== null || (int) $match[1] !== $part['grid_number']) {
                    throw new UnexpectedValueException('Mismatched sheet anchor.');
                }
                $anchor = (int) $match[2];

                continue;
            }
            $number = $anchor ?? (($numbers[$index] ?? throw new UnexpectedValueException('Missing row number.')) + 1);
            if ($number <= $previous || $number > 1048576 || ($part['escaped'] && $anchor === null)
                || ($anchor !== null && (! isset($row[0]) || $row[0][0] !== 0 || $row[0][1] !== (string) $anchor))) {
                throw new UnexpectedValueException('Mismatched row anchor.');
            }
            $result = [];
            foreach ($row as [$column, $text]) {
                if ($anchor !== null && $column-- === 0) {
                    continue;
                }
                if ($columns !== [] && ! isset($columns[$column])) {
                    throw new UnexpectedValueException('Unknown source column.');
                }
                $key = $columns[$column] ?? $column + 1;
                if (isset($result[$key])) {
                    throw new UnexpectedValueException('Ambiguous source column.');
                }
                $result[$key] = $part['escaped'] ? TextGridCodec::unescapeTextGridCell($text) : $text;
            }
            yield $number => $result;
            $previous = $number;
            $anchor = null;
        }
        if ($anchor !== null) {
            throw new UnexpectedValueException('Missing anchored row.');
        }
    }
}
