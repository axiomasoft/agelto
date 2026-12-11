<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Application\Schema\CanonicalJson;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class BulkReprepareDocumentsAction
{
    public function __construct(
        private DocumentWorkRepository $documentWorks,
        private ProcessOperatorCommands $commands,
        private ProcessTransaction $transactions,
        private RunStoreRepository $runs,
    ) {}

    /**
     * @param  iterable<int|string, Document>  $documents
     * @return array{queued: int, skipped: int}
     */
    public function execute(User $actor, iterable $documents, ProcessUuid $commandId, string $reason): array
    {
        if (! $actor->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin')) {
            throw new AuthorizationException('Недостаточно прав для переподготовки документов.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('Укажите причину переподготовки.');
        }

        $canRetryFailedItem = $actor->hasPermission(ProcessControlPermission::RetryFailedItem, panelId: 'admin');
        $canRetryHandlerFault = $actor->hasPermission(ProcessControlPermission::RetryHandlerFault, panelId: 'admin');

        $queued = 0;
        $skipped = 0;

        foreach ($documents as $document) {
            $perDocCommand = ProcessUuid::derived("bulk-reprepare:{$commandId->value}:{$document->id}");
            $triggerKey = 'document-reprepare:'.$perDocCommand->value;

            /** @var array{action: string, work_id?: string, seq?: int} $decision */
            $decision = $this->transactions->run(function () use (
                $actor,
                $document,
                $perDocCommand,
                $triggerKey,
                $canRetryFailedItem,
                $canRetryHandlerFault,
            ): array {
                // Serialize concurrent consumption of the same per-document command UUID before any eligibility check.
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$triggerKey]);

                if (LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key = ? FOR UPDATE', [$triggerKey]) !== null) {
                    return ['action' => 'skipped'];
                }

                if (! Document::query()->procurementCatalog()->whereKey($document->id)->exists()) {
                    $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                    return ['action' => 'skipped'];
                }

                $docRow = LedgerRow::one(
                    'SELECT id, current_version_id, removed_at FROM prc_documents WHERE id = ? FOR UPDATE',
                    [$document->id],
                );
                if ($docRow === null || $docRow->nullableString('removed_at') !== null || $docRow->nullableInt('current_version_id') === null) {
                    $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                    return ['action' => 'skipped'];
                }

                $versionId = $docRow->int('current_version_id');
                $blocking = LedgerRow::one(
                    "SELECT w.id, w.state, w.reason_code, w.transition_seq
                     FROM prc_process_work w
                     WHERE w.stage = 'prepare'
                       AND w.document_version_id = ?
                       AND (
                           w.state IN ('ready', 'admitted', 'running', 'deferred', 'blocked')
                           OR (
                               w.state = 'failed_item'
                               AND NOT EXISTS (
                                   SELECT 1 FROM prc_process_work s
                                   WHERE s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text
                               )
                           )
                       )
                     ORDER BY w.created_at DESC, w.id DESC
                     LIMIT 1",
                    [$versionId],
                );

                if ($blocking !== null) {
                    $state = $blocking->string('state');
                    $workUuid = $blocking->nullableString('id');
                    $seq = $blocking->nullableInt('transition_seq');

                    if ($state === 'failed_item' && $workUuid !== null && $seq !== null) {
                        if (! $canRetryFailedItem) {
                            $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                            return ['action' => 'skipped'];
                        }

                        $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'pending_retry', complete: false);

                        return ['action' => 'retry_failed_item', 'work_id' => $workUuid, 'seq' => $seq];
                    }

                    if (
                        $state === 'blocked'
                        && $blocking->nullableString('reason_code') === BlockedReason::HandlerFaultLimit->value
                        && $workUuid !== null
                        && $seq !== null
                    ) {
                        if (! $canRetryHandlerFault) {
                            $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                            return ['action' => 'skipped'];
                        }

                        $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'pending_retry', complete: false);

                        return ['action' => 'retry_handler_fault', 'work_id' => $workUuid, 'seq' => $seq];
                    }

                    // Active or non-retryable blocked prepare work: never fall back to reprepare().
                    $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                    return ['action' => 'skipped'];
                }

                if ($this->documentWorks->reprepare($document->id, $perDocCommand, $actor->id)) {
                    return ['action' => 'queued'];
                }

                $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                return ['action' => 'skipped'];
            });

            $action = $decision['action'];
            if ($action === 'retry_failed_item' || $action === 'retry_handler_fault') {
                $workId = new WorkId(new ProcessUuid($decision['work_id'] ?? ''));
                $seq = $decision['seq'] ?? 0;
                $result = $action === 'retry_failed_item'
                    ? $this->commands->retryFailedItem($actor, $workId, $seq, $perDocCommand, $trimmedReason)
                    : $this->commands->retryHandlerFaultedWork($actor, $workId, $seq, $perDocCommand, $trimmedReason);

                $this->transactions->run(function () use ($triggerKey, $perDocCommand, $actor): void {
                    $runId = ProcessUuid::derived($triggerKey);
                    $row = LedgerRow::one('SELECT discovery_outcome FROM prc_process_runs WHERE id = ? FOR UPDATE', [$runId->value]);
                    if ($row !== null && $row->string('discovery_outcome') === 'collecting') {
                        $this->runs->completeCreatedRunLocked(
                            runId: $runId,
                            eventId: ProcessUuid::derived('document-reprepare-close:'.$perDocCommand->value),
                            projectionMessageId: ProcessUuid::derived('document-reprepare-close-proj:'.$perDocCommand->value),
                            actor: ActorKind::Operator,
                            actorId: $actor->id,
                        );
                    }
                });

                if ($result->status === OperatorCommandStatus::Applied) {
                    $queued++;
                } else {
                    $skipped++;
                }

                continue;
            }

            if ($action === 'queued') {
                $queued++;
            } else {
                $skipped++;
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    private function recordOutcomeLocked(
        ProcessUuid $perDocCommand,
        string $triggerKey,
        int $documentId,
        int $actorId,
        string $outcome,
        bool $complete,
    ): void {
        CallerTransaction::require('Bulk reprepare outcome');
        if (LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key = ?', [$triggerKey]) !== null) {
            return;
        }

        $runId = ProcessUuid::derived($triggerKey);
        $this->runs->storeRun(
            id: $runId,
            kind: RunKind::Manual,
            triggerKey: $triggerKey,
            profileId: null,
            configuration: new VersionedPayload(CanonicalJson::encode([
                'pipeline' => 'document_reprepare',
                'document_id' => $documentId,
                'command_id' => $perDocCommand->value,
                'outcome' => $outcome,
            ]), 1),
            requestedBy: $actorId,
            eventId: ProcessUuid::derived('document-reprepare-evt:'.$perDocCommand->value),
            projectionMessageId: ProcessUuid::derived('document-reprepare-proj:'.$perDocCommand->value),
        );
        if ($complete) {
            $this->runs->completeCreatedRunLocked(
                runId: $runId,
                eventId: ProcessUuid::derived('document-reprepare-close:'.$perDocCommand->value),
                projectionMessageId: ProcessUuid::derived('document-reprepare-close-proj:'.$perDocCommand->value),
                actor: ActorKind::Operator,
                actorId: $actorId,
            );
        }
    }
}
