<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;

final readonly class HeaderRoles
{
    public static function resolveContextualHeaderCellRole(
        string $text,
        int $colIdx,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): ?string {
        $role = self::classifyHeaderCellRole($text);

        if ($role === 'qty_per_unit') {
            if ($colIdx === $columns->qty_per_unit) {
                return 'qty_per_unit';
            }

            if (self::isMoneyColumn($colIdx, $columns)) {
                return 'unit_price';
            }

            return 'qty_per_unit';
        }

        if ($role === null && $text === 'всего') {
            if (
                $columns->qty_per_unit !== null
                && $columns->qty_per_unit !== $columns->quantity
                && $colIdx === $columns->qty_per_unit
            ) {
                return 'qty';
            }

            $isMdsUnitTotalCol = $formVariant === EstimateFormVariant::Mds8135_11Col
                && $columns->unit_price_base !== null
                && $colIdx === $columns->unit_price_base;

            if (! $isMdsUnitTotalCol && self::isMoneyColumn($colIdx, $columns)) {
                return 'total';
            }
        }

        return $role;
    }

    private static function isMoneyColumn(int $colIdx, ColumnMapperColumns $columns): bool
    {
        return in_array($colIdx, self::nonNullInts([
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ]), true);
    }

    public static function isNeutralShortHeaderLabel(string $text): bool
    {
        return in_array($text, [
            'всего',
            'в т.ч.',
            'в том числе',
            'из них',
            'чел.-ч',
            'чел-ч',
            'руб.',
            'руб',
            'примечание',
            'примечания',
        ], true);
    }

    private static function classifyHeaderCellRole(string $text): ?string
    {
        if (
            mb_strlen($text, 'UTF-8') <= 25
            && (
                str_contains($text, '№ п/п')
                || str_contains($text, 'п/п')
                || preg_match('/^№(?:\s*(?:п[\.\/]?п\.?|поз(?:иции|\.)?))?$/u', $text) === 1
            )
        ) {
            return 'num';
        }

        foreach (['шифр', 'обоснование', 'код ресурса', 'расценка'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'code';
            }
        }

        foreach ([
            'наименование работ',
            'наименование и техническая характеристика',
            'наименование ресурса',
            'наименование затрат',
            'наименование',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'name';
            }
        }

        foreach ([
            'формула',
            'подсчет объема',
            'подсчёт объёма',
            'подсчет объёма',
            'подсчёт объема',
            'расчет объема',
            'расчёт объёма',
            'расчет объёма',
            'расчёт объема',
            'расчет кол-ва',
            'расчёт кол-ва',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'qty_formula';
            }
        }

        foreach (['индекс пересч', 'код индекса', 'фгис цс', 'госр'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'index';
            }
        }
        if (preg_match('/\bиндекс[а-яё]*\b/u', $text) === 1) {
            return 'index';
        }

        foreach ([
            'эксплуатация машин',
            'экспл. машин',
            'экспл.маш',
            'з/п машинистов',
            'зп машинистов',
            'оплата труда машинист',
            'оплаты труда машинист',
            'машинистов',
            'в т.ч. зпм',
            'в т.ч. отм',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'mds_machines';
            }
        }
        if (
            $text === 'эм'
            || $text === 'зпм'
            || $text === 'отм'
            || preg_match('/^эм(?:\s*(?:\/.*|руб\.?|\([^)]*\)|,.*))?$/u', $text) === 1
            || preg_match('/\b(?:зпм|отм)\b/u', $text) === 1
        ) {
            return 'mds_machines';
        }

        foreach ([
            'оплата труда',
            'осн. з/п',
            'осн. зп',
            'основная з/п',
            'з/п осн',
            'з/п рабочих',
            'зп рабочих',
            'заработная плата рабочих',
            'зарплата рабочих',
            'основная зарплата',
            'основная заработная плата',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'mds_labor';
            }
        }
        if ($text === 'от' || preg_match('/^от(?:\s*(?:руб\.?|\([^)]*\)|,.*))?$/u', $text) === 1) {
            return 'mds_labor';
        }

        if (str_contains($text, 'с учетом коэф') || str_contains($text, 'с учётом коэф')) {
            return 'qty';
        }

        $isQtyColWithCoefNote = (str_contains($text, 'количество') || str_contains($text, 'кол-во'))
            && ! str_starts_with($text, 'коэф')
            && ! str_contains($text, 'к количеству')
            && ! str_contains($text, 'к кол-ву');
        if (! $isQtyColWithCoefNote) {
            foreach (['коэффициент', 'коэф.', 'попр. коэф'] as $keyword) {
                if (str_contains($text, $keyword)) {
                    return 'coef';
                }
            }
            if (preg_match('/\bкоэф\.?\b/u', $text) === 1) {
                return 'coef';
            }
        }

        foreach ([
            'всего затрат',
            'общая стоимость',
            'стоимость в текущих',
            'стоимость в базисных',
            'всего в текущ',
            'всего в баз',
            'всего, руб',
            'всего руб',
            'всего (руб',
            'стоимость всего',
            'сумма',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'total';
            }
        }

        foreach ([
            'на ед. в текущем',
            'на единицу в текущем',
            'на единицу измерения в текущем',
            'в текущем ур',
            'текущем уровне цен',
            'текущей цене',
            'текущая цена',
            'тек. цена',
            'цена в текущ',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price_curr';
            }
        }

        foreach ([
            'на ед. в баз',
            'на единицу в баз',
            'на ед. баз',
            'на единицу баз',
            'в базисном ур',
            'базисном уровне цен',
            'базисная цена',
            'баз. цена',
            'базисная стоимость',
            'цена в баз',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price_base';
            }
        }

        foreach ([
            'цена за единицу',
            'цена за ед',
            'стоимость единицы',
            'сметная стоимость на ед',
            'цена на ед',
            'цена ед',
            'цена, руб',
            'цена руб',
            'цена (руб',
        ] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit_price';
            }
        }

        if (preg_match('/^цена(?:\s*\([^)]*\))?$/u', $text) === 1) {
            return 'unit_price';
        }

        if (
            $text === 'на ед.'
            || $text === 'на ед'
            || $text === 'на единицу'
            || $text === 'на единицу измерения'
            || $text === 'на ед. изм.'
            || $text === 'на ед. изм'
            || (
                (str_contains($text, 'на единицу') || str_contains($text, 'на ед.') || preg_match('/\bна ед\b/u', $text) === 1)
                && ! str_contains($text, 'цен')
                && ! str_contains($text, 'стоим')
                && ! str_contains($text, 'руб')
                && ! str_contains($text, 'текущ')
                && ! str_contains($text, 'баз')
            )
        ) {
            return 'qty_per_unit';
        }

        foreach (['количество', 'кол-во', 'объем работ', 'объём работ', 'объем всего', 'объём всего', 'объем', 'объём'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'qty';
            }
        }

        if ($text === 'ед.' || $text === 'ед') {
            return 'unit';
        }
        foreach (['ед. изм', 'единица измерения', 'ед.изм', 'ед изм'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return 'unit';
            }
        }

        return null;
    }

    /**
     * @param  list<?int>  $values
     * @return list<int>
     */
    public static function nonNullInts(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if ($value !== null) {
                $result[] = $value;
            }
        }

        return $result;
    }
}
