<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Batch;

/**
 * Сводка финансового учёта аккаунта со строгим разделением резерва, оценки по usage и подтверждённого биллинга.
 */
final readonly class DirectBatchBillingSummary
{
    public function __construct(
        public int $reservedUpperBoundMicros,
        public int $estimatedUsageCostMicros,
        public ?int $confirmedBillingMicros,
        public string $granularity,
        public ?int $deltaMicros,
    ) {}
}
