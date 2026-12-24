<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\Execution\RepairDeclineReason;
use App\Enums\Procurement\Process\Core\StageCode;

/** The primary estimate remains valid evidence if a new reservation was denied before sending. */
final readonly class RepairDeclined implements ValidatedStageResult
{
    public const array REASONS = [RepairDeclineReason::ReaskExhausted->value, RepairDeclineReason::BudgetCapExceeded->value, RepairDeclineReason::BudgetPricingUnavailable->value, RepairDeclineReason::ProviderBudget->value, RepairDeclineReason::MaxCostPerDocumentExceeded->value];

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
