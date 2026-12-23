<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Three physical header rows and one section in current prices. The printable
 * form may have a wide service area to its right. Never sum that area.
 *
 * @phpstan-import-type Table from RegionEstimates
 * @phpstan-import-type Region from RegionPlanner
 */
final class CurrentPriceEstimate
{
    /** @return array{region:Region,table:Table}|null */
    public static function read(DocumentIrEnvelope $ir, int $part): ?array
    {
        $sheet = $ir->parts[$part]['source_sheet'] ?? null;
        if (! is_int($sheet)) {
            return null;
        }
        $prefix = "sheet:$sheet!";
        $header = $records = [];
        $text = '';
        $columns = array_flip(range(1, 12));
        foreach ($ir->sourceRows($part) as $n => $row) {
            $cells = array_intersect_key($row, $columns);
            if ($cells === []) {
                continue;
            }
            if (count($header) < 4) {
                $header[$n] = $cells;
            } else {
                $records[$n] = $cells;
            }
            $address = $prefix."A$n:L$n";
            $text .= "[$address] ".implode("\t", array_map(static fn (string $cell): string => str_replace(
                ['\\', "\r", "\n", "\t"], ['\\\\', '\r', '\n', '\t'], $cell), $cells))."\n";
            if (strlen($text) > 262144 || count($records) > 4096) {
                return null;
            }
            if (preg_match('/^всего к оплате$/iuD', $cells[3] ?? '')) {
                break;
            }
        }
        if (count($header) !== 4) {
            return null;
        }
        [$start, $second, $third, $section] = array_keys($header);
        [$top, $labels, $numbers, $title] = array_values($header);
        if ($second !== $start + 1 || $third !== $start + 2 ||
            ! preg_match('/^№ позиции$/iuD', $top[1] ?? '') || ! preg_match('/^обоснование$/iuD', $top[2] ?? '')
            || ! preg_match('/^наименование работ и затрат$/iuD', $top[3] ?? '') || ! preg_match('/^ед\. изм\.$/iuD', $top[4] ?? '')
            || ! preg_match('/^количество$/iuD', $top[5] ?? '') || ! preg_match('/^сметная стоимость, руб\.$/iuD', $top[8] ?? '')
            || ! preg_match('/^всего с уч[её]том коэффициента$/iuD', $labels[7] ?? '')
            || ! preg_match('/^на единицу в текущих ценах$/iuD', $labels[10] ?? '') || ! preg_match('/^всего в текущих ценах$/iuD', $labels[12] ?? '')
            || array_values($numbers) !== array_map(strval(...), range(1, 12))
            || count(array_unique($title)) !== 1 || ! preg_match('/^раздел\h+\d+\b/iu', $title[1] ?? '')) {
            return null;
        }
        $rows = [];
        $sum = '0';
        $pending = null;
        $subtotal = false;
        foreach ($records as $n => $cells) {
            $address = $prefix."A$n:L$n";
            $name = $cells[3] ?? '';
            $amount = IndexedEstimate::decimal($cells[12] ?? '', 2);
            $price = IndexedEstimate::decimal($cells[10] ?? '', 6);
            if ($pending !== null) {
                if (count(array_unique($cells)) === 1 && preg_match('/^примечание\b/iu', $name)) {
                    continue;
                }
                if (! preg_match('/^всего по позиции$/iuD', $name) || $price === null || $amount === null
                    || bccomp($price, $pending['price'], 6) !== 0 || bccomp($amount, $pending['amount'], 2) !== 0
                    || array_diff(array_keys($cells), [3, 10, 12]) !== []) {
                    return null;
                }
                $pending = null;

                continue;
            }
            if (isset($cells[1])) {
                $quantity = IndexedEstimate::decimal($cells[7] ?? '', 7);
                if ($subtotal || $cells[1] !== (string) (count($rows) + 1) || count($rows) >= 1000
                    || empty($cells[2]) || ! preg_match('/\pL/u', $name) || empty($cells[4])
                    || array_diff(array_keys($cells), [1, 2, 3, 4, 5, 7, 10, 12]) !== []
                    || (isset($cells[5]) && IndexedEstimate::decimal($cells[5], 7) !== $quantity)
                    || $quantity === null || $price === null || $amount === null || bccomp(bcmul($quantity, $price, 13), $amount, 13) !== 0) {
                    return null;
                }
                $pending = ['address' => $address, 'number' => $cells[1], 'code' => $cells[2], 'name' => $name, 'unit' => $cells[4],
                    'quantity' => $quantity, 'price' => $price, 'amount' => $amount];
                $rows[] = $pending;
                $sum = bcadd($sum, $amount, 2);

                continue;
            }
            $hasTotal = isset($cells[12]);
            unset($cells[12]);
            if (count(array_unique($cells)) !== 1 || $rows === []) {
                return null;
            }
            if ($subtotal && preg_match('/^расшифровка$/iuD', $name) && ! $hasTotal) {
                continue;
            }
            if ($amount === null || bccomp($amount, $sum, 2) !== 0) {
                return null;
            }
            if (preg_match('/^итого по разделу$/iuD', $name) && ! $subtotal) {
                $subtotal = true;
            } elseif ($subtotal && preg_match('/^всего к оплате$/iuD', $name)) {
                $addresses = [$prefix."A$start:L".($start + 2), $prefix."A$section:L$n"];

                return [
                    'region' => ['addresses' => $addresses, 'text' => $text, 'analyzer' => 'estimate', 'evidence' => 'table_header'],
                    'table' => ['addresses' => $addresses, 'rows' => $rows, 'total_address' => $prefix."L$n"],
                ];
            } elseif (! preg_match('/^(?:всего до округления|расходы\b.*)$/iuD', $name)) {
                return null;
            }
        }

        return null;
    }
}
