<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate\Presentation;

final class EstimateNumber
{
    /** Форматирует точные десятичные значения без преобразования во float. */
    public static function format(string|int|null $value, int $minFraction = 0): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        [$integer, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');
        $integer = preg_replace('/(?<=\d)(?=(\d{3})+$)/', ' ', $integer) ?? $integer;
        $fraction = str_pad(rtrim($fraction, '0'), $minFraction, '0');

        return $integer.($fraction === '' ? '' : ','.$fraction);
    }
}
