<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Services\Procurement\Prepare\DocxStructure;

/**
 * Проекция логических ячеек Word на блоки отрисованной страницы.
 * Подменяет только локальное представление анализатора.
 *
 * @phpstan-import-type Block from FlowEstimateParser
 */
final class FlowWordTable
{
    /**
     * @param  array<int,list<Block>>  $pages
     * @return array<int,array<int,true>>
     */
    public static function apply(DocumentIrEnvelope $ir, array &$pages): array
    {
        $covered = [];
        foreach ($pages as $i => $blocks) {
            $part = $ir->parts[$i];
            /** @var list<array{string,int,list<int>}> $shape */
            $shape = $part['word_rows_v2'] ?? $part['word_rows'] ?? [];
            if ($shape === []) {
                continue;
            }
            $line = [];
            foreach ($blocks as $j => $block) {
                $count = preg_match_all('/\S+/u', $block['text']);
                if ($count === false || count($line) + $count > 32768) {
                    continue 2;
                }
                for ($k = 0; $k < $count; $k++) {
                    $line[] = $j;
                }
            }
            /** @var list<list<int>> $map */
            $map = $part['word_map'] ?? [];
            $word = 0;
            $header = null;
            $table = null;
            foreach (DocxStructure::rows($part) as $row => $values) {
                [$type, $id, $widths] = $shape[$row - 1];
                $first = $word;
                $word += array_sum($widths);
                if ($type !== 'row' || $table !== $id) {
                    $header = null;
                    $table = $id;
                }
                if ($type !== 'row') {
                    continue;
                }
                $start = $line[$map[$first][0] ?? $first];
                $cells = array_values(array_map(static fn (string $value): array => ['raw' => $value], $values));
                $block = ['text' => $blocks[$start]['text'], 'line' => $blocks[$start]['line'], 'cells' => $cells, 'word_row' => $row - 1];
                $fields = array_map(FlowEstimateParser::field(...), $values);
                if (in_array('source_position_number', $fields, true) && in_array('name', $fields, true)) {
                    $block['role'] = 'header';
                    $header = [$i, $start];
                } elseif ($header === null) {
                    continue;
                } elseif (preg_match('/^(?:итого|всего|перенос)\b/iu', $values[1] ?? '')) {
                    $block['role'] = 'total';
                    $header = null;
                } elseif (count($cells) === count($pages[$i][$header[1]]['cells'] ?? [])) {
                    $block['header'] = $header;
                } else {
                    $header = null;

                    continue;
                }
                for ($n = $first; $n < $word; $n++) {
                    foreach ($map[$n] ?? [$n] as $token) {
                        $j = $line[$token];
                        $covered[$i][$j] = true;
                        $pages[$i][$j] = ['role' => 'word_fragment'] + $blocks[$j];
                    }
                }
                $pages[$i][$start] = $block;
            }
        }

        return $covered;
    }
}
