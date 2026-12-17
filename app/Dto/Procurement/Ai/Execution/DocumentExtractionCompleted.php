<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class DocumentExtractionCompleted implements ValidatedStageResult
{
    /**
     * @param  array<string, mixed>|null  $secondOpinion
     */
    public function __construct(
        public ProcessUuid $physicalCallId,
        public ProcessUuid $remoteJobId,
        public ContentHash $sourceHash,
        public ContentHash $outputHash,
        public string $canonicalJson,
        public int $reaskAttempts = 0,
        public ?string $reaskReason = null,
        public string $cumulativeReaskCostUsd = '0.00000000',
        public ?bool $needsReview = null,
        public ?string $branchReason = null,
        public ?array $secondOpinion = null,
    ) {}

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }
}
