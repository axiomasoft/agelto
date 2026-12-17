<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Planning;

/** Координаты включают обе границы. Номер из печатной формы может повторяться в каждом разделе. */
final readonly class PositionManifestEntry
{
    public function __construct(
        public int $positionId,
        public string $containerKey,
        public int $containerIndex,
        public int $start,
        public int $end,
        public string $sourcePositionNumber,
        public ?int $sectionHint,
        public bool $hasResourcesHint,
        public bool $hasTotal,
    ) {}

    public function prefix(): string
    {
        return str_starts_with($this->containerKey, 'page:') ? "page:{$this->containerIndex}:line:" : "sheet:{$this->containerIndex}:row:";
    }

    /** @return array<string,mixed> */
    public function fields(): array
    {
        $prefix = $this->prefix();
        $span = str_starts_with($this->containerKey, 'page:')
            ? ['page_start' => $this->containerIndex, 'page_end' => $this->containerIndex, 'line_start' => $this->start, 'line_end' => $this->end]
            : ['row_start' => $this->start, 'row_end' => $this->end];

        return [
            'position_id' => $this->positionId, 'container_key' => $this->containerKey, 'section_hint' => $this->sectionHint,
            'anchor' => $prefix.$this->start, 'total_anchor' => $this->hasTotal ? $prefix.$this->end : null,
            'source_span' => [...$span, 'start_anchor' => $prefix.$this->start, 'end_anchor' => $prefix.$this->end],
            'source_position_number' => $this->sourcePositionNumber, 'has_resources_hint' => $this->hasResourcesHint,
            'evidence' => $this->hasTotal ? 'position_total' : 'numbered_row',
        ];
    }

    /** @return list<int|string|bool|null> */
    public function compact(): array
    {
        return [$this->containerKey, $this->containerIndex, $this->start, $this->end, $this->sourcePositionNumber, $this->sectionHint, $this->hasResourcesHint, $this->hasTotal];
    }

    public static function decode(int $id, mixed $raw, bool $compact): ?self
    {
        if (! is_array($raw)) {
            return null;
        }
        if (! $compact) {
            $span = $raw['source_span'] ?? null;
            if (($raw['position_id'] ?? null) !== $id || ! is_array($span) || ! is_string($raw['anchor'] ?? null)
                || ! preg_match('/^(sheet|page):([1-9]\\d*):(row|line):[1-9]\\d*$/D', $raw['anchor'], $match)) {
                return null;
            }
            $data = [$raw['container_key'] ?? null, (int) $match[2], $span['row_start'] ?? $span['line_start'] ?? null,
                $span['row_end'] ?? $span['line_end'] ?? null, $raw['source_position_number'] ?? null, $raw['section_hint'] ?? null,
                $raw['has_resources_hint'] ?? false, isset($raw['total_anchor'])];
        } else {
            $data = $raw;
        }
        if (! array_is_list($data) || count($data) !== 8) {
            return null;
        }
        [$key, $index, $start, $end, $number, $section, $resources, $total] = $data;
        if (! is_string($key) || ! is_int($index) || $index < 1 || (! str_starts_with($key, 'sheet:') && $key !== "page:{$index}")
            || ! is_int($start) || ! is_int($end) || $start < 1 || $end < $start || ! is_string($number)
            || ($section !== null && ! is_int($section)) || ! is_bool($resources) || ! is_bool($total)) {
            return null;
        }
        $entry = new self($id, $key, $index, $start, $end, $number, $section, $resources, $total);
        if (! $compact && ($raw['anchor'] !== $entry->prefix().$start || ($span['start_anchor'] ?? null) !== $raw['anchor']
            || ($span['end_anchor'] ?? null) !== $entry->prefix().$end)) {
            return null;
        }

        return $entry;
    }
}
