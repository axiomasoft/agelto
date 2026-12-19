<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use DateTimeImmutable;

final readonly class BatchRetrySchedule
{
    public function __construct(
        private DirectBatchPolicy $policy,
        private ProcessClock $clock,
    ) {}

    public function isPastDeadline(string $deadline): bool
    {
        return $this->clock->dbNow()->value >= new DateTimeImmutable($deadline);
    }

    public function isPastReconcileDeadline(DirectBatchRecord $batch): bool
    {
        $anchor = new DateTimeImmutable($batch->submittedAt ?? $batch->submitStartedAt ?? $batch->createdAt);
        $seconds = $this->policy->reconcileDeadlineSeconds;

        return $this->clock->dbNow()->value >= $anchor->modify("+{$seconds} seconds");
    }

    public function nextBackoffAt(int $attempts): DateTimeImmutable
    {
        $delay = $this->policy->backoffSeconds($attempts);

        return $this->clock->dbNow()->value->modify("+{$delay} seconds");
    }
}
