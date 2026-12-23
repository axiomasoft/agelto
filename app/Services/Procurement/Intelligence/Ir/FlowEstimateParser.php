<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;

/**
 * Предварительные позиции для ручной проверки. Табличный адрес указывает на
 * [часть, блок, графа], текстовый на [часть, блок, смещение в байтах, длина].
 *
 * @phpstan-import-type Row from FlowTableGeometry
 *
 * @phpstan-type Address array{int,int}
 * @phpstan-type Block array{text:string,line:int,role?:string,cells?:list<array{raw:string}>,header?:Address,continuation_of?:Address,continues_at?:Address}
 * @phpstan-type Item array<string,mixed>
 */
final class FlowEstimateParser
{
    private const string UNIT = '(?:1000?\h*)?(?:[мm][23²³]?|шт|ед|кг|т|км|л|компл(?:ект)?|чел[-.]ч|маш[-.]ч)\.?';

    /** @return array{items:list<Item>,issues:int} */
    public function parse(DocumentIrEnvelope $ir): array
    {
        if ($ir->piiState !== PiiState::Clean || $ir->ocrQuality === DocumentIrEnvelope::OCR_LOW
            || ! in_array($ir->builderVersion, [DocumentIrEnvelope::BUILDER_VERSION, 'ir-builder/1.3', 'ir-builder/1.2'], true)) {
            return ['items' => [], 'issues' => 1];
        }
        $items = [];
        $issues = 0;
        $last = null;
        /** @var array<int,list<Block>> $pages */
        $pages = [];
        foreach ($ir->parts as $i => $part) {
            if ($part['kind'] === 'flow') {
                /** @var list<Block> $blocks */
                $blocks = $part['blocks'];
                $pages[$i] = $blocks;
            }
        }
        $flow = $ir->meta['flow'] ?? null;
        $order = is_array($flow) ? ($flow['order'] ?? null) : null;
        if (! is_array($order) || count($order) !== count($pages)) {
            return ['items' => [], 'issues' => 1];
        }
        $seen = [];
        foreach ($order as $i) {
            if (! is_int($i) || ! isset($pages[$i]) || isset($seen[$i])) {
                return ['items' => [], 'issues' => 1];
            }
            $seen[$i] = true;
        }
        $tables = (new FlowTableGeometry)->rows($ir, array_keys($seen), $issues);
        foreach (array_keys($seen) as $i) {
            foreach ($pages[$i] as $j => $block) {
                if (isset($block['continuation_of'])) {
                    continue;
                }
                if (isset($block['role'])) {
                    if ($block['role'] === 'total') {
                        $last = null;
                    }

                    continue;
                }
                if (count($items) >= 10000) {
                    return ['items' => $items, 'issues' => $issues + 1];
                }
                if (isset($tables[$i][$j])) {
                    $item = $this->geometric($tables[$i][$j], $issues);
                    if ($item === null) {
                        $issues++;

                        continue;
                    }
                } elseif (isset($block['header'])) {
                    $item = $this->linked($pages, $i, $j, $block['header'], $issues);
                    if ($item === null) {
                        $issues++;

                        continue;
                    }
                } else {
                    $item = $this->unlinked($block, $i, $j);
                    if ($item === null) {
                        continue;
                    }
                    $issues++;
                }
                if (! is_string($item['name']) || ! is_string($item['source_position_number'])
                    || ! preg_match('/\pL{2}/u', $item['name'])
                    || preg_match('/^(?:итого|всего|раздел|глава|ндс|нр|сп)\b/iu', $item['name'])
                    || ! preg_match('/^[1-9]\d{0,6}$/D', $item['source_position_number'])) {
                    $issues++;

                    continue;
                }
                $number = (int) $item['source_position_number'];
                if ($last !== null && $number !== $last + 1) {
                    $issues++;
                }
                $last = $number;
                $items[] = $item + ['source_location' => 'page:'.($i + 1).':line:'.$block['line'], 'resources' => []];
            }
        }

        return compact('items', 'issues');
    }

    /**
     * @param  array<int,list<Block>>  $pages
     * @param  Address  $header
     * @return Item|null
     */
    private function linked(array $pages, int $i, int $j, array $header, int &$issues): ?array
    {
        $block = $pages[$i][$j];
        $fields = [];
        $sources = [];
        $raw = [];
        $next = $block['continues_at'] ?? null;
        if ($next !== null) {
            $tail = $pages[$next[0]][$next[1]] ?? [];
            if (($tail['continuation_of'] ?? null) !== [$i, $j] || ($tail['header'] ?? null) !== $header) {
                return null;
            }
        }
        foreach ($pages[$header[0]][$header[1]]['cells'] ?? [] as $k => $cell) {
            $field = self::field($cell['raw']);
            if ($field === null) {
                continue;
            }
            if (array_key_exists($field, $fields)) {
                return null;
            }
            $value = $block['cells'][$k]['raw'] ?? '';
            if ($value !== '') {
                $sources[$field][] = [$i, $j, $k];
            }
            $extra = $tail['cells'][$k]['raw'] ?? '';
            if ($next !== null && $extra !== '') {
                if ($value !== '' && $field !== 'name') {
                    return null;
                }
                $value = trim($value.' '.$extra);
                $sources[$field][] = [...$next, $k];
            }
            $raw[$field] = $value;
            if (in_array($field, ['source_position_number', 'name', 'unit', 'code'], true)) {
                $fields[$field] = $field === 'source_position_number' ? rtrim($value, '.)') : $value;
            } else {
                $fields[$field] = FlowStructure::decimal($value);
                if ($value !== '' && $fields[$field] === null) {
                    $issues++;
                }
            }
        }
        if (! isset($fields['source_position_number'], $fields['name'])
            || ! isset($fields['quantity']) && ! isset($fields['total_price_curr']) && ! isset($fields['total_price_base'])) {
            return null;
        }

        return $fields + ['header' => $header, 'raw' => $raw, 'cells' => $sources];
    }

    /**
     * @param  Row  $row
     * @return Item|null
     */
    private function geometric(array $row, int &$issues): ?array
    {
        $item = $row;
        foreach ($row['raw'] as $key => $value) {
            if (in_array($key, ['source_position_number', 'name', 'unit', 'code'], true)) {
                $item[$key] = $key === 'source_position_number' ? rtrim($value, '.)') : $value;
            } else {
                $item[$key] = FlowStructure::decimal($value);
                if ($item[$key] === null) {
                    $issues++;
                }
            }
        }

        return isset($item['name'], $item['source_position_number'])
            && (isset($item['quantity']) || isset($item['total_price_curr']) || isset($item['total_price_base'])) ? $item : null;
    }

    public static function field(string $label): ?string
    {
        $label = preg_replace('/[.\s]+/u', ' ', mb_strtolower($label)) ?? '';

        $label = preg_replace('/ *, */', ', ', $label) ?? '';

        return match (trim($label)) {
            '№', 'номер', '№ п п', '№п п', '№ п/п', '№п/п', '№ п / п', 'п/п' => 'source_position_number',
            'обоснование', 'шифр', 'код' => 'code',
            'наименование', 'наименование товара', 'наименование работ (услуг)', 'вид работ', 'наименование работ', 'работа', 'наименование работ и затрат', 'наименование работ и ресурсов', 'наименование затрат', 'наименование глав, объектов, работ и затрат' => 'name',
            'ед изм', 'единица', 'единица измерения', 'ед' => 'unit',
            'кол-во', 'кол во', 'объем работ', 'объём работ', 'количество', 'объем', 'объём' => 'quantity',
            'цена', 'цена за ед', 'цена за ед, руб', 'цена за ед изм, руб', 'цена за единицу', 'текущая цена', 'цена, руб', 'цена за единицу, руб' => 'unit_price_curr',
            'сумма', 'стоимость', 'стоимость, руб', 'итого, руб', 'текущая стоимость', 'сумма, руб', 'общая стоимость', 'общая стоимость, руб', 'всего', 'всего, руб' => 'total_price_curr',
            'базисная цена' => 'unit_price_base',
            'базисная стоимость' => 'total_price_base',
            default => null,
        };
    }

    /**
     * Без шапки не определяем назначение следующих за объёмом чисел.
     *
     * @param  Block  $block
     * @return Item|null
     */
    private function unlinked(array $block, int $i, int $j): ?array
    {
        if (isset($block['cells'])) {
            $cells = array_column($block['cells'], 'raw');
            if (count($cells) < 4 || ! preg_match('/^'.self::UNIT.'$/iuD', $cells[2])) {
                return null;
            }
            $item = [];
            foreach (['source_position_number', 'name', 'unit', 'quantity'] as $k => $field) {
                $item[$field] = $cells[$k];
                $item['cells'][$field][] = [$i, $j, $k];
                $item['raw'][$field] = $cells[$k];
            }
        } else {
            $pattern = '/^([1-9]\d{0,6})[.)]?\h+(.{2,500}?)\h+('.self::UNIT.')\h+([+−-]?\d+(?:[.,]\d+)?)(?:\h{2,}[+−\d.,\h-]+)?$/iuD';
            if (! preg_match($pattern, $block['text'], $matches, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $item = [];
            foreach (['source_position_number', 'name', 'unit', 'quantity'] as $k => $field) {
                [$value, $offset] = $matches[$k + 1];
                $item[$field] = trim($value);
                $item['spans'][$field] = [$i, $j, $offset, strlen($value)];
                $item['raw'][$field] = $value;
            }
        }
        $item['quantity'] = FlowStructure::decimal($item['quantity']);

        return $item['quantity'] === null ? null : $item;
    }
}
