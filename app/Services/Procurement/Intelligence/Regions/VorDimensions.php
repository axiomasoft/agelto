<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Independent review of unpriced quantities only. A visible multiplication,
 * the two local source addresses and the cached quantity must all agree.
 * Never evaluate workbook code or turn these observations into priced rows.
 *
 * @phpstan-type Quantity array{address:string,name:string,unit:string,quantity:string,dimensions:list<string>}
 * @phpstan-type Table array{addresses:list<string>,rows:non-empty-list<Quantity>}
 */
final class VorDimensions
{
    private const string NUMBER = '[0-9]{1,12}(?:[.,][0-9]{1,7})?';

    /** @return list<Table> */
    public static function inspect(DocumentIrEnvelope $ir): array
    {
        $sheets = $ir->meta['source_sheets'] ?? null;
        $gaps = $ir->meta['gaps'] ?? null;
        if ($ir->sourceExt !== 'xlsx' || $ir->piiState !== PiiState::Clean || ! is_array($sheets) || ! is_array($gaps)) {
            return [];
        }
        $extra = $ir->supplementalRows();
        foreach ($gaps as $gap) {
            if (! is_string($gap) || ! preg_match('/^supplemental_sheet:(\d+)$/D', $gap, $m) || ! isset($extra[(int) $m[1]])) {
                return [];
            }
        }
        $targets = [];
        foreach (array_keys($extra) as $n) {
            if (! is_array($sheets[$n - 1] ?? null)) {
                return [];
            }
            $name = $sheets[$n - 1]['name'] ?? null;
            if (! is_string($name) || isset($targets[$name]) || ($sheets[$n - 1]['formulas'] ?? null) !== []) {
                return [];
            }
            $targets[$name] = $n;
        }
        $tables = [];
        $count = 0;
        foreach ((new RegionPlanner)->plan($ir) as $region) {
            if ($region['analyzer'] !== 'vor') {
                continue;
            }
            if (count($region['addresses']) !== 1 || ! preg_match('/^sheet:(\d+)!A(\d+):E(\d+)$/D', $region['addresses'][0], $range)) {
                return [];
            }
            $sheet = (int) $range[1];
            $start = (int) $range[2];
            $end = (int) $range[3];
            if (! is_array($sheets[$sheet - 1] ?? null)) {
                return [];
            }
            $formulas = $sheets[$sheet - 1]['formulas'] ?? null;
            if (! is_array($formulas)) {
                return [];
            }
            $sources = [];
            foreach ($formulas as $f) {
                if (! is_array($f) || ! is_int($f[0] ?? null) || ! is_string($f[2] ?? null)) {
                    return [];
                }
                if ($f[0] > $start && $f[0] <= $end) {
                    if (($f[1] ?? null) !== 4 || isset($sources[$f[0]])) {
                        return [];
                    }
                    $sources[$f[0]] = $f[2];
                }
            }
            $lines = explode("\n", rtrim($region['text'], "\n"));
            if (count($lines) < 3 || count($lines) !== $end - $start + 1
                || ! preg_match('/^\[[^\]]+\] №(?: п\/п)?\tНаименование(?: работ)?\tЕд\.? *изм\.?\t(?:Количество|Объ[её]м)\tРасч[её]т объ[её]ма$/iuD', $lines[1])) {
                return [];
            }
            $rows = [];
            foreach (array_slice($lines, 2) as $i => $line) {
                $n = $start + 2 + $i;
                $address = "sheet:$sheet!A$n:E$n";
                $cells = explode("\t", $line);
                if (++$count > 1000 || count($cells) !== 5 || $cells[0] !== "[$address] ".($i + 1)
                    || ! preg_match('/\pL/u', $cells[1]) || trim($cells[2]) === ''
                    || ! preg_match('/^'.self::NUMBER.'$/D', $cells[3])
                    || ! preg_match('/^('.self::NUMBER.')\h*[×*]\h*('.self::NUMBER.')$/uD', $cells[4], $written)
                    || ! preg_match("~^='([^'!\\[\\]]+)'!([A-Z]{1,3})([1-9][0-9]{0,6})\\*'\\1'!([A-Z]{1,3})([1-9][0-9]{0,6})$~uD", $sources[$n] ?? '', $formula)
                    || ! isset($targets[$formula[1]])) {
                    return [];
                }
                $target = $targets[$formula[1]];
                $dimensions = [];
                foreach ([2, 4] as $k) {
                    $column = 0;
                    foreach (str_split($formula[$k]) as $letter) {
                        $column = $column * 26 + ord($letter) - 64;
                    }
                    $row = (int) $formula[$k + 1];
                    $value = $extra[$target][$row][$column] ?? '';
                    if (! preg_match('/^'.self::NUMBER.'$/D', $value) || bccomp(self::number($value), self::number($written[intdiv($k, 2)]), 7) !== 0) {
                        return [];
                    }
                    $dimensions[] = "sheet:$target!".$formula[$k].$row;
                }
                $quantity = self::number($cells[3]);
                if (bccomp(bcmul(self::number($written[1]), self::number($written[2]), 14), $quantity, 14) !== 0) {
                    return [];
                }
                $rows[] = ['address' => $address, 'name' => $cells[1], 'unit' => $cells[2], 'quantity' => $quantity, 'dimensions' => $dimensions];
            }
            $tables[] = ['addresses' => $region['addresses'], 'rows' => $rows];
        }

        return $tables;
    }

    /** @return numeric-string */
    private static function number(string $literal): string
    {
        $value = str_replace(',', '.', $literal);
        if (! is_numeric($value)) {
            throw new \UnexpectedValueException('Invalid quantity.');
        }

        return $value;
    }
}
