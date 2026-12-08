<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

/**
 * Контекст бюджета и числа попыток для `ReaskPolicy` (`04 §6`).
 */
final readonly class ReaskBudgetContext
{
    public function __construct(
        public int $reaskCount,
        public ?string $primaryCostUsd,
        public ?string $reaskEstimatedCostUsd,
        public string $cumulativeReaskCostUsd = '0.00',
        public ?string $analysisTrack = null,
        public ?string $previousJobId = null,
        public ?string $escalationModel = null,
        public ?string $escalationEffort = null,
        public ?string $discrepancyRatio = null,
    ) {}
}
