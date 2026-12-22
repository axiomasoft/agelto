<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;

/**
 * Нестандартная сетка. Сопоставляем по подписям и проверяем хотя бы одну
 * физическую строку данных. Печатные номера не определяют индексы ячеек.
 */
final class LabelledHeader
{
    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return array{columns:ColumnMapperColumns,grid:string,start:int,end:int}|null
     */
    public static function detect(array $rows): ?array
    {
        $limit = min(256, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            $top = $rows[$i]['cells'];
            if (preg_match('/наименован/iu', implode(' ', $top)) !== 1) {
                continue;
            }

            $next = $rows[$i + 1]['cells'] ?? [];
            $hasSubheaders = count(array_filter($next)) >= 2
                && preg_match('/(?:по порядку|на ед|коэф|всего|за ед|стоимость|количество)/iu', implode(' ', $next)) === 1
                && ! array_any($next, static fn (string $v): bool => CellValue::number($v) !== null);
            $end = $hasSubheaders ? $i + 1 : $i;
            $columns = self::columns($top, $hasSubheaders ? $next : []);
            if ($columns === null) {
                continue;
            }

            if (self::numbered($rows[$end + 1]['cells'] ?? [])) {
                $end++;
            }

            // Количества, коды и цены могут иметь одинаковую запись.
            // Проверяем отдельно именованные графы, не ищем числа по значению.
            foreach (array_slice($rows, $end + 1, 40) as $row) {
                $cells = $row['cells'];
                if (preg_match('/^\d+(?:\.\d+)*\.?$/D', CellValue::cellAt($cells, $columns->position_no))
                    && preg_match('/\pL/u', CellValue::cellAt($cells, $columns->name))
                    && CellValue::cellAt($cells, $columns->unit) !== ''
                    && CellValue::number(CellValue::cellAt($cells, $columns->quantity)) !== null) {
                    $grid = match (true) {
                        $columns->estimate_position_no !== null => 'act',
                        $columns->total_price_curr === null && $columns->total_price_base === null => 'quantities',
                        default => 'labelled',
                    };

                    return ['columns' => $columns, 'grid' => $grid, 'start' => $i, 'end' => $end];
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $top
     * @param  list<string>  $bottom
     */
    private static function columns(array $top, array $bottom): ?ColumnMapperColumns
    {
        $fields = [];
        $money = false;
        $group = '';
        $width = max(count($top), count($bottom));
        for ($index = 0; $index < $width; $index++) {
            $parent = self::label($top[$index] ?? '');
            $leaf = self::label($bottom[$index] ?? '');
            $label = $leaf !== '' ? $leaf : $parent;
            if ($label === '') {
                continue;
            }
            if ($parent !== '') {
                $group = $parent;
            }
            if (preg_match('/\bцен[аыеу]|стоимост|\bруб\b|сумма/u', $parent.' '.$leaf)) {
                $money = true;
            }
            $field = self::field($label);
            if ($leaf !== '') {
                $costGroup = preg_match('/стоимост|\bцен[аыеу]/u', $group) === 1;
                $quantityGroup = HeaderRoles::classifyHeaderCellRole($group) === 'qty';
                if ($quantityGroup && $leaf === 'всего') {
                    $field = 'quantity';
                } elseif ($costGroup && $field === 'qty_per_unit') {
                    $field = str_contains($group, 'баз') ? 'unit_price_base' : 'unit_price_curr';
                } elseif ($costGroup && $leaf === 'всего') {
                    $field = str_contains($group, 'баз') ? 'total_price_base' : 'total_price_curr';
                } elseif (HeaderRoles::classifyHeaderCellRole($leaf) === 'coef') {
                    $field = match (true) {
                        $quantityGroup => 'qty_coefficients',
                        $costGroup => 'cost_coefficients',
                        default => null,
                    };
                }
            }
            if ($field === null) {
                continue;
            }
            if (isset($fields[$field])) {
                // Две графы количества или цены без отдельной роли неоднозначны.
                return null;
            }
            $fields[$field] = $index;
        }

        if (! isset($fields['position_no'], $fields['name'], $fields['unit'], $fields['quantity'])
            || (($money || isset($fields['estimate_position_no']) || isset($fields['unit_price_curr']) || isset($fields['unit_price_base'])) && ! isset($fields['total_price_curr']) && ! isset($fields['total_price_base']))) {
            return null;
        }

        return ColumnMapperColumns::fromPartial($fields);
    }

    private static function label(string $raw): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($raw)));
    }

    private static function field(string $label): ?string
    {
        if (preg_match('/^(?:по порядку|номер по порядку|№\s*п\s*[.\/]\s*п\.?)$/uD', $label)) {
            return 'position_no';
        }
        if (preg_match('/^(?:№\s*)?позиции по смете$/uD', $label)) {
            return 'estimate_position_no';
        }
        if (preg_match('/^(?:ед\.?\s*изм\.?|единица изм\.?)$/uD', $label)) {
            return 'unit';
        }
        if (preg_match('/^ссылк[аи] на /u', $label)) {
            return 'vor_project_link';
        }
        if (preg_match('/^(?:стоимость|итого|всего)(?:,?\s*руб\.?)?$/uD', $label)) {
            return 'total_price_curr';
        }

        $role = HeaderRoles::classifyHeaderCellRole($label);

        return match ($role) {
            'num' => 'position_no',
            'qty' => 'quantity',
            'name', 'code', 'unit', 'qty_formula', 'qty_per_unit', 'unit_price_base', 'unit_price_curr' => $role,
            'index' => 'index_value',
            'unit_price' => 'unit_price_curr',
            'total' => str_contains($label, 'баз') ? 'total_price_base' : 'total_price_curr',
            default => null,
        };
    }

    /** @param list<string> $cells */
    private static function numbered(array $cells): bool
    {
        $last = 0;
        $count = 0;
        foreach ($cells as $cell) {
            if ($cell === '') {
                continue;
            }
            if (! preg_match('/^[1-9]\d?$/D', $cell) || ($last === 0 && $cell !== '1') || (int) $cell <= $last) {
                return false;
            }
            $last = (int) $cell;
            $count++;
        }

        return $count >= 3;
    }
}
