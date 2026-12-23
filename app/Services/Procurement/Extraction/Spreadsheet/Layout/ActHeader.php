<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;

/**
 * В акте графы могут быть объединены или исключены из печатной формы.
 * Проверяем роли по тексту над каждым напечатанным номером, читаем по физическому индексу.
 */
final class ActHeader
{
    /**
     * @param  list<string>  $numbers
     * @param  list<string>  $upper
     * @param  list<string>  $lower
     */
    public static function columns(array $numbers, array $upper, array $lower): ?ColumnMapperColumns
    {
        $printed = [];
        $roles = [];
        $labels = [];
        foreach ($numbers as $index => $raw) {
            $number = trim($raw);
            if ($number === '') {
                continue;
            }
            if (! preg_match('/^(?:[1-9]|1[0-3])$/D', $number) || isset($printed[(int) $number])) {
                return null;
            }
            $printed[(int) $number] = $index;
        }
        $legacy = array_keys($printed) === range(1, 8);
        $short = array_keys($printed) === [1, 2, 3, 4, 5, 6, 13];
        if (! $legacy && ! $short && array_keys($printed) !== range(1, 13)) {
            return null;
        }

        foreach ($printed as $number => $index) {
            $main = self::label($legacy ? ($lower[$index] ?? '') : ($upper[$index] ?? ''));
            $sub = $legacy ? '' : self::label($lower[$index] ?? '');
            $labels[$number] = $sub !== '' ? $sub : $main;
            $roles[$number] = HeaderRoles::classifyHeaderCellRole($labels[$number]);
        }

        if (! isset($printed[1], $printed[2], $printed[3], $printed[4], $printed[5], $printed[6])) {
            return null;
        }

        if ($legacy) {
            if (! isset($printed[7], $printed[8], $labels[8])
                || array_values($roles) !== ['num', 'code', 'name', 'unit', 'qty', 'unit_price', 'coef', 'total']
                || ! str_contains($labels[8], 'текущ')) {
                return null;
            }

            return ColumnMapperColumns::fromPartial([
                'position_no' => $printed[1], 'code' => $printed[2], 'name' => $printed[3],
                'unit' => $printed[4], 'quantity' => $printed[5], 'unit_price_curr' => $printed[6],
                'cost_coefficients' => $printed[7], 'total_price_curr' => $printed[8],
            ]);
        }

        if (! isset($printed[13], $labels[1], $labels[2], $labels[13], $roles[13])
            || $labels[1] !== 'по порядку' || $labels[2] !== 'позиции по смете'
            || array_slice($roles, 2, 4) !== ['code', 'name', 'unit', 'qty_per_unit']
            || HeaderRoles::classifyHeaderCellRole(self::label($upper[$printed[6]] ?? '')) !== 'qty'
            || $roles[13] !== 'total' || ! str_contains($labels[13], 'текущ')) {
            return null;
        }
        if (! $short && array_slice($roles, 6, 6) !== ['coef', 'qty', 'unit_price_base', 'index', 'unit_price_curr', 'coef']) {
            return null;
        }

        return ColumnMapperColumns::fromPartial([
            'position_no' => $printed[1], 'estimate_position_no' => $printed[2], 'code' => $printed[3],
            'name' => $printed[4], 'unit' => $printed[5], 'qty_per_unit' => $printed[6],
            'qty_coefficients' => $printed[7] ?? null, 'quantity' => $printed[8] ?? $printed[6],
            'unit_price_base' => $printed[9] ?? null, 'index_value' => $printed[10] ?? null,
            'unit_price_curr' => $printed[11] ?? null, 'cost_coefficients' => $printed[12] ?? null,
            'total_price_curr' => $printed[13],
        ]);
    }

    /** @param list<string> $row */
    public static function hasDualNumbers(array $row): bool
    {
        $labels = array_map(self::label(...), $row);

        return in_array('по порядку', $labels, true) && in_array('позиции по смете', $labels, true);
    }

    private static function label(string $cell): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $cell)));
    }
}
