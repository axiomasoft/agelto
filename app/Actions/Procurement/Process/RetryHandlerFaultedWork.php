<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\ManualRetryKind;

/**
 * Ручной выход из blocked(handler_fault_limit) или карантина. Исчерпанный work → superseded,
 * новый explicit manual intent/work key со свежим budget, history и evidence сохранены. Повтор
 * той же команды (commandId) — Duplicate без второго intent; конкурирующая команда со старым
 * expectedTransitionSeq — VersionConflict. Generic ResumeScope/ValidateHandler/смена версии этот
 * work не освобождают, автоматический scheduler эту мутацию не вызывает. RBAC проверяет caller.
 */
final readonly class RetryHandlerFaultedWork
{
    public function __construct(private RetryWork $retry) {}

    public function execute(WorkId $workId, int $expectedTransitionSeq, ProcessUuid $commandId, string $reason, ?int $actorId = null, bool $quarantine = false): WorkMutationResult
    {
        $kind = $quarantine ? ManualRetryKind::Quarantine : ManualRetryKind::HandlerFault;

        return $this->retry->execute($kind, $workId, $expectedTransitionSeq, $commandId, $reason, $actorId);
    }
}
