<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Twelve-column base-index form. A resource belongs to the immediately
 * preceding work by its compound number. Only work totals enter the sum.
 *
 * @phpstan-import-type Table from RegionEstimates
 * @phpstan-import-type Region from RegionPlanner
 */
final class IndexedEstimate
{
    /** @param Region $region
     * @return Table|null
     */
    public static function parse(DocumentIrEnvelope $ir, array $region): ?array
    {
        if (count($region['addresses']) !== 1 || ! preg_match('/^sheet:(\d+)!A(\d+):L(\d+)$/D', $region['addresses'][0], $range)) {
            return null;
        }
        $sheet = (int) $range[1];
        $start = (int) $range[2];
        $end = (int) $range[3];
        $rows = $resources = $seen = [];
        $owner = $parent = null;
        $header = false;
        $total = '0';
        $totalAddress = null;
        foreach ($ir->parts as $part => $content) {
            if (($content['source_sheet'] ?? null) !== $sheet) {
                continue;
            }
            foreach ($ir->sourceRows($part) as $n => $cells) {
                if ($n <= $start || $n > $end || $cells === []) {
                    continue;
                }
                if (! $header) {
                    if (! preg_match('/^№(?: п\/п)?$/uD', $cells[1] ?? '')
                        || ! preg_match('/^Наименование работ/iu', $cells[3] ?? '')
                        || ! preg_match('/^(?:кол-во|количество) всего$/iuD', $cells[7] ?? '')
                        || ! preg_match('/^баз(?:овая|\.) цена/iu', $cells[8] ?? '')
                        || ! preg_match('/^всего в баз/iu', $cells[10] ?? '')
                        || ! preg_match('/^индекс(?:ы)?$/iuD', $cells[11] ?? '')
                        || ! preg_match('/^всего в текущ/iu', $cells[12] ?? '')) {
                        return null;
                    }
                    $header = true;

                    continue;
                }
                if ($rows === [] && array_values($cells) === array_map(strval(...), range(1, 12))) {
                    continue;
                }
                $amount = self::decimal($cells[12] ?? '', 2);
                if ($amount === null || $totalAddress !== null) {
                    return null;
                }
                if (preg_match('/^итого по смете$/iuD', $cells[3] ?? '') && count($cells) === 2 && bccomp($amount, $total, 2) === 0) {
                    $totalAddress = "sheet:$sheet!L$n";

                    continue;
                }
                $number = rtrim($cells[1] ?? '', '.');
                if (! preg_match('/^([1-9]\d{0,6})(?:\.([1-9]\d{0,6}))?$/D', $number, $position)
                    || isset($seen[$number]) || count($seen) >= 1000 || ! preg_match('/\pL/u', $cells[3] ?? '')
                    || empty($cells[2]) || empty($cells[4]) || array_diff(array_keys($cells), [1, 2, 3, 4, 7, 8, 10, 11, 12]) !== []) {
                    return null;
                }
                $seen[$number] = true;
                $quantity = self::decimal($cells[7] ?? '', 7);
                $price = self::decimal($cells[8] ?? '', 6);
                $base = self::decimal($cells[10] ?? '', 2);
                $index = self::decimal($cells[11] ?? '', 6);
                if ($quantity === null || $price === null || $base === null || $index === null
                    || bccomp(bcmul($quantity, $price, 13), $base, 13) !== 0
                    || bccomp(bcmul($base, $index, 8), $amount, 8) !== 0) {
                    return null;
                }
                $address = "sheet:$sheet!A$n:L$n";
                $item = ['address' => $address, 'number' => $number, 'name' => $cells[3], 'code' => $cells[2], 'unit' => $cells[4],
                    'quantity' => $quantity, 'base_price' => $price, 'base_amount' => $base, 'index' => $index, 'amount' => $amount];
                if (isset($position[2])) {
                    if ($parent !== $position[1] || $owner === null) {
                        return null;
                    }
                    $resources[] = $item + ['owner' => $owner];
                } else {
                    $rows[] = $item;
                    $parent = $number;
                    $owner = $address;
                    $total = bcadd($total, $amount, 2);
                }
            }
        }

        return $rows === [] || $totalAddress === null ? null : [
            'addresses' => $region['addresses'], 'rows' => $rows, 'resources' => $resources, 'total_address' => $totalAddress,
        ];
    }

    /** @return numeric-string|null */
    public static function decimal(string $literal, int $scale): ?string
    {
        $value = str_replace(',', '.', $literal);

        return is_numeric($value) && preg_match('/^\d{1,12}(?:\.\d{1,'.$scale.'})?$/D', $value) ? $value : null;
    }
}
