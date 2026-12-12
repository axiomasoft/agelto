<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Inputs;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class DocumentExtractionInput implements WorkInput
{
    public function __construct(
        public ProcessUuid $analysisRunId,
        public ContentHash $recipeHash,
        public ?int $sliceIndex = null,
        public ?int $targetStartPage = null,
        public ?int $targetEndPage = null,
        public ?int $sliceStartPage = null,
        public ?int $sliceEndPage = null,
        public ?int $contextLeadPages = null,
        public ?int $estimateOrdinal = null,
        public ?ContentHash $repairKey = null,
    ) {
        if ($repairKey !== null && $sliceIndex === null) {
            throw new \InvalidArgumentException('A separate repair requires a slice.');
        }
        if ($sliceIndex !== null && ($sliceIndex < 0
            || $targetStartPage === null || $targetEndPage === null || $sliceStartPage === null || $sliceEndPage === null || $contextLeadPages === null
            || $sliceStartPage < 1 || $targetStartPage < $sliceStartPage || $targetEndPage < $targetStartPage || $sliceEndPage < $targetEndPage
            || $contextLeadPages < 0)) {
            throw new \InvalidArgumentException('Invalid DocumentExtractionInput slice bounds.');
        }
        if ($estimateOrdinal !== null && ($sliceIndex === null || $estimateOrdinal < 1)) {
            throw new \InvalidArgumentException('Invalid DocumentExtractionInput estimate ordinal.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }
}
