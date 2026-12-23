<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/** The reserve is an independent quantity. It is never added to an order. */
final class Specification
{
    /** @return list<array{addresses:list<string>,rows:list<array<string,string|bool>>}> */
    public static function inspect(DocumentIrEnvelope $ir): array
    {
        if ($ir->sourceExt !== 'xlsx' || $ir->piiState !== PiiState::Clean || ! is_array($ir->meta['gaps'] ?? null)) {
            return [];
        }
        $parts = [];
        foreach ($ir->parts as $index => $part) {
            if (is_int($part['source_sheet'] ?? null)) {
                $parts[$part['source_sheet']] = $index;
            }
        }
        $tables = [];
        $budget = 2048;
        foreach ((new RegionPlanner)->plan($ir) as $region) {
            if ($region['analyzer'] !== 'specification' || count($region['addresses']) !== 1
                || ! preg_match('/^sheet:(\d+)!A(\d+):[EF](\d+)$/D', $region['addresses'][0], $range)
                || ! isset($parts[(int) $range[1]])) {
                continue;
            }
            $rows = [];
            $start = (int) $range[2];
            $header = false;
            foreach ($ir->sourceRows($parts[(int) $range[1]]) as $n => $cells) {
                if ($n <= $start || $n > (int) $range[3]) {
                    continue;
                }
                if (--$budget < 0) {
                    return [];
                }
                if (! $header) {
                    if ($n !== $start + 1 || ! preg_match('/^(?:товар|наименование)\tколичество\tрезерв\tцена\tсумма$/iuD',
                        implode("\t", array_map(static fn (int $i): string => $cells[$i] ?? '', range(1, 5))))) {
                        continue 2;
                    }
                    $header = true;

                    continue;
                }
                $prefix = "sheet:$range[1]!";
                $name = $cells[1] ?? '';
                $quantity = IndexedEstimate::decimal($cells[2] ?? '', 7);
                $reserve = IndexedEstimate::decimal($cells[3] ?? '', 7);
                if (! preg_match('/^\pL.{0,299}$/uD', $name) || $quantity === null || $reserve === null) {
                    continue 2;
                }
                $rows[] = ['address' => $prefix."A$n:C$n", 'name' => $name, 'quantity' => $quantity, 'reserve' => $reserve];
                $price = IndexedEstimate::decimal($cells[4] ?? '', 6);
                $amount = IndexedEstimate::decimal($cells[5] ?? '', 2);
                $address = $prefix."D$n:E$n";
                if ($price === null || $amount === null) {
                    $rows[] = ['address' => $address, 'reason' => 'unresolved_price', 'keep_original' => true];
                } elseif (bccomp(bcmul($quantity, $price, 13), $amount, 13) !== 0) {
                    $rows[] = ['address' => $address, 'reason' => 'amount_mismatch', 'keep_original' => true];
                } else {
                    $rows[] = ['address' => $address, 'price' => $price, 'amount' => $amount];
                }
            }
            if ($rows !== []) {
                $tables[] = ['addresses' => $region['addresses'], 'rows' => $rows];
            }
        }

        return $tables;
    }
}
