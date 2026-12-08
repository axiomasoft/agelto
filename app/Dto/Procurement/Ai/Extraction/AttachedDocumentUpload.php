<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class AttachedDocumentUpload implements StageCheckpoint
{
    /**
     * @param  array<string, mixed>|null  $pendingRepairPayload
     */
    public function __construct(
        public ProcessUuid $fileId,
        public ContentHash $sourceHash,
        public ?int $sliceIndex = null,
        public ?int $targetStartPage = null,
        public ?int $targetEndPage = null,
        public ?int $sliceStartPage = null,
        public ?int $sliceEndPage = null,
        public ?int $contextLeadPages = null,
        public ?int $sliceBytes = null,
        public ?ContentHash $uploadedHash = null,
        public ?int $estimateOrdinal = null,
        public int $reaskCount = 0,
        public string $primaryCostUsd = '0.00000000',
        public string $cumulativeReaskCostUsd = '0.00000000',
        public ?string $previousJobId = null,
        public ?string $pendingCanonicalJson = null,
        public ?array $pendingRepairPayload = null,
    ) {
        if ($reaskCount < 0 || $reaskCount > 2) {
            throw new \InvalidArgumentException('Attached document reaskCount must be between 0 and 2.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }
}
