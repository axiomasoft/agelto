<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use UnexpectedValueException;

/**
 * LibreOffice wraps individual cells. Recover reading order only when the
 * entire document matches Word's token digest, including all digits.
 *
 * @phpstan-import-type Block from DocxStructure
 *
 * @phpstan-type Token array{line:int,x:int,group:bool,text:string}
 */
final class DocxWordMap
{
    /**
     * @param  list<array<string,mixed>>  $parts
     * @param  array<mixed>  $shape
     */
    public static function bind(array &$parts, array $shape): bool
    {
        $sizes = $shape['sizes'] ?? null;
        $blocks = $shape['blocks'] ?? null;
        if (! is_array($sizes) || ! array_is_list($sizes) || count($sizes) > 32768
            || ! array_all($sizes, static fn (mixed $size): bool => is_int($size) && $size > 0 && $size <= 1048576)
            || ! is_array($blocks) || ! array_is_list($blocks) || count($blocks) > 8192) {
            return false;
        }
        $pages = $words = [];
        $row = $word = $total = 0;
        foreach ($parts as $page => $part) {
            if (($part['kind'] ?? null) !== 'flow') {
                continue;
            }
            $tokens = self::tokens($part);
            if ($tokens === null || ($total += count($tokens)) > 32768) {
                return false;
            }
            $cursor = 0;
            while ($cursor < count($tokens)) {
                $block = $blocks[$row++] ?? null;
                if (! is_array($block) || ! array_is_list($block) || count($block) !== 3
                    || ! in_array($block[0], ['row', 'paragraph', 'heading'], true) || ! is_int($block[1])
                    || ! is_array($block[2]) || ! array_is_list($block[2]) || count($block[2]) > 256
                    || ! array_all($block[2], static fn (mixed $n): bool => is_int($n) && $n >= 0 && $n <= 32768)) {
                    return false;
                }
                $count = (int) array_sum($block[2]);
                if ($count < 1 || $word + $count > count($sizes)) {
                    return false;
                }
                $lengths = array_slice($sizes, $word, $count);
                $word += $count;
                $bytes = array_sum($lengths);
                $start = $cursor;
                while ($bytes > 0 && isset($tokens[$cursor])) {
                    $bytes -= strlen($tokens[$cursor]['text']);
                    $cursor++;
                }
                if ($bytes !== 0) {
                    return false;
                }
                $order = self::order($tokens, $start, $cursor, count(array_filter($block[2])));
                $n = 0;
                foreach ($lengths as $length) {
                    $indices = [];
                    $lastLine = null;
                    $value = '';
                    while (strlen($value) < $length && isset($order[$n])) {
                        $idx = $order[$n];
                        $n++;
                        if (! isset($tokens[$idx]) || ($lastLine !== null && $tokens[$idx]['line'] !== $lastLine + 1)) {
                            return false;
                        }
                        $lastLine = $tokens[$idx]['line'];
                        $indices[] = $idx;
                        $value .= $tokens[$idx]['text'];
                    }
                    if (strlen($value) !== $length) {
                        return false;
                    }
                    $words[] = $value;
                    $pages[$page]['word_map'][] = $indices;
                }
                $pages[$page]['word_rows_v2'][] = $block;
            }
        }
        if ($row === 0 || $row !== count($blocks) || $word !== count($sizes)
            || hash('sha256', implode(' ', $words)) !== ($shape['digest'] ?? null)) {
            return false;
        }
        foreach ($pages as $i => $page) {
            if (! isset($parts[$i])) {
                return false;
            }
            $parts[$i] = $page + $parts[$i];
        }

        return true;
    }

    /**
     * @param  list<Token>  $tokens
     * @return list<int>
     */
    private static function order(array $tokens, int $start, int $end, int $columns): array
    {
        if ($end <= $start || ! isset($tokens[$start],$tokens[$end - 1])) {
            return [];
        }
        if ($columns <= 1 || $tokens[$start]['line'] === $tokens[$end - 1]['line']) {
            return range($start, $end - 1);
        }
        $left = $groups = [];
        $column = -1;
        for ($k = $start; $k < $end; $k++) {
            if (! isset($tokens[$k])) {
                return [];
            }
            $token = $tokens[$k];
            if ($token['line'] === $tokens[$start]['line']) {
                if ($k === $start || $token['group']) {
                    $left[++$column] = $token['x'];
                }
            } else {
                if (count($left) !== $columns) {
                    return [];
                }
                $column = $columns - 1;
                while ($column > 0) {
                    if (! isset($left[$column])) {
                        return [];
                    }
                    if ($token['x'] >= $left[$column]) {
                        break;
                    }
                    $column--;
                }
            }
            $groups[$column][] = $k;
        }

        return array_merge(...array_values($groups));
    }

    /**
     * @param  array<string,mixed>  $part
     * @return list<Token>|null
     */
    private static function tokens(array $part): ?array
    {
        $page = $part['geometry'] ?? null;
        if (! is_array($page) || ($page['source'] ?? null) !== 'native' || ($page['unmapped'] ?? null) !== 0 || ! is_array($page['words'] ?? null)) {
            return null;
        }
        $tokens = [];
        $blocks = $part['blocks'] ?? null;
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return null;
        }
        foreach ($blocks as $i => $block) {
            $end = 0;
            if (! is_array($block) || ! is_string($block['text'] ?? null)) {
                return null;
            }
            $text = $block['text'];
            if (strlen($text) > 65536) {
                return null;
            }
            preg_match_all('/\S+/u', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$value, $start]) {
                $box = $page['words'][count($tokens)] ?? null;
                if (! is_array($box) || ($box[0] ?? null) !== $i || ($box[1] ?? null) !== $start
                    || ($box[2] ?? null) !== strlen($value) || ! is_int($box[3] ?? null) || count($tokens) >= 32768) {
                    return null;
                }
                $tokens[] = ['line' => $i, 'x' => $box[3], 'group' => $start - $end >= 2, 'text' => $value];
                $end = $start + strlen($value);
            }
        }

        return count($tokens) === count($page['words']) ? $tokens : null;
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    public static function restore(array $tokens, mixed $map): array
    {
        if (! is_array($map) || ! array_is_list($map) || count($tokens) > 32768) {
            throw new UnexpectedValueException('Invalid DOCX token map.');
        }
        $words = [];
        foreach ($map as $indices) {
            if (! is_array($indices) || ! array_is_list($indices) || $indices === []) {
                throw new UnexpectedValueException('Invalid DOCX token group.');
            }
            $word = '';
            foreach ($indices as $index) {
                if (! is_int($index) || ! isset($tokens[$index])) {
                    throw new UnexpectedValueException('Missing or repeated DOCX token.');
                }
                $word .= $tokens[$index];
                unset($tokens[$index]);
            }
            $words[] = $word;
        }
        if ($tokens !== []) {
            throw new UnexpectedValueException('Unmapped DOCX token.');
        }

        return $words;
    }
}
