<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;

/** Each normalized row/total keeps every accepted chunk that attests its source anchor. */
final readonly class StitchedEstimate
{
    /**
     * @param  non-empty-list<AnchoredEstimateRow>  $rows
     * @param  list<FlatTotalNode>  $totals
     * @param  array<string,non-empty-list<ProcessUuid>>  $rowChunks
     * @param  array<string,non-empty-list<ProcessUuid>>  $totalChunks
     * @param  list<string>  $reconciledBoundaries
     * @param  array<string, mixed>|null  $passport
     */
    public function __construct(
        public AnalysisWindowPlan $plan,
        public array $rows,
        public array $totals,
        public array $rowChunks,
        public array $totalChunks,
        public array $reconciledBoundaries = [],
        public ?string $estimateNumber = null,
        public ?array $passport = null,
    ) {}

    /** @return array<string, mixed> Полный результат склейки до проекции в бизнес-таблицы. */
    public function payload(): array
    {
        return [
            'ordinal' => $this->plan->estimateOrdinal, 'required' => $this->plan->required->fields(),
            'estimate_number' => $this->estimateNumber, 'passport' => $this->passport,
            'rows' => array_map(static fn ($row): array => $row->toArray(), $this->rows),
            'totals' => array_map(static fn ($node): array => $node->toArray(), $this->totals),
            'row_chunks' => array_map(static fn ($ids): array => array_map(static fn ($id): string => $id->value, $ids), $this->rowChunks),
            'total_chunks' => array_map(static fn ($ids): array => array_map(static fn ($id): string => $id->value, $ids), $this->totalChunks),
        ];
    }
}
