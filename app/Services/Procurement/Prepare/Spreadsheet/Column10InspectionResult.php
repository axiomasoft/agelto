<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;

/**
 * Deterministic diagnostic outcome of Column10SwapInspector (04 §3.2.2).
 */
final readonly class Column10InspectionResult
{
    public function __construct(
        public ?EstimateFormVariant $detectedVariant,
        public ?CalcMethod $detectedCalcMethod,
        public bool $swapCorrected,
        public bool $ambiguous,
        public ?string $reason,
        public int $sampledRows,
        public int $bimMatches,
        public int $rimMatches,
        public ?EstimateFormVariant $headerVoteCol9 = null,
        public ?EstimateFormVariant $headerVoteCol10 = null,
        public bool $mdsCols6And7Swapped = false,
        public ?ColumnMapperSheet $correctedSheet = null,
        public ?string $detectedBimLayout = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toTelemetryArray(): array
    {
        return [
            'detected_variant' => $this->detectedVariant?->value,
            'detected_calc_method' => $this->detectedCalcMethod?->value,
            'detected_bim_layout' => $this->detectedBimLayout,
            'swap_corrected' => $this->swapCorrected,
            'ambiguous' => $this->ambiguous,
            'reason' => $this->reason,
            'sampled_rows' => $this->sampledRows,
            'bim_matches' => $this->bimMatches,
            'rim_matches' => $this->rimMatches,
            'header_vote_col9' => $this->headerVoteCol9?->value,
            'header_vote_col10' => $this->headerVoteCol10?->value,
            'mds_cols6_col7_swapped' => $this->mdsCols6And7Swapped,
        ];
    }
}
