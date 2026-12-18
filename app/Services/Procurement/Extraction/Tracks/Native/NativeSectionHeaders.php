<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * Одноимённые разделы различаются явным индексом или порядком появления.
 *
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final class NativeSectionHeaders
{
    /** @var array<string, list<int>> */
    private array $queues = [];

    /** @var array<int, true> */
    private array $used = [];

    private int $fallbackNext = 0;

    private ?string $lastSectionKey = null;

    /** @param array<array-key, mixed> $rawSections */
    public function __construct(array $rawSections, private readonly string $format)
    {
        foreach ($rawSections as $secIdx => $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $secNum = is_scalar($sec['num'] ?? null) ? trim((string) $sec['num']) : '';
            $secName = is_scalar($sec['name'] ?? null) ? trim((string) $sec['name']) : '';
            $this->queues[$secNum.'|'.$secName][] = (int) $secIdx;
        }
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return AttachedRow|null
     */
    public function next(array $item, int $rowIndex): ?array
    {
        $explicit = is_int($item['section_index'] ?? null) ? $item['section_index'] : null;
        $number = is_string($item['section_num'] ?? null) ? trim($item['section_num']) : '';
        $name = is_string($item['section_name'] ?? null) ? trim($item['section_name']) : '';
        if ($explicit === null && $number === '' && $name === '') {
            return null;
        }

        $key = $explicit !== null ? 'idx:'.$explicit : 'lbl:'.$number.'|'.$name;
        if ($key === $this->lastSectionKey) {
            return null;
        }
        $this->lastSectionKey = $key;
        $index = $explicit ?? $this->resolve($number, $name);
        $title = trim(($number !== '' ? $number.'. ' : '').$name);

        return NativeLayout::makeHeaderRow(
            rowIndex: $rowIndex,
            rowType: RowType::SectionHeader,
            name: $title !== '' ? $title : 'Раздел',
            sourceLocation: "{$this->format}:section:{$index}",
        );
    }

    private function resolve(string $secNum, string $secName): int
    {
        $key = $secNum.'|'.$secName;
        if (isset($this->queues[$key]) && $this->queues[$key] !== []) {
            $idx = array_shift($this->queues[$key]);
            $this->used[$idx] = true;

            return $idx;
        }
        while (isset($this->used[$this->fallbackNext])) {
            $this->fallbackNext++;
        }
        $idx = $this->fallbackNext++;
        $this->used[$idx] = true;

        return $idx;
    }
}
