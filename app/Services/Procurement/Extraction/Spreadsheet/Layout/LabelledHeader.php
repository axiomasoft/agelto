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
        foreach (array_slice($rows, 0, 256) as $i => $entry) {
            $top = $entry['cells'];
            if (preg_match('/наименован|(?:виды?|описание|название|перечень)\s+работ/iu', implode(' ', $top)) !== 1) {
                continue;
            }

            $next = $rows[$i + 1]['cells'] ?? [];
            $summary = self::certificate($top, $next, $rows, $i) ?? self::summary($top, $rows, $i);
            if ($summary !== null) {
                return $summary;
            }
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

    /**
     * КС-3 имеет три независимых периода. Суммы или порядковые номера
     * не определяют их порядок, поэтому нужны все три подписи.
     *
     * @param  list<string>  $top
     * @param  list<string>  $next
     * @param  list<array{excel_row:int,cells:list<string>}>  $rows
     * @return array{columns:ColumnMapperColumns,grid:string,start:int,end:int}|null
     */
    private static function certificate(array $top, array $next, array $rows, int $start): ?array
    {
        $end = $start;
        if (preg_match('/с\s+начала\b/iu', implode(' ', $next))
            && ! array_any($next, static fn (string $v): bool => CellValue::number($v) !== null)) {
            $end++;
        }
        $headers = array_slice($rows, $start, $end - $start + 1);
        $title = self::label(implode(' ', array_merge(...array_column($headers, 'cells'))));
        if (! str_contains($title, 'с начала') || ! str_contains($title, 'стоимост')
            || str_contains($title, 'млн') || str_contains($title, 'базисн')) {
            return null;
        }
        $fields = [];
        foreach ($headers as $header) {
            foreach ($header['cells'] as $column => $cell) {
                $label = self::label($cell);
                $role = match (true) {
                    preg_match('/^с начала (?:отч[её]тного |текущего )?года\b/u', $label) === 1 => 'ks3_ytd',
                    preg_match('/^с начала (?:проведения работ|строительства|выполнения работ)\b/u', $label) === 1 => 'ks3_from_start',
                    preg_match('/^за отч[её]тный период\b/u', $label) === 1 => 'ks3_period',
                    str_starts_with($label, 'наименован') => 'name',
                    $label === 'код' => 'code',
                    self::field($label) === 'position_no' => 'position_no',
                    default => null,
                };
                if ($role !== null) {
                    if (isset($fields[$role]) && $fields[$role] !== $column) {
                        return null;
                    }
                    $fields[$role] = $column;
                }
            }
        }
        if (! isset($fields['position_no'], $fields['name'], $fields['ks3_from_start'], $fields['ks3_ytd'], $fields['ks3_period'])
            || count(array_unique($fields)) !== count($fields)) {
            return null;
        }
        if (self::numbered($rows[$end + 1]['cells'] ?? [])) {
            $end++;
        }
        foreach (array_slice($rows, $end + 1, 40) as $row) {
            $cells = $row['cells'];
            if (preg_match('/\pL/u', $cells[$fields['name']] ?? '')
                && CellValue::number($cells[$fields['ks3_period']] ?? '') !== null
                && CellValue::number($cells[$fields['ks3_from_start']] ?? '') !== null) {
                return ['columns' => ColumnMapperColumns::fromPartial($fields), 'grid' => 'ks3', 'start' => $start, 'end' => $end];
            }
        }

        return null;
    }

    /**
     * В сводном расчёте нет единицы и количества. Вложенные стоимости
     * строительных, монтажных работ и оборудования не заменяют общий итог.
     *
     * @param  list<string>  $top
     * @param  list<array{excel_row:int,cells:list<string>}>  $rows
     * @return array{columns:ColumnMapperColumns,grid:string,start:int,end:int}|null
     */
    private static function summary(array $top, array $rows, int $start): ?array
    {
        if (! preg_match('/глав|объект|(?:номера?|№+)\s+смет/iu', implode(' ', $top))) {
            return null;
        }

        // Вертикальные части подписей соединяем только в пределах одной графы.
        // Вторая и третья строки могут уточнять уровень цен и масштаб.
        $end = $start;
        $labels = $top;
        while ($end < $start + 2 && isset($rows[$end + 1])) {
            $next = $rows[$end + 1]['cells'];
            if (array_any($next, static fn (string $v): bool => CellValue::number($v) !== null)
                || ! preg_match('/строительн|монтажн|оборудован|прочих\s+затрат|сметн\pL*\s+стоимост|(?:млн|тыс)\.?\s*руб|(?:базисн|текущ)\pL*\s+цен/iu', implode(' ', $next))) {
                break;
            }
            $end++;
            foreach ($next as $column => $value) {
                $labels[$column] = trim(($labels[$column] ?? '').' '.$value);
            }
        }
        $title = self::label(implode(' ', $labels));
        if (! preg_match('/сметн\pL*\s+стоимост/u', $title)) {
            return null;
        }
        $fields = [];
        foreach ($labels as $index => $cell) {
            $label = self::label($cell);
            $role = match (true) {
                preg_match('/^(?:общая|итого|всего)\s*(?:сметная\s+)?стоимост|^всего(?:,?\s*тыс\.?\s*руб\.?)?$/u', $label) === 1 => 'total',
                preg_match('/^(?:номера?|№+)\s*(?:объектных\s+)?смет|^обоснование/u', $label) === 1 => 'code',
                str_starts_with($label, 'наименован') => 'name',
                self::field($label) === 'position_no' => 'position_no',
                default => null,
            };
            if ($role !== null) {
                if (isset($fields[$role]) && $fields[$role] !== $index) {
                    return null;
                }
                $fields[$role] = $index;
            }
        }
        if (! isset($fields['total'], $fields['name'], $fields['position_no']) || count(array_unique($fields)) !== count($fields)
            || (str_contains($title, 'базисн') && str_contains($title, 'текущ')) || str_contains($title, 'млн')) {
            return null;
        }
        if (self::numbered($rows[$end + 1]['cells'] ?? [])) {
            $end++;
        }
        foreach (array_slice($rows, $end + 1, 40) as $row) {
            $cells = $row['cells'];
            $position = $cells[$fields['position_no']] ?? '';
            $code = isset($fields['code']) ? ($cells[$fields['code']] ?? '') : '';
            if ((preg_match('/^\d+(?:\.\d+)*\.?$/D', $position)
                || ($position === '' && preg_match('/^(?:(?:ЛСР|ОСР|ЛС|ОС)\s*№?\s*)?\d+(?:[-.]\d+)+$/iuD', $code)))
                && preg_match('/\pL/u', $cells[$fields['name']] ?? '')
                && CellValue::number($cells[$fields['total']] ?? '') !== null) {
                $fields[str_contains($title, 'базисн') ? 'total_price_base' : 'total_price_curr'] = $fields['total'];
                unset($fields['total']);

                return ['columns' => ColumnMapperColumns::fromPartial($fields), 'grid' => 'summary', 'start' => $start, 'end' => $end];
            }
        }

        return null;
    }

    private static function label(string $raw): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($raw)));
    }

    private static function field(string $label): ?string
    {
        if (preg_match('/^(?:№\s*№?|n)\s*(?:п\s*[.\/]?\s*п\.?|по\s+порядку)?$/uD', $label)) {
            return 'position_no';
        }
        if (preg_match('/^(?:виды?\s+работ|описание\s+работ|название\s+работ|перечень\s+работ)/u', $label)) {
            return 'name';
        }
        if (preg_match('/^(?:ед\.?\s*измер(?:ения)?\.?|единиц[аы]\s+изм\.?|ед\.?\s*изм\.?)$/uD', $label)) {
            return 'unit';
        }
        if (preg_match('/^кол[.\s\-]*во\b/u', $label)) {
            return 'quantity';
        }
        if (preg_match('/^(?:по порядку|номер по порядку)$/uD', $label)) {
            return 'position_no';
        }
        if (preg_match('/^(?:№\s*)?позиции по смете$/uD', $label)) {
            return 'estimate_position_no';
        }
        if (preg_match('/^ссылк[аи] на /u', $label)) {
            return 'vor_project_link';
        }
        if (preg_match('/^(?:стоимость|цена)\s+(?:за|на)\s+(?:1\s*)?(?:единицу|ед\.?|шт\.?)(?:\s|,|$)/u', $label)) {
            return str_contains($label, 'баз') ? 'unit_price_base' : 'unit_price_curr';
        }
        if (preg_match('/^(?:стоимость|итого|всего)(?:\s+(?:работ|товар[аов]*|услуг|материалов|оборудования))?(?:\s+(?:с|без)\s+ндс)?(?:,?\s*\(?руб\.?\)?)?$/uD', $label)) {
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
