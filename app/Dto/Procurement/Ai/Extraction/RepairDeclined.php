<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Process\Core\StageCode;

/** The primary estimate remains valid evidence if a new reservation was denied before sending. */
final readonly class RepairDeclined implements ValidatedStageResult
{
    public const array REASONS = ['reask_exhausted', 'budget_cap_exceeded', 'budget_pricing_unavailable', 'provider_budget', 'max_cost_per_document_exceeded'];

    public function __construct(public ContentHash $repairKey, public string $reason)
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Cannot classify an uncertain operation as an unsent repair.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }
}
