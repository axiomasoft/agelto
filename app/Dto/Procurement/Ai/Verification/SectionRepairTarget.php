<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Dto\Procurement\Ai\Planning\PageRange;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Точная цель точечного ремонта (`04 §5.2`, `04 §6`):
 * проблемный раздел/подраздел (разрыв нумерации + дефицит суммы) или срыв инварианта КС-3.
 */
final readonly class SectionRepairTarget
{
    /**
     * @param  list<string>  $missingPositionNumbers
     * @param  list<int>  $anomalousRowIndexes
     */
    public function __construct(
        public string $sectionId,
        public ?string $pageRange,
        public array $missingPositionNumbers,
        public string $declaredSubtotal,
        public string $computedSubtotal,
        public string $delta,
        public array $anomalousRowIndexes = [],
        public string $reason = 'section_gap_or_subtotal',
        public int $estimateOrdinal = 1,
        public ?string $sectionIdentity = null,
        public ?int $pageStart = null,
        public ?int $pageEnd = null,
    ) {}

    /**
     * Converts 1-based inclusive page bounds (`pageStart`/`pageEnd` or `pageRange`) once into a 0-based half-open `PageRange`.
     */
    public function toZeroBasedPageRange(): ?PageRange
    {
        if ($this->pageStart !== null && $this->pageEnd !== null && $this->pageStart >= 1 && $this->pageEnd >= $this->pageStart) {
            return new PageRange($this->pageStart - 1, $this->pageEnd);
        }

        if ($this->pageRange !== null && preg_match('/^\s*(\d+)(?:\s*-\s*(\d+))?\s*$/D', $this->pageRange, $matches) === 1) {
            $startOneBased = (int) $matches[1];
            $endOneBased = isset($matches[2]) ? (int) $matches[2] : $startOneBased;
            if ($startOneBased >= 1 && $endOneBased >= $startOneBased) {
                return new PageRange($startOneBased - 1, $endOneBased);
            }
        }

        return null;
    }

    /** @param list<self> $targets */
    public static function allWithin(array $targets, PageRange $range, bool $wholeEstimate): bool
    {
        foreach ($targets as $target) {
            $pages = $target->toZeroBasedPageRange();
            if ($pages === null ? ! $wholeEstimate : ($pages->start < $range->start || $pages->end > $range->end)) {
                return false;
            }
        }

        return $targets !== [];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    public static function resolveZeroBasedPageRange(array $target): ?PageRange
    {
        $pageStart = is_int($target['page_start'] ?? null) ? $target['page_start'] : null;
        $pageEnd = is_int($target['page_end'] ?? null) ? $target['page_end'] : null;
        $pageRange = is_string($target['page_range'] ?? null) ? $target['page_range'] : null;

        return (new self(
            sectionId: is_string($target['section_id'] ?? null) ? $target['section_id'] : '',
            pageRange: $pageRange,
            missingPositionNumbers: [],
            declaredSubtotal: '0.00',
            computedSubtotal: '0.00',
            delta: '0.00',
            pageStart: $pageStart,
            pageEnd: $pageEnd,
        ))->toZeroBasedPageRange();
    }

    /**
     * Produces a deterministic 64-hex identity digest for a repair payload's authorized target list.
     *
     * @param  array<string, mixed>  $repairPayload
     */
    public static function payloadTargetIdentity(array $repairPayload): string
    {
        $rawTargets = is_array($repairPayload['targets'] ?? null) ? $repairPayload['targets'] : [];
        $normalized = [];
        foreach ($rawTargets as $target) {
            if (! is_array($target)) {
                continue;
            }
            $rawRows = is_array($target['anomalous_row_indexes'] ?? null) ? $target['anomalous_row_indexes'] : [];
            $rows = [];
            foreach ($rawRows as $rawRow) {
                if (is_int($rawRow) || is_numeric($rawRow)) {
                    $rows[] = (int) $rawRow;
                }
            }
            sort($rows);
            $normalized[] = [
                'estimate_ordinal' => is_int($target['estimate_ordinal'] ?? null) ? $target['estimate_ordinal'] : 1,
                'section_identity' => is_string($target['section_identity'] ?? null) ? $target['section_identity'] : null,
                'section_id' => is_string($target['section_id'] ?? null) ? $target['section_id'] : '',
                'page_start' => is_int($target['page_start'] ?? null) ? $target['page_start'] : null,
                'page_end' => is_int($target['page_end'] ?? null) ? $target['page_end'] : null,
                'page_range' => is_string($target['page_range'] ?? null) ? $target['page_range'] : null,
                'anomalous_row_indexes' => $rows,
                'reason' => is_string($target['reason'] ?? null) ? $target['reason'] : null,
            ];
        }
        usort(
            $normalized,
            static fn (array $a, array $b): int => [$a['estimate_ordinal'], $a['section_identity'] ?? '', $a['section_id']]
                <=> [$b['estimate_ordinal'], $b['section_identity'] ?? '', $b['section_id']],
        );

        return CanonicalJson::hash(['version' => 1, 'targets' => $normalized]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'estimate_ordinal' => $this->estimateOrdinal,
            'section_id' => $this->sectionId,
            'section_identity' => $this->sectionIdentity,
            'page_range' => $this->pageRange,
            'page_start' => $this->pageStart,
            'page_end' => $this->pageEnd,
            'missing_position_numbers' => $this->missingPositionNumbers,
            'declared_subtotal' => $this->declaredSubtotal,
            'computed_subtotal' => $this->computedSubtotal,
            'delta' => $this->delta,
            'anomalous_row_indexes' => $this->anomalousRowIndexes,
            'reason' => $this->reason,
        ];
    }
}
