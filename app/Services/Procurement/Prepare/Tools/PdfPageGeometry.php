<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

/**
 * Poppler TSV uses displayed page coordinates in points. The page header dimensions,
 * unlike the word coordinates, are before /Rotate. Never use Poppler's constant
 * "100" in the confidence column as Tesseract evidence.
 *
 * @phpstan-type PageGeometry array{page:int,width:int,height:int,rotation:int,source:string,words:list<array{int,int,int,int,int,int}>,unmapped:int}
 */
final class PdfPageGeometry
{
    // Bound decoded PHP arrays separately from the tool's byte and time budgets.
    public const int MAX_WORDS = 50000;

    /**
     * @param  resource  $stream
     * @param  list<string>  $texts
     * @param  list<string>  $sources
     * @param  array<int,int>  $rotations
     * @param  \Closure():void  $tick
     * @return list<PageGeometry>
     */
    public static function decode($stream, array $texts, array $sources, array $rotations, int $start, \Closure $tick): array
    {
        $pages = [];
        $current = null;
        $boxes = [];
        $text = '';
        $left = self::MAX_WORDS;
        $n = 0;
        while (($line = fgets($stream, 65537)) !== false) {
            if (++$n % 512 === 0) {
                $tick();
            }
            if (! str_ends_with($line, "\n")) {
                return [];
            }
            $fields = explode("\t", rtrim($line, "\r\n"), 12);
            if (count($fields) !== 12 || ! in_array($fields[0], ['1', '5'], true)) {
                continue;
            }
            $page = (int) $fields[1];
            $i = $page - 1;
            if (! isset($texts[$i], $rotations[$page], $sources[$i])) {
                return [];
            }
            if ($fields[0] === '1') {
                if ($current !== null) {
                    $pages[] = self::map($current, $text, $boxes);
                }
                if ($i !== count($pages)) {
                    return [];
                }
                $text = $texts[$i];
                $boxes = [];
                $rotation = $rotations[$page];
                $width = (int) ceil((float) $fields[8]);
                $height = (int) ceil((float) $fields[9]);
                if ($rotation % 180 !== 0) {
                    [$width, $height] = [$height, $width];
                }
                if ($width < 1 || $height < 1) {
                    return [];
                }
                $current = ['page' => $start + $page, 'width' => $width, 'height' => $height, 'rotation' => $rotation,
                    'source' => $sources[$i], 'words' => [], 'unmapped' => 0];

                continue;
            }
            if ($current === null || $page !== count($pages) + 1) {
                return [];
            }
            $x1 = (int) floor((float) $fields[6]);
            $y1 = (int) floor((float) $fields[7]);
            $x2 = (int) ceil((float) $fields[6] + (float) $fields[8]);
            $y2 = (int) ceil((float) $fields[7] + (float) $fields[9]);
            if ($left > 0 && $x1 >= 0 && $y1 >= 0 && $x2 > $x1 && $y2 > $y1
                && $x2 <= $current['width'] && $y2 <= $current['height']) {
                $boxes[] = [$fields[11], $x1, $y1, $x2, $y2];
                $left--;
            } else {
                $current['unmapped']++;
            }
        }
        if ($current === null || count($pages) + 1 !== count($texts)) {
            return [];
        }
        $pages[] = self::map($current, $text, $boxes);

        return $pages;
    }

    /**
     * Poppler TSV may read column-first while -layout emits row-first text. A
     * different order allows only unambiguous matches, especially for prices.
     *
     * @param  PageGeometry  $page
     * @param  list<array{string,int,int,int,int}>  $boxes
     * @return PageGeometry
     */
    private static function map(array $page, string $text, array $boxes): array
    {
        $tokens = [];
        $offsets = [];
        $offset = 0;
        $lineStarts = [0];
        while (preg_match('/\S+/', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            if (count($tokens) >= self::MAX_WORDS) {
                $page['unmapped'] += count($boxes) + 1;

                return $page;
            }
            if ($tokens !== [] && str_contains(substr($text, $offset, $match[0][1] - $offset), "\n")) {
                $lineStarts[] = count($tokens);
            }
            [$value, $offset] = $match[0];
            $tokens[] = $value;
            $offsets[] = $offset;
            $offset += strlen($value);
        }
        $values = array_column($boxes, 0);
        $aligned = $tokens === $values;
        $index = $aligned ? [] : array_flip($tokens);
        $inputCounts = $aligned ? [] : array_count_values($tokens);
        $boxCounts = $aligned ? [] : array_count_values($values);
        $rows = $aligned || $page['unmapped'] > 0 ? [] : self::rowMatches($tokens, $lineStarts, $boxes);
        foreach ($boxes as $i => [$value,$x1,$y1,$x2,$y2]) {
            if ($aligned) {
                $n = $i;
            } elseif (isset($index[$value]) && ($inputCounts[$value] ?? 0) === 1 && ($boxCounts[$value] ?? 0) === 1) {
                $n = $index[$value];
            } elseif (isset($rows[$i], $inputCounts[$value], $boxCounts[$value]) && $inputCounts[$value] === $boxCounts[$value]) {
                $n = $rows[$i];
            } else {
                continue;
            }
            $page['words'][] = [$offsets[$n] ?? throw new \LogicException('Missing PDF token offset.'), strlen($value), $x1, $y1, $x2, $y2];
        }
        if (! $aligned) {
            usort($page['words'], static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $page['unmapped'] += max(count($tokens), count($boxes)) - count($page['words']);
        }

        return $page;
    }

    /**
     * Repeated prices can be located when an entire visually separate line
     * matches a unique layout line, in order, including all neighbouring words.
     * Duplicate rows, overlapping layers and partial matches give no new links.
     *
     * @param  list<string>  $tokens
     * @param  list<int>  $starts
     * @param  list<array{string,int,int,int,int}>  $boxes
     * @return array<int,int> TSV index to layout token index
     */
    private static function rowMatches(array $tokens, array $starts, array $boxes): array
    {
        $layout = [];
        foreach ($starts as $line => $first) {
            $length = ($starts[$line + 1] ?? count($tokens)) - $first;
            if ($length > 1) {
                $key = serialize(array_slice($tokens, $first, $length));
                $layout[$key] = isset($layout[$key]) ? -1 : $first;
            }
        }

        uasort($boxes, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
        $bottom = 0;
        $line = -1;
        $groups = [];
        $top = 0;
        foreach ($boxes as $index => $box) {
            // У округлённых рамок и плотных шрифтов могут пересекаться
            // края. Допускаем не более пятой части меньшей высоты.
            // Ниже всё равно требуется точное совпадение строки целиком.
            $overlap = $bottom - $box[2];
            if (5 * $overlap <= min($bottom - $top, $box[4] - $box[2])) {
                $line++;
                $top = $box[2];
            }
            $groups[$line][$index] = $box;
            $bottom = max($bottom, $box[4]);
        }

        $visual = [];
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            uasort($group, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $right = $top = 0;
            $bottom = PHP_INT_MAX;
            $values = [];
            foreach ($group as [$value,$x1,$y1,$x2,$y2]) {
                $top = max($top, $y1);
                $bottom = min($bottom, $y2);
                if ($right > $x1 || $top >= $bottom) {
                    continue 2;
                }
                $right = $x2;
                $values[] = $value;
            }
            $key = serialize($values);
            if (($layout[$key] ?? -1) >= 0) {
                $visual[$key] = isset($visual[$key]) ? [] : array_keys($group);
            }
        }
        $matches = [];
        foreach ($visual as $key => $indices) {
            foreach ($indices as $n => $index) {
                $matches[$index] = ($layout[$key] ?? throw new \LogicException('Missing PDF row offset.')) + $n;
            }
        }

        return $matches;
    }
}
