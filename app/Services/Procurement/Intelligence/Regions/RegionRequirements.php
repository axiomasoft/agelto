<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;

/**
 * Addressed evidence for offline review. This cannot substitute for a validated
 * proposal, provider receipt or the publication gate of the current run.
 *
 * @phpstan-type Requirement array{address:string,name:string,unit?:string,kind?:string,quantity?:string,min?:string,max?:string,except?:list<string>}
 * @phpstan-type Table array{addresses:list<string>,rows:list<Requirement>,unresolved:list<string>}
 */
final class RegionRequirements
{
    private const string DECIMAL = '[0-9]{1,12}(?:[.,][0-9]{1,7})?';

    /** @return list<Table> */
    public static function inspect(DocumentIrEnvelope $ir): array
    {
        if ($ir->piiState !== PiiState::Clean || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW) {
            return [];
        }
        $tables = [];
        foreach ((new RegionPlanner)->plan($ir) as $region) {
            if ($region['analyzer'] !== 'tech_spec' || strlen($region['text']) > 262144) {
                continue;
            }
            $rows = $unresolved = [];
            $header = false;
            foreach (array_slice(explode("\n", rtrim($region['text'], "\n")), 1) as $line) {
                if (! preg_match('/^\[([^\]]+)\] (.+)$/uD', $line, $match)) {
                    return [];
                }
                [, $address, $text] = $match;
                if (preg_match('/^(sheet:\d+)!A(\d+):([A-Z]+)\2$/D', $address, $area)) {
                    [, $sheet, $n, $end] = $area;
                    if (preg_match('/^(?:№(?: п\/п)?|номер)\tНаименование(?: работ| товара)?\tЕд\.? *изм\.?\t(?:Количество|Объ[её]м)(?:\t|$)/iu', $text)) {
                        $header = true;

                        continue;
                    }
                    $cells = explode("\t", $text);
                    if ($header && count($cells) === ord($end) - 64 && count($cells) >= 4
                        && ctype_digit($cells[0]) && preg_match('/\pL/u', $cells[1]) && $cells[2] !== ''
                        && preg_match('/^'.self::DECIMAL.'$/D', $cells[3])) {
                        $rows[] = ['address' => "$sheet!B$n:D$n", 'name' => $cells[1], 'unit' => $cells[2],
                            'quantity' => str_replace(',', '.', $cells[3])];

                        continue;
                    }
                    if ($end === 'A') {
                        $address = "$sheet!A$n";
                    }
                }
                $requirement = self::line($address, $text);
                if ($requirement === null) {
                    $unresolved[] = $address;
                } else {
                    $rows[] = $requirement;
                }
            }
            $tables[] = ['addresses' => $region['addresses'], 'rows' => $rows, 'unresolved' => $unresolved];
        }

        return $tables;
    }

    /** @return Requirement|null */
    private static function line(string $address, string $text): ?array
    {
        $text = preg_replace('/^Требование\h*:\h*/iu', '', trim($text)) ?? '';
        if (preg_match('/^[\pL -]{2,80} должен(?:а|ы|о)? [\pL -]{3,160}\.$/iuD', $text)) {
            return ['address' => $address, 'name' => $text];
        }
        if (preg_match('/^Пример ошибки:\h+([\pL -]{3,180})\.$/iuD', $text, $error)) {
            return ['address' => $address, 'name' => $error[1], 'kind' => 'negative_example'];
        }
        $decimal = self::DECIMAL;
        if (preg_match('/^Поставка ('.$decimal.') ([\pL]+) ([\pL -]+)\.?$/iuD', $text, $m)) {
            return ['address' => $address, 'name' => $m[3], 'quantity' => str_replace(',', '.', $m[1]), 'unit' => $m[2]];
        }
        if (! preg_match('/^([\pL][\pL -]{0,120}?) (не менее|не более|от) ('.$decimal.')(?: до ('.$decimal.'))? ([\pL²³%]+)(?:, кроме ('.$decimal.') \5)?\.?$/iuD', $text, $m)) {
            return null;
        }
        $range = mb_strtolower($m[2]) === 'от';
        if ($range !== ($m[4] !== '')) {
            return null;
        }
        $number = static fn (string $s): string => str_replace(',', '.', $s);
        $bound = $number($m[3]);
        $row = ['address' => $address, 'name' => $m[1], 'unit' => $m[5]];
        if ($range) {
            $max = $number($m[4]);
            if (! is_numeric($bound) || ! is_numeric($max) || bccomp($bound, $max, 7) > 0) {
                return null;
            }
            $row['min'] = $bound;
            $row['max'] = $max;
            if (isset($m[6])) {
                $except = $number($m[6]);
                if (! is_numeric($except) || bccomp($except, $bound, 7) < 0 || bccomp($except, $max, 7) > 0) {
                    return null;
                }
                $row['except'] = [$except];
            }
        } elseif (! isset($m[6])) {
            $row[mb_strtolower($m[2]) === 'не менее' ? 'min' : 'max'] = $bound;
        } else {
            return null;
        }

        return $row;
    }
}
