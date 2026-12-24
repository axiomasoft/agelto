<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

/**
 * В восьмиграфном сводном расчёте итог отделён от четырёх составляющих.
 * Подписи могут располагаться над несколькими графами, но линейка номеров
 * даёт физические центры каждой графы, в том числе пустой в строках данных.
 *
 * @phpstan-import-type Band from FlowTableGeometry
 * @phpstan-import-type Columns from FlowTableGeometry
 * @phpstan-import-type Span from FlowTableGeometry
 */
final class FlowSummaryHeader
{
    /**
     * Если Poppler не связал слова с координатами, для проверки сводной
     * таблицы пробуем столбцы -layout. Только страница с явной линейкой.
     * Эти номера символов не записываются в IR как координаты PDF.
     *
     * @param  array<string,mixed>  $part
     * @return list<Band>
     */
    public static function layout(DocumentIrEnvelope $ir, int $i, array $part, int $first): array
    {
        $separators = $ir->meta['separators'] ?? null;
        /** @var list<array{text:string,cells?:mixed,line:int}> $blocks */
        $blocks = $part['blocks'];
        if (! is_array($separators) || count($blocks) > 2000
            || ! in_array($ir->sourceExt, ['pdf', 'rtf', 'doc', 'docx', 'odt'], true)
            || ! array_any($blocks, static fn (array $b): bool => preg_match('/^1 +2 +3 +4 +5 +6 +7 +8$/D', $b['text']) === 1)) {
            return [];
        }
        $bands = [];
        $remaining = 10000;
        foreach ($blocks as $j => $block) {
            $gap = $separators[$first + $j] ?? null;
            $text = $block['text'];
            if (! is_string($gap) || isset($block['cells']) || strlen($text) > 4096
                || str_contains($text, "\t") || ! preg_match('/(?:^|\n)( *)$/D', $gap, $indent)) {
                $bands[] = [];

                continue;
            }
            $x = strlen($indent[1]);
            $top = $block['line'];
            $end = 0;
            $band = [];
            preg_match_all('/\S+/u', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$value, $start]) {
                if (--$remaining < 0) {
                    return [];
                }
                $x += mb_strlen(substr($text, $end, $start - $end));
                $right = $x + mb_strlen($value);
                $band[] = ['text' => $value, 'span' => [$i, $j, $start, strlen($value)],
                    'left' => $x, 'right' => $right, 'top' => $top, 'bottom' => $top + 1];
                $x = $right;
                $end = $start + strlen($value);
            }
            $bands[] = $band;
        }

        return $bands;
    }

    /**
     * @param  list<Band>  $bands
     * @return array{columns:Columns,labels:array<string,list<Span>>,scale:int}|null
     */
    public static function read(array $bands, int $index): ?array
    {
        $ruler = $bands[$index];
        if (array_column($ruler, 'text') !== ['1', '2', '3', '4', '5', '6', '7', '8']) {
            return null;
        }
        $centers = [];
        foreach ($ruler as $n => $word) {
            $centers[$n + 1] = ($word['left'] + $word['right']) / 2;
        }
        if (min($centers[2] - $centers[1], $centers[3] - $centers[2], $centers[4] - $centers[3],
            $centers[5] - $centers[4], $centers[6] - $centers[5], $centers[7] - $centers[6], $centers[8] - $centers[7]) < 4) {
            return null;
        }
        $first = ($centers[1] + $centers[2]) / 2;
        // Графа названия обычно значительно шире соседних. Ограничиваем её
        // со стороны шифра и первой денежной графы по их соседям.
        $nameStart = $centers[2] + min(($centers[3] - $centers[2]) / 2, 0.7 * ($centers[2] - $centers[1]));
        $moneyStart = $centers[4] - min(($centers[4] - $centers[3]) / 2, ($centers[5] - $centers[4]) / 2);
        $totalStart = ($centers[7] + $centers[8]) / 2;
        $heading = [];
        for ($j = $index - 1; $j >= max(0, $index - 10); $j--) {
            $band = $bands[$j];
            if ($band === [] || preg_match('/^\d+[.)]?$/D', $band[0]['text'])) {
                break;
            }
            if (count($heading) + count($band) > 160) {
                return null;
            }
            $heading = [...$band, ...$heading];
        }
        $labels = [];
        $text = implode(' ', array_column($heading, 'text'));
        if (! preg_match('/сметн/iu', $text) || ! preg_match('/стоимост/iu', $text)
            || ! preg_match('/глав|объект/iu', $text) || preg_match('/млн|миллион/iu', $text)
            || (preg_match('/базисн/iu', $text) && preg_match('/текущ/iu', $text))) {
            return null;
        }
        $total = preg_match('/базисн/iu', $text) ? 'total_price_base' : 'total_price_curr';
        foreach ($heading as $word) {
            $x = ($word['left'] + $word['right']) / 2;
            $field = match (true) {
                $x < $first && FlowEstimateParser::field($word['text']) === 'source_position_number' => 'source_position_number',
                $x >= $first && $x < $nameStart && preg_match('/^(?:номер|смет|обоснован|№)/iu', $word['text']) => 'code',
                $x >= $nameStart && $x < $moneyStart && preg_match('/^наименован/iu', $word['text']) => 'name',
                $x >= $totalStart && preg_match('/^(?:всего|общая|итого|итоговая)\b/iu', $word['text']) => $total,
                preg_match('/^тыс\.?$/iu', $word['text']) => 'unit_scale_rub',
                default => null,
            };
            if ($field !== null && ! isset($labels[$field])) {
                $labels[$field][] = $word['span'];
            }
        }
        if (! isset($labels['source_position_number'], $labels['code'], $labels['name'], $labels[$total])) {
            return null;
        }
        $columns = ['source_position_number' => $first, 'code' => $nameStart, 'name' => $moneyStart];
        for ($n = 4; $n <= 7; $n++) {
            $columns['column_'.$n] = ($centers[$n] + $centers[$n + 1]) / 2;
        }
        $columns[$total] = INF;
        foreach (array_keys($columns) as $k => $field) {
            $labels[$field][] = $ruler[$k]['span'];
        }
        $scale = preg_match('/тыс\.?\h*руб/iu', $text) ? 1000 : 1;

        return compact('columns', 'labels', 'scale');
    }
}
