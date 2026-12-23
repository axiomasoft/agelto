<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

/**
 * Разбор для проверки, когда -layout сохранил пробелы между графами,
 * а координат слов нет. Индексы относятся к байтам текста блока.
 *
 * @phpstan-import-type Row from FlowTableGeometry
 * @phpstan-import-type Span from FlowTableGeometry
 *
 * @phpstan-type Carry array{int,array<string,list<Span>>,int}
 */
final class FlowTextTable
{
    /**
     * @param  list<int>  $order
     * @param  array<int,array<int,Row>>  $rows
     */
    public static function supplement(DocumentIrEnvelope $ir, array $order, array &$rows, int &$issues): void
    {
        if (! in_array($ir->sourceExt, ['pdf', 'rtf', 'doc', 'docx', 'odt'], true)) {
            return;
        }
        $remaining = 10000 - array_sum(array_map('count', $rows));
        $carry = null;
        foreach ($order as $i) {
            $carry = self::page($ir, $i, $carry, $rows, $remaining, $issues);
            if ($remaining < 0) {
                break;
            }
        }
    }

    /**
     * @param  Carry|null  $carry
     * @param  array<int,array<int,Row>>  $rows
     * @return Carry|null
     */
    private static function page(DocumentIrEnvelope $ir, int $i, ?array $carry, array &$rows, int &$remaining, int &$issues): ?array
    {
        /** @var list<array{text:string,cells?:mixed}> $blocks */
        $blocks = $ir->parts[$i]['blocks'];
        $header = $expected = null;
        if ($carry !== null && $carry[0] === $i && preg_match('/^продолжение\h+(?:сметы|таблицы)$/iuD', $blocks[0]['text'] ?? '')) {
            [, $header, $expected] = $carry;
        }
        foreach ($blocks as $j => $block) {
            if ($j === 0 && $header !== null) {
                continue;
            }
            if (isset($rows[$i][$j]) || isset($block['cells']) || strlen($block['text']) > 4096) {
                $header = $expected = null;

                continue;
            }
            $parts = preg_split('/ {2,}/', $block['text'], 33, PREG_SPLIT_OFFSET_CAPTURE);
            if ($parts === false || count($parts) < 3 || count($parts) > 32) {
                $header = $expected = null;

                continue;
            }
            if (FlowEstimateParser::field($parts[0][0]) === 'source_position_number') {
                $header = self::header($parts, $i, $j);
                $expected = null;

                continue;
            }
            if ($header === null) {
                continue;
            }
            if (array_column($parts, 0) === array_map('strval', range(1, count($header)))) {
                continue;
            }
            $row = self::row($parts, $i, $j, $header);
            if ($row === null || ($expected !== null && (int) $row['raw']['source_position_number'] !== $expected)) {
                $header = $expected = null;

                continue;
            }
            if (--$remaining < 0) {
                $issues++;

                return null;
            }
            $expected = null;
            $rows[$i][$j] = $row;
            $issues++;
            if ($j === count($blocks) - 1) {
                return [$i + 1, $header, (int) $row['raw']['source_position_number'] + 1];
            }
        }

        return null;
    }

    /**
     * @param  list<array{string,int}>  $parts
     * @return array<string,list<Span>>|null
     */
    private static function header(array $parts, int $i, int $j): ?array
    {
        $labels = [];
        foreach ($parts as [$text, $start]) {
            $field = FlowEstimateParser::field($text);
            if ($field === null || isset($labels[$field])) {
                return null;
            }
            $labels[$field] = [[$i, $j, $start, strlen($text)]];
        }

        return isset($labels['name']) && (isset($labels['quantity']) || isset($labels['total_price_curr'])
            || isset($labels['total_price_base'])) ? $labels : null;
    }

    /**
     * @param  list<array{string,int}>  $parts
     * @param  array<string,list<Span>>  $labels
     * @return Row|null
     */
    private static function row(array $parts, int $i, int $j, array $labels): ?array
    {
        if (count($parts) !== count($labels) || ! preg_match('/^[1-9]\d{0,6}[.)]?$/D', $parts[0][0])) {
            return null;
        }
        $raw = $spans = [];
        foreach (array_keys($labels) as $k => $field) {
            [$value, $offset] = $parts[$k];
            if (! in_array($field, ['source_position_number', 'name', 'unit', 'code'], true)
                && FlowStructure::decimal($value) === null) {
                return null;
            }
            $raw[$field] = $value;
            $spans[$field] = [[$i, $j, $offset, strlen($value)]];
        }

        return ['raw' => $raw, 'geometry_spans' => $spans, 'geometry_header' => $labels, 'column_source' => 'layout'];
    }
}
