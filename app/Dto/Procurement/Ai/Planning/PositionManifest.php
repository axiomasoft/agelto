<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Planning;

final readonly class PositionManifest
{
    public const string ALGORITHM = 'positions-v1';

    /** @param list<PositionManifestEntry> $entries
     * @param  list<array{int,int}>  $windowSpans
     */
    public function __construct(public string $representationHash, public string $confidence, public array $entries, public array $windowSpans = []) {}

    /** @param array<array-key,mixed> $meta */
    public static function fromMeta(array $meta, ?string $hash = null): ?self
    {
        $raw = $meta['position_manifest'] ?? null;
        if (! is_array($raw) || ($raw['schema_version'] ?? null) !== 1 || ($raw['algorithm_version'] ?? null) !== self::ALGORITHM) {
            return null;
        }
        $confidence = $raw['confidence'] ?? null;
        $digest = $raw['representation_hash'] ?? null;
        $rows = $raw['entries'] ?? null;
        if (! is_string($digest) || ! preg_match('/^[0-9a-f]{64}$/D', $digest) || ($hash !== null && $digest !== $hash)
            || ! in_array($confidence, ['exact', 'estimated', 'unknown'], true) || ! is_array($rows) || ! array_is_list($rows)
            || count($rows) !== ($raw['total_positions'] ?? null) || ($confidence === 'exact' && $rows === [])) {
            return null;
        }
        $entries = [];
        $ends = [];
        foreach ($rows as $id => $row) {
            $entry = PositionManifestEntry::decode($id, $row, ($raw['encoding'] ?? null) === 'compact-v1');
            if ($entry === null || $entry->start <= ($ends[$entry->prefix()] ?? 0)) {
                return null;
            }
            $entries[] = $entry;
            $ends[$entry->prefix()] = $entry->end;
        }

        $spans = $raw['window_spans'] ?? [];
        if (! is_array($spans) || ! array_is_list($spans) || ($spans !== [] && count($spans) !== count($entries))) {
            return null;
        }
        $bounds = [];
        foreach ($spans as $span) {
            if (! is_array($span) || ! is_int($span[0] ?? null) || ! is_int($span[1] ?? null) || $span[0] < 0 || $span[1] < $span[0]) {
                return null;
            }
            $bounds[] = [$span[0], $span[1]];
        }

        return new self($digest, $confidence, $entries, $bounds);
    }

    /** @return array<string,mixed> */
    public function fields(): array
    {
        // В больших книгах повторение ключей JSON и трёх строковых якорей на позицию дороже самих координат.
        $compact = count($this->entries) > 2000;

        return ['schema_version' => 1, 'algorithm_version' => self::ALGORITHM, 'representation_hash' => $this->representationHash,
            'confidence' => $this->confidence, 'total_positions' => count($this->entries),
            ...($this->windowSpans === [] ? [] : ['window_spans' => $this->windowSpans]),
            ...($compact ? ['encoding' => 'compact-v1'] : []),
            'entries' => array_map(static fn (PositionManifestEntry $entry): array => $compact ? $entry->compact() : $entry->fields(), $this->entries)];
    }

    public function entry(int $id): PositionManifestEntry
    {
        return $this->entries[$id] ?? throw new \InvalidArgumentException('Position outside manifest.');
    }

    /** @return array{int,int} Координаты контракта rows, включительно. */
    public function span(int $id): array
    {
        $entry = $this->entry($id);
        if (isset($this->windowSpans[$id])) {
            return $this->windowSpans[$id];
        }
        if (! str_starts_with($entry->containerKey, 'page:')) {
            throw new \InvalidArgumentException('Missing TextGrid coordinates.');
        }
        $offset = ($entry->containerIndex - 1) * 100000 - 1;

        return [$offset + $entry->start, $offset + $entry->end];
    }

    public static function anchor(int $coordinate): string
    {
        return 'page:'.intdiv($coordinate, 100000).':line:'.($coordinate % 100000);
    }

    /** Номер в печатной форме может повторяться, поэтому ищем только по координате. */
    public function locate(int $coordinate): ?int
    {
        $left = 0;
        $right = count($this->entries);
        while ($left < $right) {
            $id = intdiv($left + $right, 2);
            [$first, $last] = $this->span($id);
            if ($coordinate < $first) {
                $right = $id;
            } elseif ($coordinate > $last) {
                $left = $id + 1;
            } else {
                return $id;
            }
        }

        return null;
    }

    public function countForSheet(string $name, bool $shared, int|float|null $start, int|float|null $end): int
    {
        return count(array_filter($this->entries, static fn (PositionManifestEntry $e): bool => $e->containerKey === 'sheet:'.$name
            && (! $shared || (is_int($start) && is_int($end) && $e->start >= $start && $e->start <= $end))));
    }

    /** @param list<string> $anchors
     * @return list<int>
     */
    public function missing(array $anchors, bool $windowed = false): array
    {
        // Якорь модели может указывать на шифр или наименование многострочной позиции.
        // Сопоставляем по непересекающимся интервалам, дубль не покрывает соседнюю позицию.
        $seen = [];
        foreach ($anchors as $anchor) {
            if (preg_match('/^\\[?((?:sheet:.+:row:|page:\\d+:line:))(\\d+)\\]?$/uD', $anchor, $m)) {
                if ($windowed && preg_match('/^page:(\d+):line:$/D', $m[1], $page)) {
                    $seen['window'][] = (int) $page[1] * 100000 + (int) $m[2];
                } else {
                    $seen[$m[1]][] = (int) $m[2];
                }
            }
        }
        foreach ($seen as &$values) {
            sort($values, SORT_NUMERIC);
        }
        unset($values);
        $offsets = [];
        $missing = [];
        foreach ($this->entries as $entry) {
            $start = $entry->start;
            $end = $entry->end;
            $keys = [$entry->prefix()];
            if (str_starts_with($entry->containerKey, 'sheet:')) {
                $keys[] = $entry->containerKey.':row:';
            }
            if ($windowed && (isset($this->windowSpans[$entry->positionId]) || str_starts_with($entry->containerKey, 'page:'))) {
                [$start, $end] = $this->span($entry->positionId);
                $keys = ['window'];
            }
            foreach ($keys as $key) {
                $i = $offsets[$key] ?? 0;
                while (isset($seen[$key][$i]) && $seen[$key][$i] < $start) {
                    $i++;
                }
                $offsets[$key] = $i;
                if (isset($seen[$key][$i]) && $seen[$key][$i] <= $end) {
                    $offsets[$key]++;

                    continue 2;
                }
            }
            $missing[] = $entry->positionId;
        }

        return $missing;
    }
}
