<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use BrowseHub\Contracts\Tasks\TaskLifecycleObserver;
use BrowseHub\Domain\Dto\StagedArtifact;
use BrowseHub\Domain\Dto\StoredArtifact;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Support\Facades\DB;
use LogicException;
use Override;

/**
 * Enforces Agelto's canonical lock order (`prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs`)
 * and synchronizes `prc_browsehub_task_links` + Process Core deferred work wakes.
 */
final readonly class AgeltoProcessCoreTaskObserver implements TaskLifecycleObserver
{
    public function __construct(
        private StorageCapacityRepository $capacity,
        private ProcessPolicy $policy,
        private OutboxRepository $outbox,
        private TransitionRepository $transitions,
    ) {}

    #[Override]
    public function lockBeforeTask(Task $task, ?StagedArtifact $staged): void
    {
        if ($staged !== null && $staged->attachment instanceof VerifiedArtifact) {
            $this->capacity->lockDomains([$staged->attachment->reservation->domainId]);
        }

        $workId = LedgerRow::one(
            'SELECT work_id FROM prc_browsehub_task_links WHERE task_id = ?',
            [$task->id],
        )?->string('work_id');

        if ($workId !== null) {
            LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR UPDATE', [$workId]);
        }
    }

    #[Override]
    public function onUploaded(Task $task, StoredArtifact $artifact): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET uploaded_blob_id = ?,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$artifact->artifactRef, $task->id],
        );

        $work = $this->lockedWorkForTask($task->id);
        if ($work !== null && $work->string('state') === WorkState::Deferred->value) {
            $this->wakeDeferredWorkLocked(
                work: $work,
                reasonCode: 'desktop_download_uploaded',
                taskId: $task->id,
                workstationId: $task->assigned_workstation_id ?? 'browsehub',
            );
        }
    }

    #[Override]
    public function onFailed(Task $task, string $errorCode, ?string $detail): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET is_active = false,
                 uploaded_blob_id = NULL,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$task->id],
        );

        if ($errorCode === 'owner_terminal') {
            return;
        }

        $work = $this->lockedWorkForTask($task->id);
        if ($work !== null && $work->string('state') === WorkState::Deferred->value) {
            $this->wakeDeferredWorkLocked(
                work: $work,
                reasonCode: 'desktop_download_failed',
                taskId: $task->id,
                workstationId: $task->assigned_workstation_id ?? 'browsehub',
            );
        }
    }

    #[Override]
    public function onConsumed(Task $task): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET is_active = false,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$task->id],
        );
    }

    private function lockedWorkForTask(string $taskId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT w.id, w.stage, w.state, w.generation, w.transition_seq
             FROM prc_process_work w
             JOIN prc_browsehub_task_links l ON l.work_id = w.id
             WHERE l.task_id = ?
             FOR UPDATE OF w',
            [$taskId],
        );
    }

    private function wakeDeferredWorkLocked(LedgerRow $work, string $reasonCode, string $taskId, string $workstationId): void
    {
        $workId = $work->string('id');
        $prevSeq = $work->int('transition_seq');
        $nextSeq = $prevSeq + 1;

        $changed = DB::update(
            "UPDATE prc_process_work
             SET state = 'ready',
                 reason_code = NULL,
                 due_at = NULL,
                 transition_seq = ?,
                 updated_at = clock_timestamp()
             WHERE id = ? AND state = 'deferred' AND transition_seq = ?",
            [$nextSeq, $workId, $prevSeq],
        );

        if ($changed !== 1) {
            throw new LogicException('Locked deferred work changed during BrowseHub download wake.');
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
            details: [
                'task_id' => $taskId,
                'workstation_id' => $workstationId,
            ],
        ));

        $stage = StageCode::from($work->string('stage'));
        $this->outbox->enqueueFeederWake(ProcessUuid::random(), $this->policy->parentLane($stage));
    }
}
