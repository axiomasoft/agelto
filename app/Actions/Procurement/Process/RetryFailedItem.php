<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\ManualRetryKind;

/** Ручной повтор оставляет прежнюю работу в failed_item и создаёт одного преемника. */
final readonly class RetryFailedItem
{
    public function __construct(private RetryWork $retry) {}

    public function execute(WorkId $workId, int $expectedTransitionSeq, ProcessUuid $commandId, string $reason, ?int $actorId = null): WorkMutationResult
    {
        return $this->retry->execute(ManualRetryKind::FailedItem, $workId, $expectedTransitionSeq, $commandId, $reason, $actorId);
    }
}
