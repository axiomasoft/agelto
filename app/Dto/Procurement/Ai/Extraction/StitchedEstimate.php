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
}
