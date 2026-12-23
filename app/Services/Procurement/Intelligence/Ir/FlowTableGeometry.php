<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

/**
 * Временное представление таблицы поверх неизменного IR. Координаты Poppler
 * уже относятся к повёрнутой для показа странице. Не поворачиваем их повторно.
 *
 * @phpstan-type Span array{int,int,int,int}
 * @phpstan-type Word array{text:string,span:Span,left:int,right:int,top:int,bottom:int}
 * @phpstan-type Band list<Word>
 * @phpstan-type Columns array<string,float>
 * @phpstan-type Row array{raw:array<string,string>,geometry_spans:array<string,list<Span>>,geometry_header:array<string,list<Span>>}
 */
final class FlowTableGeometry
{
    /**
     * @param  list<int>  $order
     * @return array<int,array<int,Row>>
     */
    public function rows(DocumentIrEnvelope $ir, array $order, int &$issues): array
    {
        $rows = [];
        $columns = $previous = $folio = null;
        $labels = [];
        $width = null;
        $flow = $ir->meta['flow'] ?? null;
        $complete = is_array($flow) && ($flow['gaps'] ?? null) === [];
        $count = 0;
        foreach ($order as $i) {
            $part = $ir->parts[$i];
            $page = $part['geometry'] ?? null;
            if (! is_array($page) || ! is_array($page['words'] ?? null) || $page['words'] === [] || ! is_int($page['width'] ?? null)) {
                $columns = $previous = $folio = null;

                continue;
            }
            // Наследуем шапку только при явной последовательной нумерации.
            $number = is_array($part['folio'] ?? null) ? ($part['folio']['number'] ?? null) : null;
            if (! is_int($number) || $folio === null || $number !== $folio + 1 || $width !== $page['width']
                || ! $complete) {
                $columns = $previous = null;
            }
            $folio = is_int($number) ? $number : null;
            $width = $page['width'];
            $bands = $this->bands($part, $i, $page['words']);
            if ($bands === []) {
                $columns = $previous = null;
            }
            for ($j = 0; $j < count($bands); $j++) {
                $band = $bands[$j];
                if ($band === []) {
                    $columns = $previous = null;

                    continue;
                }
                if (FlowEstimateParser::field($band[0]['text']) === 'source_position_number') {
                    $header = null;
                    if (! empty($bands[$j + 1]) && $this->adjacent($band, $bands[$j + 1])
                        && preg_match('/^\pL/u', $bands[$j + 1][0]['text'])) {
                        $header = $this->header([...$band, ...$bands[$j + 1]]);
                        if ($header !== null) {
                            $j++;
                        }
                    }
                    $header ??= $this->header($band);
                    $previous = null;
                    $columns = $header['columns'] ?? null;
                    $labels = $header['labels'] ?? [];
                    if ($columns === null) {
                        $issues++;
                    }

                    continue;
                }
                if ($columns === null) {
                    continue;
                }
                $cells = $this->cells($band, $columns);
                $raw = $cells['raw'] ?? [];
                if ($cells === null || preg_match('/^(?:итого|всего|раздел|глава|ндс)\b/iu', $band[0]['text'])) {
                    if ($cells === null) {
                        $issues++;
                    }
                    $columns = $previous = null;

                    continue;
                }
                if (array_values($raw) === array_map('strval', range(1, count($columns)))) {
                    continue;
                }
                if (isset($raw['source_position_number'])) {
                    if (! preg_match('/^[1-9]\d{0,6}[.)]?$/D', $raw['source_position_number'])) {
                        $previous = null;
                        $issues++;

                        continue;
                    }
                    if (++$count > 10000) {
                        $issues++;

                        return $rows;
                    }
                    $block = $band[0]['span'][1];
                    $rows[$i][$block] = $cells + ['geometry_header' => $labels];
                    $previous = [$i, $block];

                    continue;
                }
                if ($previous !== null && ($previous[0] !== $i || ($j > 0 && $this->adjacent($bands[$j - 1], $band)))) {
                    [$p, $b] = $previous;
                    $row = $rows[$p][$b];
                    // Перенос может дополнить пропуски, но не заменить уже прочитанное число.
                    if (array_diff(array_keys(array_intersect_key($row['raw'], $raw)), ['name']) === []
                        && (isset($raw['name']) || isset($raw['quantity']) || isset($raw['total_price_curr']))) {
                        foreach ($raw as $key => $value) {
                            $row['raw'][$key] = trim(($row['raw'][$key] ?? '').' '.$value);
                            $row['geometry_spans'][$key] = [...($row['geometry_spans'][$key] ?? []), ...$cells['geometry_spans'][$key]];
                        }
                        $rows[$p][$b] = $row;

                        continue;
                    }
                }
                $previous = null;
                $issues++;
            }
        }

        return $rows;
    }

    /**
     * Собираем только полностью адресованные строки. Пропуски, конфликт слоёв
     * или явные табличные разделители останавливают наследование граф.
     *
     * @param  array<string,mixed>  $part
     * @param  array<mixed>  $boxes
     * @return list<Band>
     */
    private function bands(array $part, int $i, array $boxes): array
    {
        $byBlock = [];
        foreach ($boxes as $box) {
            if (! is_array($box) || ! array_is_list($box) || count($box) !== 7 || count(array_filter($box, 'is_int')) !== 7) {
                return [];
            }
            /** @var array{int,int,int,int,int,int,int} $box */
            $byBlock[$box[0]][] = $box;
        }
        $bands = [];
        /** @var list<array{text:string,cells?:mixed}> $blocks */
        $blocks = $part['blocks'];
        $folio = is_array($part['folio'] ?? null) ? ($part['folio']['block'] ?? null) : null;
        foreach ($blocks as $j => $block) {
            if ($j === $folio) {
                continue;
            }
            $text = $block['text'];
            $line = [];
            $offset = 0;
            foreach ($byBlock[$j] ?? [] as [, $start, $len, $left, $top, $right, $bottom]) {
                if ($start < $offset || $len <= 0 || $start + $len > strlen($text) || $left >= $right || $top >= $bottom
                    || trim(substr($text, $offset, $start - $offset)) !== '') {
                    $line = [];
                    break;
                }
                $value = substr($text, $start, $len);
                if (! preg_match('/^\S+$/uD', $value)) {
                    $line = [];
                    break;
                }
                $line[] = ['text' => $value, 'span' => [$i, $j, $start, $len], 'left' => $left, 'right' => $right, 'top' => $top, 'bottom' => $bottom];
                $offset = $start + $len;
            }
            if (isset($block['cells']) || $line === [] || trim(substr($text, $offset)) !== '') {
                $bands[] = [];

                continue;
            }
            $last = array_key_last($bands);
            if ($last !== null && $bands[$last] !== [] && $this->sameLine($bands[$last][0], $line[0])) {
                foreach ($line as $word) {
                    $bands[$last][] = $word;
                }
            } else {
                $bands[] = $line;
            }
        }
        foreach ($bands as $j => $band) {
            usort($band, static fn (array $a, array $b): int => $a['left'] <=> $b['left']);
            $right = $top = 0;
            $bottom = PHP_INT_MAX;
            foreach ($band as $word) {
                $top = max($top, $word['top']);
                $bottom = min($bottom, $word['bottom']);
                if ($top >= $bottom || $right > $word['left']) {
                    $band = [];
                    break;
                }
                $right = $word['right'];
            }
            $bands[$j] = $band;
        }

        return $bands;
    }

    /**
     * @param  Word  $a
     * @param  Word  $b
     */
    private function sameLine(array $a, array $b): bool
    {
        $rounding = min($a['bottom'] - $a['top'], $b['bottom'] - $b['top']) >= 5 ? 1 : 0;

        return min($a['bottom'], $b['bottom']) - max($a['top'], $b['top']) > $rounding;
    }

    /**
     * @param  Band  $first
     * @param  Band  $next
     */
    private function adjacent(array $first, array $next): bool
    {
        return $first !== [] && $next[0]['top'] >= $first[0]['bottom'] - 1
            && $next[0]['top'] - $first[0]['bottom'] <= 1.5 * ($first[0]['bottom'] - $first[0]['top']);
    }

    /**
     * @param  Band  $words
     * @return array{columns:Columns,labels:array<string,list<Span>>}|null
     */
    private function header(array $words): ?array
    {
        if (count($words) > 80) {
            return null;
        }
        $indices = array_keys($words);
        usort($indices, static fn (int $a, int $b): int => $words[$a]['left'] <=> $words[$b]['left']);
        $groups = [];
        $right = -1;
        $column = -1;
        foreach ($indices as $n) {
            $word = $words[$n];
            if ($right === -1 || 0.75 * ($word['bottom'] - $word['top']) <= $word['left'] - $right) {
                $column++;
            }
            $groups[$column][$n] = $word;
            $right = max($right, $word['right']);
        }
        $columns = $labels = [];
        foreach ($groups as $index => $group) {
            ksort($group);
            $label = implode(' ', array_column($group, 'text'));
            $field = FlowEstimateParser::field($label);
            if ($field === null || isset($columns[$field])) {
                return null;
            }
            $labels[$field] = array_column($group, 'span');
            $columns[$field] = isset($groups[$index + 1])
                ? (max(array_column($group, 'right')) + min(array_column($groups[$index + 1], 'left'))) / 2
                : INF;
        }

        return isset($columns['source_position_number'], $columns['name'])
            && (isset($columns['quantity']) || isset($columns['total_price_curr']) || isset($columns['total_price_base']))
            ? compact('columns', 'labels') : null;
    }

    /**
     * @param  Band  $band
     * @param  Columns  $columns
     * @return array{raw:array<string,string>,geometry_spans:array<string,list<Span>>}|null
     */
    private function cells(array $band, array $columns): ?array
    {
        $raw = $spans = [];
        foreach ($band as $word) {
            foreach ($columns as $field => $edge) {
                if ($word['left'] >= $edge) {
                    continue;
                }
                if ($word['right'] > $edge) {
                    return null;
                }
                $raw[$field] = isset($raw[$field]) ? $raw[$field].' '.$word['text'] : $word['text'];
                $spans[$field][] = $word['span'];
                break;
            }
        }

        return ['raw' => $raw, 'geometry_spans' => $spans];
    }
}
