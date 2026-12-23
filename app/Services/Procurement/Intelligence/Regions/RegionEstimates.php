<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Узкая детерминированная ветка для нумерованной ведомости с ценой и суммой.
 * Неизвестная строка отменяет распознавание всей партии.
 *
 * @phpstan-type Item array{address:string,number:string,name:string,unit:string,quantity:numeric-string,price:numeric-string,amount:numeric-string}
 * @phpstan-type Table array{addresses:list<string>,rows:non-empty-list<Item>}
 */
final readonly class RegionEstimates
{
    public const string VERSION = 'region_estimates_v1';

    public function __construct(private RegionPlanner $planner = new RegionPlanner) {}

    /** @return list<Table> */
    public function parse(DocumentIrEnvelope $ir): array
    {
        if ($ir->piiState !== PiiState::Clean || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW
            || ($ir->meta['gaps'] ?? null) !== []) {
            return [];
        }
        $tables = [];
        $seen = [];
        foreach ($this->planner->plan($ir) as $region) {
            if ($region['analyzer'] !== 'estimate') {
                continue;
            }
            if (strlen($region['text']) > 262144) {
                return [];
            }
            $lines = explode("\n", rtrim($region['text'], "\n"));
            // В хвост плана добавлены источники формул. Они не создают платёжных строк.
            $own = explode('!', $region['addresses'][0])[0];
            $grid = str_starts_with($own, 'sheet:');
            $end = $grid ? (int) preg_replace('/^.*:[A-Z]+/', '', $region['addresses'][0]) : 0;
            $header = false;
            $closed = false;
            $sum = '0';
            $rows = [];
            foreach ($lines as $index => $line) {
                if (! preg_match('/^\[([^\]]+)\] (.+)$/uD', $line, $m)) {
                    return [];
                }
                [, $address, $text] = $m;
                if ($index === 0) {
                    continue;
                }
                if ($grid && (! str_starts_with($address, $own.'!') || ! preg_match('/!A(\d+):[A-Z]+\1$/D', $address, $row)
                    || (int) $row[1] > $end)) {
                    break;
                }
                if (! $grid && preg_match('/^продолжение(?: сметы| таблицы)?$/iuD', $text)) {
                    continue;
                }
                if ($closed) {
                    return [];
                }
                if (preg_match('/^(?:№|номер)\h+(?:наименование(?: работ)?|работа)\h+ед\.?\h*изм\.?\h+(?:количество|объ[её]м)\h+цена\h+(?:сумма|стоимость)$/iuD', $text)) {
                    $header = true;

                    continue;
                }
                if (preg_match('/^итого\h+(\d{1,12}(?:[.,]\d{1,2})?)$/iuD', $text, $total)) {
                    $declared = str_replace(',', '.', $total[1]);
                    if ($rows === [] || ! is_numeric($declared) || bccomp($sum, $declared, 2) !== 0) {
                        return [];
                    }
                    $closed = true;

                    continue;
                }
                $cells = $grid ? explode("\t", $text) : preg_split('/\h{2,}/u', trim($text));
                if (! $header || ! is_array($cells) || count($cells) !== 6 || isset($seen[$address])
                    || ! preg_match('/^[1-9]\d{0,6}$/D', $cells[0]) || (int) $cells[0] !== count($rows) + 1
                    || ! preg_match('/\pL/u', $cells[1]) || trim($cells[2]) === '' || count($seen) >= 1000) {
                    return [];
                }
                [$number, $name, $unit, $quantity, $price, $amount] = array_map(static fn (string $s) => trim($s), $cells);
                foreach ([3 => 7, 4 => 6, 5 => 2] as $i => $scale) {
                    if (! preg_match('/^\d{1,12}(?:[.,]\d{1,'.$scale.'})?$/D', $cells[$i])) {
                        return [];
                    }
                }
                [$quantity, $price, $amount] = str_replace(',', '.', [$quantity, $price, $amount]);
                if (! is_numeric($quantity) || ! is_numeric($price) || ! is_numeric($amount) || bccomp(bcmul($quantity, $price, 13), $amount, 13) !== 0) {
                    return [];
                }
                $sum = bcadd($sum, $amount, 2);
                $seen[$address] = true;
                $rows[] = compact('address', 'number', 'name', 'unit', 'quantity', 'price', 'amount');
            }
            if ($rows === []) {
                return [];
            }
            $tables[] = ['addresses' => $region['addresses'], 'rows' => $rows];
        }

        return $tables;
    }
}
