<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\BrowseHub\BrowseHubWorkRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Support\Telemetry\TraceId;
use BrowseHub\Contracts\Tasks\TaskLifecycleObserver;
use BrowseHub\Domain\Dto\StagedArtifact;
use BrowseHub\Domain\Dto\StoredArtifact;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Support\Facades\Context;
use LogicException;
use Override;

/**
 * Enforces Agelto's canonical lock order (`prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs`)
 * and synchronizes `prc_browsehub_task_links` + Process Core deferred work wakes.
 */
final readonly class AgeltoProcessCoreTaskObserver implements TaskLifecycleObserver
{
    public function __construct(
        private BrowseHubWorkRepository $work,
        private StorageCapacityRepository $capacity,
        private ProcessPolicy $policy,
        private OutboxRepository $outbox,
        private TransitionRepository $transitions,
    ) {}

    #[Override]
    public function lockBeforeTask(Task $task, ?StagedArtifact $staged): void
    {
        if ($staged !== null && $staged->attachment instanceof VerifiedArtifact) {
            $domains = [$staged->attachment->reservation->domainId];
            $restoreDomain = $staged->metadata['restore_domain_id'] ?? null;
            if (is_string($restoreDomain)) {
                $domains[] = new ProcessUuid($restoreDomain);
            }
            $this->capacity->lockDomains($domains);
        }

        $this->work->lockOwner($task->id);
    }

    #[Override]
    public function onUploaded(Task $task, StoredArtifact $artifact): void
    {
        $this->withTaskTrace($task, function (?string $traceId) use ($task, $artifact): void {
            $this->work->attachBlob($task->id, $artifact->artifactRef);

            $work = $this->work->lockedWorkForTask($task->id);
            if ($work !== null && $work->string('state') === WorkState::Deferred->value) {
                $this->wakeDeferredWorkLocked(
                    work: $work,
                    reasonCode: 'desktop_download_uploaded',
                    taskId: $task->id,
                    workstationId: $task->assigned_workstation_id ?? 'browsehub',
                    traceId: $traceId,
                );
            }
        });
    }

    #[Override]
    public function onFailed(Task $task, string $errorCode, ?string $detail): void
    {
        $this->withTaskTrace($task, function (?string $traceId) use ($task, $errorCode): void {
            $work = $errorCode === DesktopTaskError::OwnerTerminal->value ? null : $this->work->lockedWorkForTask($task->id);
            $this->work->retireFailed($task->id);

            if ($work !== null && $work->string('state') === WorkState::Deferred->value) {
                $this->wakeDeferredWorkLocked(
                    work: $work,
                    reasonCode: 'desktop_download_failed',
                    taskId: $task->id,
                    workstationId: $task->assigned_workstation_id ?? 'browsehub',
                    traceId: $traceId,
                );
            }
        });
    }

    #[Override]
    public function onConsumed(Task $task): void
    {
        $this->withTaskTrace($task, function () use ($task): void {
            $this->work->retireConsumed($task->id);
        });
    }

    /**
     * @param  \Closure(?string): void  $callback
     */
    private function withTaskTrace(Task $task, \Closure $callback): void
    {
        $traceId = TraceId::normalize($task->context_payload['trace_id'] ?? null);
        $hadBefore = Context::has('trace_id');
        $before = $hadBefore ? Context::get('trace_id') : null;
        if ($traceId !== null) {
            Context::add('trace_id', $traceId);
        }
        try {
            $callback($traceId);
        } finally {
            if ($traceId !== null) {
                Context::forget('trace_id');
                if ($hadBefore) {
                    Context::add('trace_id', $before);
                }
            }
        }
    }

    private function wakeDeferredWorkLocked(
        LedgerRow $work,
        string $reasonCode,
        string $taskId,
        string $workstationId,
        ?string $traceId = null,
    ): void {
        $workId = $work->string('id');
        $prevSeq = $work->int('transition_seq');
        $nextSeq = $prevSeq + 1;

        $changed = $this->work->wakeDeferred($workId, $prevSeq, $nextSeq);
        if ($changed !== 1) {
            throw new LogicException('Locked deferred work changed during BrowseHub download wake.');
        }

        $details = [
            'task_id' => $taskId,
            'workstation_id' => $workstationId,
        ];
        if ($traceId !== null) {
            $details['trace_id'] = $traceId;
        }

        $this->transitions->recordWork(new TransitionData(
            eventId: ProcessUuid::random(),
            projectionMessageId: ProcessUuid::random(),
            entityId: new ProcessUuid($workId),
            entitySeq: $nextSeq,
            previousState: WorkState::Deferred->value,
            newState: WorkState::Ready->value,
            reasonCode: $reasonCode,
            actor: ActorKind::Worker,
            generation: $work->int('generation'),
            details: $details,
        ));

        $stage = StageCode::from($work->string('stage'));
        $this->outbox->enqueueFeederWake(ProcessUuid::random(), $this->policy->parentLane($stage));
    }
}
