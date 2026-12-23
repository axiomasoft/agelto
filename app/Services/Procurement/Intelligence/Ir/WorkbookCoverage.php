<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Support\Numbers\DecimalNormalizer;

/** Compare the prepared grid with the physical OOXML catalog and cell stream. Never evaluate a formula. */
final class WorkbookCoverage
{
    /**
     * @param  list<array{name:string,state:string,grid:?int,observations:list<list<string|null>>,observations_incomplete:bool}>  $sheets
     * @param  list<array<string,mixed>>  $parts
     * @param  list<string>  $gaps
     * @return list<array{string,string}>
     */
    public static function check(array $sheets, array $parts, mixed $catalog, array &$gaps): array
    {
        $names = [];
        $grids = [];
        $cells = [];
        $links = [];
        $catalog = is_array($catalog) && array_is_list($catalog) ? $catalog : [];
        if (count($catalog) !== count($sheets) || $catalog === []) {
            $gaps[] = 'sheet_catalog_mismatch';
        }
        foreach ($catalog as $i => $declared) {
            $sheet = $sheets[$i] ?? null;
            if ($sheet === null || $declared !== [hash('sha256', $sheet['name']), $sheet['state'], true]) {
                $gaps[] = 'sheet_catalog_mismatch:'.($i + 1);
            }
        }
        foreach ($parts as $part) {
            if (is_int($part['source_sheet'] ?? null)) {
                $grids[$part['source_sheet']] = $part;
            }
        }
        foreach ($sheets as $i => $sheet) {
            $names[mb_strtolower($sheet['name'])] = $i + 1;
            foreach ($sheet['observations'] as $event) {
                if ($event[0] === 'cell' && is_string($event[1])) {
                    $cells['sheet:'.($i + 1).'!'.$event[1]] = true;
                }
            }
        }
        foreach ($sheets as $i => $sheet) {
            $n = $i + 1;
            if ($sheet['observations_incomplete'] || ! isset($grids[$n])) {
                continue;
            }
            $rows = iterator_to_array(GridAddresses::rows($grids[$n]));
            foreach ($sheet['observations'] as $event) {
                if ($event[0] !== 'cell') {
                    continue;
                }
                [, $ref, $type, , $formula, $value] = $event;
                if (! is_string($ref) || ! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $ref, $pos)) {
                    $gaps[] = "invalid_cell:$n";

                    continue;
                }
                $column = 0;
                foreach (str_split($pos[1]) as $letter) {
                    $column = 26 * $column + ord($letter) - 64;
                }
                $rendered = $rows[(int) $pos[2]][$column] ?? null;
                if ($type === 'e') {
                    $gaps[] = "cell_error:$n:$ref";
                } elseif ($value !== null && trim($value) !== '' && $rendered === null) {
                    $gaps[] = "missing_cell:$n:$ref";
                } elseif ($value !== null && $rendered !== null && $type === 'n' && $value !== $rendered
                    && DecimalNormalizer::normalize($value, allowLeadingDot: true) !== $rendered) {
                    $gaps[] = "numeric_mismatch:$n:$ref";
                }
                if (! is_string($formula)) {
                    continue;
                }
                if ($value === null || $value === '') {
                    $gaps[] = "missing_cache:$n:$ref";
                }
                $targets = self::targets($formula, $names, $n);
                if ($targets === null || count($links) + count($targets) > 16384) {
                    $gaps[] = "unresolved_formula:$n:$ref";

                    continue;
                }
                foreach ($targets as $target) {
                    if (! isset($cells[$target])) {
                        $gaps[] = "unresolved_formula:$n:$ref";

                        continue;
                    }
                    $links[] = ["sheet:$n!$ref", $target];
                }
            }
        }

        return $links;
    }

    /**
     * Limit dependency claims to explicit A1 references in arithmetic expressions.
     * Named formulas, ranges, external books and computed addresses remain unresolved.
     *
     * @param  array<string,int>  $names
     * @return list<string>|null
     */
    private static function targets(string $formula, array $names, int $n): ?array
    {
        if ($formula === '' || strlen($formula) > 2048) {
            return null;
        }
        $targets = [];
        $offset = 0;
        while ($offset < strlen($formula)) {
            if (preg_match("~\\G(?:(?:'((?:[^']|'')+)'|([\\p{L}\\d_.]+))!)?\\$?([A-Z]{1,3})\\$?([1-9][0-9]{0,6})~iu", $formula, $m, 0, $offset)) {
                $name = $m[1] === '' ? $m[2] : str_replace("''", "'", $m[1]);
                $sheet = $name === '' ? $n : ($names[mb_strtolower($name)] ?? null);
                if ($sheet === null) {
                    return null;
                }
                $targets['sheet:'.$sheet.'!'.strtoupper($m[3]).$m[4]] = true;
            } elseif (! preg_match('~\G(?:[0-9]+(?:\.[0-9]+)?|[+/*()%^ -])~', $formula, $m, 0, $offset)) {
                return null;
            }
            $offset += strlen($m[0]);
        }

        return array_keys($targets);
    }
}
