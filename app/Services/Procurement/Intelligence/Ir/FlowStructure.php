<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use UnexpectedValueException;

/**
 * Addresses are zero-based [part, block]. Printed folios never move physical parts.
 * Only explicit delimiters produce cells. A continuation is a hypothesis, not coverage.
 *
 * @phpstan-type Address array{int,int}
 */
final class FlowStructure
{
    /** @var list<string> */
    private array $gaps = [];

    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  list<array<string,mixed>>  $original
     * @return array{order:list<int>,gaps:list<string>}
     */
    public function annotate(array &$parts, mixed $geometry, array $original, ?string $delimiter = null): array
    {
        $physical = $printed = [];
        $pages = [];
        if ($geometry !== null) {
            if (! is_array($geometry) || ! array_is_list($geometry)) {
                throw new UnexpectedValueException('Invalid page geometry.');
            }
            foreach ($geometry as $page) {
                if (! is_array($page) || ! is_int($page['page'] ?? null) || isset($pages[$page['page']])) {
                    throw new UnexpectedValueException('Invalid geometry address.');
                }
                $pages[$page['page']] = $page;
            }
        }
        $total = null;
        foreach ($parts as $i => &$part) {
            if ($part['kind'] !== 'flow') {
                continue;
            }
            $physical[] = $i;
            /** @var list<array{text:string,offset:int,line:int}> $blocks */
            $blocks = $part['blocks'];
            foreach ($blocks as $j => $block) {
                $text = $block['text'];
                if (preg_match('/^(?:лист|страница|стр\.?)\h*(\d{1,5})\h*(?:из|\/)\h*(\d{1,5})$/iuD', $text, $match)) {
                    $n = (int) $match[1];
                    $total ??= (int) $match[2];
                    if (isset($printed[$n]) || isset($part['folio']) || $n < 1 || $n > $total || $total !== (int) $match[2]) {
                        $this->gaps[] = "folio_conflict:$i";
                    }
                    $part['folio'] = ['number' => $n, 'total' => (int) $match[2], 'block' => $j];
                    $printed[$n] = $i;

                    continue;
                }
                $cells = self::cells($text, $delimiter);
                if ($delimiter !== null && $cells === []) {
                    $this->gaps[] = "unparsed_record:$i:$j";
                }
                if ($cells !== []) {
                    $blocks[$j]['cells'] = $cells;
                    $blocks[$j]['type'] = 'table_row';
                }
            }
            if ($geometry !== null && ! isset($pages[$i + 1])) {
                $this->gaps[] = "missing_geometry:$i";
            } elseif (isset($pages[$i + 1])) {
                $mapped = $this->geometry($pages[$i + 1], $i, $blocks, $original[$i]);
                unset($pages[$i + 1]);
                $part['geometry'] = $mapped;
                if ($mapped['unmapped'] > 0) {
                    $this->gaps[] = "unmapped:$i";
                }
            }
            $part['blocks'] = $blocks;
        }
        unset($part);
        if ($pages !== []) {
            throw new UnexpectedValueException('Page geometry count mismatch.');
        }
        if ($total !== null && (count($printed) !== $total || count($physical) !== $total)) {
            $this->gaps[] = 'incomplete_folios';
        }
        ksort($printed, SORT_NUMERIC);
        $ordered = $total !== null && $this->gaps === [];
        $order = $ordered ? array_values($printed) : $physical;
        $this->link($parts, $order, $ordered);

        return ['order' => $order, 'gaps' => array_values(array_unique($this->gaps))];
    }

    public static function decimal(string $raw): ?string
    {
        if (preg_match('/^[+−-]?(?:[0-9]+|[0-9]{1,3}(?:[ \x{00a0}\x{202f}][0-9]{3})+)(?:[,.][0-9]+)?$/uD', $raw)) {
            return str_replace([' ', "\u{a0}", "\u{202f}", ',', '−'], ['', '', '', '.', '-'], $raw);
        }

        return null;
    }

    /** @return list<array{raw:string,decimal?:string}> */
    private static function cells(string $text, ?string $delimiter): array
    {
        $separator = $delimiter !== null && $delimiter !== '' ? $delimiter : (str_contains($text, "\t") ? "\t" : '|');
        $count = substr_count($text, $separator);
        if ($count < ($delimiter === null ? 2 : 1) || $count > 255) {
            return [];
        }
        $cells = [];
        if ($delimiter !== null && substr_count($text, '"') % 2 !== 0) {
            return [];
        }
        $values = $delimiter === null ? explode($separator, $text) : str_getcsv($text, $separator, '"', '');
        if (count($values) < 2) {
            return [];
        }
        foreach ($values as $value) {
            $raw = trim($value ?? '');
            $cell = ['raw' => $raw];
            $decimal = self::decimal($raw);
            if ($decimal !== null) {
                $cell['decimal'] = $decimal;
            }
            $cells[] = $cell;
        }

        return $cells;
    }

    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  list<int>  $order
     */
    private function link(array &$parts, array $order, bool $ordered): void
    {
        $header = $previous = null;
        $width = 0;
        foreach ($order as $i) {
            if (! $ordered) {
                $header = $previous = null;
            }
            /** @var list<array{text:string,cells?:list<array{raw:string,decimal?:string}>}> $blocks */
            $blocks = $parts[$i]['blocks'];
            foreach ($blocks as $j => $block) {
                $cells = $block['cells'] ?? [];
                if ($cells === []) {
                    if (! is_array($parts[$i]['folio'] ?? null) || ($parts[$i]['folio']['block'] ?? null) !== $j) {
                        $header = $previous = null;
                    }

                    continue;
                }
                $address = [$i, $j];
                $isHeading = count(array_filter($cells, static fn (array $c): bool => preg_match('/\p{L}/u', $c['raw']) === 1)) >= 2
                    && array_column($cells, 'decimal') === [] && $cells[0]['raw'] !== '';
                if ($isHeading) {
                    if ($header !== null && $header[0] !== $i) {
                        $this->gaps[] = "new_header:$i:$j";
                    }
                    $header = $address;
                    $width = count($cells);
                    $previous = null;
                    $blocks[$j]['role'] = 'header';

                    continue;
                }
                if ($header === null || $width !== count($cells)) {
                    $this->gaps[] = "unlinked_row:$i:$j";
                    $header = $previous = null;

                    continue;
                }
                $blocks[$j]['header'] = $header;
                if (preg_match('/^(?:итого|всего)\b/iu', $cells[0]['raw'])) {
                    $blocks[$j]['role'] = 'total';
                    $header = $previous = null;

                    continue;
                }
                if ($cells[0]['raw'] === '' && $previous !== null && $previous[0] !== $i) {
                    /** @var list<array{cells:list<array{raw:string}>}> $prior */
                    $prior = $parts[$previous[0]]['blocks'];
                    $last = $width - 1;
                    $old = $prior[$previous[1]]['cells'];
                    $compatible = $old[$last]['raw'] === '' && isset($cells[$last]['decimal']);
                    for ($k = 1; $k < $width; $k++) {
                        if ($cells[$k]['raw'] !== '' && $old[$k]['raw'] !== '' && ($k !== 1 || isset($cells[$k]['decimal']))) {
                            $compatible = false;
                        }
                    }
                    if ($compatible) {
                        $blocks[$j]['continuation_of'] = $previous;
                        $prior[$previous[1]]['continues_at'] = $address;
                        $parts[$previous[0]]['blocks'] = $prior;
                    } else {
                        $this->gaps[] = "uncertain_split:$i:$j";
                    }
                }
                $previous = $address;
            }
            $parts[$i]['blocks'] = $blocks;
        }
    }

    /**
     * Rebase byte offsets onto redacted blocks. Never bind a changed line by the old offset.
     *
     * @param  list<array{text:string,offset:int,line:int}>  $blocks
     * @param  array<string,mixed>  $original
     * @return array{width:int,height:int,rotation:int,source:string,unmapped:int,words:list<list<int>>}
     */
    private function geometry(mixed $input, int $index, array $blocks, array $original, ?string $delimiter = null): array
    {
        if (! is_array($input) || ($input['page'] ?? null) !== $index + 1
            || ! is_int($input['width'] ?? null) || $input['width'] < 1
            || ! is_int($input['height'] ?? null) || $input['height'] < 1
            || ! in_array($input['rotation'] ?? null, [0, 90, 180, 270], true)
            || ! in_array($input['source'] ?? null, ['native', 'ocr', 'mixed', 'blank'], true)
            || ! is_int($input['unmapped'] ?? null) || $input['unmapped'] < 0
            || ! is_array($input['words'] ?? null) || ! array_is_list($input['words'])) {
            throw new UnexpectedValueException('Invalid page geometry.');
        }
        $words = [];
        $b = 0;
        $missed = $input['unmapped'];
        /** @var list<array{text:string}> $before */
        $before = $original['blocks'];
        foreach ($input['words'] as $word) {
            if (! is_array($word) || ! array_is_list($word) || count($word) !== 6
                || ! is_int($word[0]) || ! is_int($word[1]) || ! is_int($word[2])
                || ! is_int($word[3]) || ! is_int($word[4]) || ! is_int($word[5]) || min($word) < 0
                || $word[1] < 1 || $word[2] > $word[4] || $word[3] > $word[5]
                || $word[4] > $input['width'] || $word[5] > $input['height']) {
                throw new UnexpectedValueException('Invalid word geometry.');
            }
            while (isset($blocks[$b + 1]) && $blocks[$b + 1]['offset'] <= $word[0]) {
                $b++;
            }
            if (! isset($blocks[$b]) || $blocks[$b]['text'] !== $before[$b]['text']
                || $word[0] < $blocks[$b]['offset'] || $blocks[$b]['offset'] + strlen($blocks[$b]['text']) < $word[0] + $word[1]) {
                $missed++;

                continue;
            }
            $word[0] -= $blocks[$b]['offset'];
            $words[] = [$b, ...$word];
        }

        return ['width' => $input['width'], 'height' => $input['height'], 'rotation' => $input['rotation'], 'source' => $input['source'], 'unmapped' => $missed, 'words' => $words];
    }
}
