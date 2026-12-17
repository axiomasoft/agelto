<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifestEntry;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;

final class PositionManifestBuilder
{
    /**
     * Оконный контракт v1 нумерует страницы и строки с нуля, а TextGrid хранит
     * физические координаты Excel с единицы. Фиксируем соответствие до публикации,
     * чтобы позднее не читать файл из объектного хранилища под блокировкой.
     *
     * @return array<string,mixed>
     */
    public static function preparedGrid(string $text, ?PositionManifest $manifest = null): array
    {
        $manifest ??= self::grid($text);
        $fields = $manifest->fields();
        if ($manifest->confidence === 'unknown') {
            return $fields;
        }
        $lines = [];
        foreach (explode("\n", $text) as $line => $value) {
            if (preg_match('/^\[(sheet:\d+:row:\d+)\]$/D', $value, $anchor)) {
                $lines[$anchor[1]] = $line;
            }
        }
        $size = PageSourceManifest::LOGICAL_PAGE_LINES;
        $coordinate = static fn (int $line): int => intdiv($line, $size) * 100000 + $line % $size;
        $bounds = [];
        foreach ($manifest->entries as $entry) {
            $first = $lines[$entry->prefix().$entry->start] ?? null;
            $last = $lines[$entry->prefix().$entry->end] ?? null;
            if ($first === null || $last === null) {
                return $fields;
            }
            $bounds[] = [$coordinate($first), $coordinate($last + 1)];
        }
        $fields['window_spans'] = $bounds;

        return $fields;
    }

    /** Резервный путь PhpSpreadsheet и старых версий toolkit. Правила совпадают с position_manifest.rs. */
    public static function grid(string $text): PositionManifest
    {
        $entries = [];
        $uncertain = false;
        foreach (DeterministicSpreadsheetEstimateParser::decodeTextGridSheets($text) as $sheet) {
            $header = false;
            $sequential = true;
            $starts = $closed = $ordinalColumn = 0;
            $open = $section = null;
            foreach ($sheet['rows'] as $row) {
                $cells = array_map(trim(...), $row['cells']);
                $r = $row['excel_row'];
                $label = mb_strtolower(trim(preg_replace('/\s+/u', ' ', implode(' ', $cells)) ?? ''));
                // Объединённые графы размножены excel_prepare («1 2 3 3 3 4»): схлопываем
                // подряд идущие дубли, чтобы строка нумерации оставалась шапкой.
                $graphs = [];
                foreach ($cells as $cell) {
                    if ($cell !== '' && end($graphs) !== $cell) {
                        $graphs[] = $cell;
                        if (count($graphs) === 4) {
                            break;
                        }
                    }
                }
                $numbering = $graphs === ['1', '2', '3', '4'];
                if ($numbering || (str_contains($label, 'наименование') && (str_contains($label, '№') || str_contains($label, 'обоснование')))) {
                    $header = true;
                    // Только новая нумерация граф может сдвинуть колонку позиции.
                    if ($numbering) {
                        $ordinalColumn = array_search('1', $cells, true) ?: 0;
                    }

                    continue;
                }
                $total = preg_match('/^(итого|всего) по позици[иею]\b/u', $label) === 1;
                $boundary = preg_match('/^((под)?раздел|глава)\b/u', $label) === 1;
                $stop = $boundary || (preg_match('/^(итого|всего)/u', $label) && ! str_contains($label, 'прямые затрат'));
                $first = $cells[$ordinalColumn] ?? '';
                $other = implode(' ', array_slice($cells, $ordinalColumn + 1));
                $start = preg_match('~^[0-9]{1,8}(?:[./-][0-9]{1,6})?[а-яa-z]?$~iuD', $first)
                    && preg_match('/\pL/u', $other) && preg_match('/[0-9]/', $other);
                if ($total && $open === null) {
                    $uncertain = true;
                }
                if (($stop || $start) && $open !== null) {
                    $entries[] = new PositionManifestEntry(count($entries), 'sheet:'.$sheet['name'], $sheet['sheet_number'],
                        $open['start'], $total ? $r : $open['end'], $open['number'], $section, $open['resources'], $total);
                    $closed += (int) $total;
                    $open = null;
                }
                if ($boundary) {
                    $section = $r;
                }
                if ($start) {
                    $starts++;
                    $sequential = $sequential && ctype_digit($first) && (int) $first === $starts;
                    $open = ['start' => $r, 'end' => $r, 'number' => $first, 'resources' => false];
                } elseif ($open !== null) {
                    $open['end'] = $r;
                    $open['resources'] = $open['resources'] || (! str_starts_with($label, 'итого') && count(array_filter($cells, static fn (string $v): bool => $v !== '')) >= 3);
                }
            }
            if ($open !== null) {
                $entries[] = new PositionManifestEntry(count($entries), 'sheet:'.$sheet['name'], $sheet['sheet_number'],
                    $open['start'], $open['end'], $open['number'], $section, $open['resources'], false);
            }
            $uncertain = $uncertain || $sheet['row_limit_exceeded'] || ($header && $starts === 0) ||
                ($closed !== $starts && ! ($closed === 0 && $header && $sequential));
        }

        return new PositionManifest(hash('sha256', $text), $entries === [] ? 'unknown' : ($uncertain ? 'estimated' : 'exact'), $entries);
    }

    /**
     * Читаем именно подготовленное представление, чтобы не запускать повторный pdftotext
     * и сохранить нумерацию непустых строк внутри страницы, как в pdf-manifest.
     *
     * @param  resource  $stream
     */
    public static function pdf(mixed $stream, bool $degraded): PositionManifest
    {
        if (! rewind($stream)) {
            throw new \RuntimeException('Не удалось перечитать PDF для проверки покрытия.');
        }
        $hash = hash_init('sha256');
        $entries = [];
        $page = $line = $physical = 0;
        $bounds = [];
        $sequential = true;
        while (($raw = fgets($stream)) !== false) {
            hash_update($hash, $raw);
            $text = trim($raw);
            if ($degraded) {
                continue;
            }
            if (preg_match('/^\[page:([1-9]\d*)\]$/D', $text, $marker)) {
                $page = (int) $marker[1];
                $line = $physical = 0;

                continue;
            }
            if ($physical === 0 && rtrim($raw, "\r\n") === '') {
                continue;
            }
            $coordinate = ($page - 1) * 100000 + $physical++;
            if ($text === '') {
                continue;
            }
            $line++;
            if ($page === 0 || ! preg_match('/^([0-9]{1,7})[.)]?\s+(.+)$/u', $text, $m)
                || ! preg_match('/\pL/u', $m[2]) || ! preg_match('/[0-9]/', $m[2])) {
                continue;
            }
            $sequential = $sequential && (int) $m[1] === count($entries) + 1;
            $bounds[] = [$coordinate, $coordinate];
            $entries[] = new PositionManifestEntry(count($entries), "page:{$page}", $page, $line, $line, $m[1], null, false, false);
        }

        if (! feof($stream)) {
            throw new \RuntimeException('Неполное чтение представления PDF.');
        }

        return new PositionManifest(hash_final($hash), $entries === [] ? 'unknown' : ($sequential && count($entries) > 1 ? 'exact' : 'estimated'), $entries, $bounds);
    }
}
