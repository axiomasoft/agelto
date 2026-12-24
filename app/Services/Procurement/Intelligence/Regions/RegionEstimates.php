<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Узкая детерминированная ветка для нумерованной ведомости с ценой и суммой.
 * Неизвестная строка отменяет распознавание всей партии.
 *
 * @phpstan-type Item array{address:string,number:string,name:string,unit:string,quantity:numeric-string,price?:numeric-string,amount:numeric-string,code?:string,base_price?:numeric-string,base_amount?:numeric-string,index?:numeric-string}
 * @phpstan-type IndexedResource array{address:string,owner:string,number:string,name:string,unit:string,code:string,quantity:numeric-string,base_price:numeric-string,base_amount:numeric-string,index:numeric-string,amount:numeric-string}
 * @phpstan-type Table array{addresses:list<string>,rows:non-empty-list<Item>,resources?:list<IndexedResource>,total_address?:string,continuations?:list<array{string,string}>}
 */
final readonly class RegionEstimates
{
    public const string VERSION = 'region_estimates_v1';

    public function __construct(private RegionPlanner $planner = new RegionPlanner) {}

    /** @return list<Table> */
    public function parse(DocumentIrEnvelope $ir): array
    {
        return ($ir->meta['gaps'] ?? null) === [] ? $this->inspect($ir) : [];
    }

    /**
     * A supplemental sheet can supply context for review only. The publication
     * path calls parse() and always rejects a gap in the prepared representation.
     *
     * @return list<Table>
     */
    public function inspect(DocumentIrEnvelope $ir): array
    {
        $gaps = $ir->meta['gaps'] ?? null;
        if ($ir->piiState !== PiiState::Clean || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW || ! is_array($gaps)) {
            return [];
        }
        if ($gaps !== []) {
            $sheets = $ir->supplementalRows();
            foreach ($gaps as $gap) {
                if (! is_string($gap) || ! preg_match('/^supplemental_sheet:(\d+)$/D', $gap, $match)
                    || ! isset($sheets[(int) $match[1]])) {
                    return [];
                }
            }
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
            if (preg_match('/^sheet:\d+!A\d+:L\d+$/D', $region['addresses'][0])) {
                $indexed = null;
                if ($region['evidence'] === 'table_header') {
                    foreach ($ir->parts as $part => $content) {
                        if (is_int($content['source_sheet'] ?? null) && str_starts_with($region['addresses'][0], 'sheet:'.$content['source_sheet'].'!')) {
                            $form = CurrentPriceEstimate::read($ir, $part);
                            if ($form !== null && $form['region'] === $region) {
                                $indexed = $form['table'];
                            }
                            break;
                        }
                    }
                } else {
                    $indexed = IndexedEstimate::parse($ir, $region);
                }
                if ($indexed === null) {
                    return [];
                }
                $tables[] = $indexed;

                continue;
            }
            $lines = explode("\n", rtrim($region['text'], "\n"));
            // В хвост плана добавлены источники формул. Они не создают платёжных строк.
            $own = explode('!', $region['addresses'][0])[0];
            $grid = str_starts_with($own, 'sheet:');
            $end = $grid ? (int) preg_replace('/^.*:[A-Z]+/', '', $region['addresses'][0]) : 0;
            $header = false;
            $headerAddress = null;
            $continued = false;
            $links = [];
            $carry = false;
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
                if ($closed) {
                    return [];
                }
                if (! $grid) {
                    if (preg_match('/^продолжение(?: сметы| таблицы)?$/iuD', $text)) {
                        if ($continued || $rows === [] || $headerAddress === null
                            || ! preg_match('~^page:(\d+)/block:1$~D', $address, $page)
                            || ! str_starts_with(end($rows)['address'], 'page:'.((int) $page[1] - 1).'/')) {
                            return [];
                        }
                        $continued = true;
                        $carry = false;

                        continue;
                    }
                    if ($carry) {
                        return [];
                    }
                    if (preg_match('/^перенос\h+(\d{1,12}(?:[.,]\d{1,2})?)$/iuD', $text, $transfer)) {
                        $subtotal = str_replace(',', '.', $transfer[1]);
                        if ($continued || $rows === [] || ! is_numeric($subtotal) || bccomp($sum, $subtotal, 2) !== 0) {
                            return [];
                        }
                        $carry = true;

                        continue;
                    }
                    if ($continued && $headerAddress !== null) {
                        $links[] = [$address, $headerAddress];
                        $continued = false;
                    }
                    $text = preg_replace('/\h*\|\h*/u', "\t", $text) ?? $text;
                }
                if (preg_match('/^(?:№|номер)\h+(?:наименование(?: работ)?|работа)\h+ед\.?\h*изм\.?\h+(?:количество|объ[её]м)\h+цена\h+(?:сумма|стоимость)$/iuD', $text)) {
                    $header = true;
                    $headerAddress = $address;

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
                $cells = $grid || str_contains($text, "\t") ? explode("\t", $text) : preg_split('/\h{2,}/u', trim($text));
                if (! $header || ! is_array($cells) || count($cells) !== 6 || isset($seen[$address])
                    || ! preg_match('/^[1-9]\d{0,6}$/D', $cells[0]) || (int) $cells[0] !== count($rows) + 1
                    || ! preg_match('/\pL/u', $cells[1]) || trim($cells[2]) === '' || count($seen) >= 1000) {
                    return [];
                }
                // An OOXML cache can retain formatting zeros beyond the monetary scale.
                // Do not round a nonzero fraction of a kopeck.
                if (preg_match('/^(\d{1,12}[.,]\d{2})0{1,11}$/D', $cells[5], $scaled)) {
                    $cells[5] = $scaled[1];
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
            if ($rows === [] || $continued || $carry || ($links !== [] && ! $closed)) {
                return [];
            }
            $table = ['addresses' => $region['addresses'], 'rows' => $rows];
            if ($links !== []) {
                $table['continuations'] = $links;
            }
            $tables[] = $table;
        }

        return $tables;
    }
}
