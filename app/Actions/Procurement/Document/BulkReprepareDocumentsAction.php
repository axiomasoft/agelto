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
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class BulkReprepareDocumentsAction
{
    public function __construct(
        private DocumentWorkRepository $documentWorks,
        private ProcessOperatorCommands $commands,
        private ProcessTransaction $transactions,
        private RunStoreRepository $runs,
        private DocumentActionRepository $records = new DocumentActionRepository,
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
                if ($this->runs->lockReprepareTrigger($triggerKey)) {
                    return ['action' => 'skipped'];
                }

                if (! $this->records->inCatalog($document->id)) {
                    $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                    return ['action' => 'skipped'];
                }

                $docRow = $this->records->lockHead($document->id);
                if ($docRow === null || $docRow->nullableString('removed_at') !== null || $docRow->nullableInt('current_version_id') === null) {
                    $this->recordOutcomeLocked($perDocCommand, $triggerKey, $document->id, $actor->id, 'skipped', complete: true);

                    return ['action' => 'skipped'];
                }

                $versionId = $docRow->int('current_version_id');
                $blocking = $this->records->blockingPreparation($versionId);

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
                    $row = $this->runs->lockDiscovery($runId);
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
        if ($this->runs->hasTrigger($triggerKey)) {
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
