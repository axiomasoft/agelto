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
        while (preg_match('/\S+/', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            if (count($tokens) >= self::MAX_WORDS) {
                $page['unmapped'] += count($boxes) + 1;

                return $page;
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
        foreach ($boxes as $i => [$value,$x1,$y1,$x2,$y2]) {
            if (! $aligned && (($inputCounts[$value] ?? 0) !== 1 || $boxCounts[$value] !== 1)) {
                continue;
            }
            $n = $aligned ? $i : $index[$value];
            $page['words'][] = [$offsets[$n], strlen($value), $x1, $y1, $x2, $y2];
        }
        if (! $aligned) {
            usort($page['words'], static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $page['unmapped'] += max(count($tokens), count($boxes)) - count($page['words']);
        }

        return $page;
    }
}
