<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Dto\Procurement\Process\Provider\ReceiptRef;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisWorkRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Support\Database\TransactionGuard;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;

/**
 * Пробуждает ожидающую работу Process Core после терминального или pre-submit события DirectBatch.
 */
final readonly class DirectBatchProcessWake
{
    public function __construct(
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private ProcessPolicy $policy,
        private StageRegistry $registry,
        private RequestRepository $requests,
        private DirectBatchRepository $batches = new DirectBatchRepository,
        private AnalysisWorkRepository $work = new AnalysisWorkRepository,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function wakeIfLiveLocked(
        string $physicalCallId,
        ?VerifiedReceipt $receipt = null,
        bool $provedNotSent = false,
        bool $unknownUnresolved = false,
    ): bool {
        CallerTransaction::require('DirectBatch process wake');
        TransactionGuard::requireActive('DirectBatch process wake', DB::connection($this->options->connection));

        $item = $this->batches->lockItemByPhysicalCall($physicalCallId);
        $work = $this->work->lockForDirectBatchRecovery($physicalCallId);

        if ($work === null) {
            if ($item !== null && $this->isOpenConsumerState($item->consumerState)) {
                $workState = $this->work->lockWorkStateForRevoke($item->workId)?->string('state');
                $this->batches->updateItemConsumerStateLocked(
                    $item->id,
                    $workState === WorkState::Cancelled->value
                        ? DirectBatchItemConsumerState::Cancelled
                        : DirectBatchItemConsumerState::Superseded,
                );
            }

            return false;
        }

        $workId = $work->string('id');
        $state = $work->string('state');
        $reasonCode = $work->nullableString('reason_code');
        $workInputHash = $work->string('work_input_hash');
        $expectedInputHash = $work->string('expected_input_hash');
        $intentId = $work->nullableString('intent_id');
        $intentState = $work->nullableString('intent_state');
        $intentActive = $intentId === null || $intentState === IntentState::Active->value;

        $isTerminalOrStale = in_array($state, [
            WorkState::Cancelled->value,
            WorkState::Superseded->value,
            WorkState::Succeeded->value,
            WorkState::FailedItem->value,
        ], true)
            || $workInputHash !== $expectedInputHash
            || ! $intentActive;

        if ($isTerminalOrStale) {
            if ($item !== null && $this->isOpenConsumerState($item->consumerState)) {
                $consumerState = $state === WorkState::Cancelled->value
                    ? DirectBatchItemConsumerState::Cancelled
                    : DirectBatchItemConsumerState::Superseded;
                $this->batches->updateItemConsumerStateLocked($item->id, $consumerState);
            }

            return false;
        }

        if ($state === WorkState::Deferred->value && $reasonCode === DeferralReason::WaitingRemoteJob->value) {
            $plan = $this->buildRecoveryPlan(
                physicalCallId: $physicalCallId,
                expectedInputHash: $expectedInputHash,
                recipeHash: $work->string('recipe_hash'),
                receipt: $receipt,
                provedNotSent: $provedNotSent,
                unknownUnresolved: $unknownUnresolved,
            );

            $stage = StageCode::from($work->string('stage'));
            $codec = $this->registry->payloadCodec();
            $rawCheckpoint = $work->nullableString('checkpoint');
            $checkpointSchemaVersion = $work->nullableInt('checkpoint_schema_version');
            $currentEnvelope = ($rawCheckpoint !== null && $checkpointSchemaVersion !== null)
                ? $codec->decodeCheckpoint(new VersionedPayload($rawCheckpoint, $checkpointSchemaVersion))
                : null;
            $progress = $currentEnvelope->stageProgress ?? $this->registry->initialProgress($stage);
            $encodedCheckpoint = $codec->encodeCheckpoint(new WorkCheckpointEnvelope($progress, $plan));
            if ($encodedCheckpoint->json === null || $encodedCheckpoint->schemaVersion === null) {
                throw new \LogicException('Encoded DirectBatch recovery checkpoint cannot be null.');
            }

            $updated = $this->work->wakeDirectBatchWait(
                workId: $workId,
                expectedCheckpointSeq: $work->int('checkpoint_seq'),
                checkpointJson: $encodedCheckpoint->json,
                checkpointSchemaVersion: $encodedCheckpoint->schemaVersion,
            );

            if ($updated === null) {
                return false;
            }

            $this->transitions->recordWork(new TransitionData(
                eventId: ProcessUuid::random(),
                projectionMessageId: ProcessUuid::random(),
                entityId: new ProcessUuid($workId),
                entitySeq: $updated->int('transition_seq'),
                previousState: WorkState::Deferred->value,
                newState: WorkState::Ready->value,
                reasonCode: 'direct_batch',
                actor: ActorKind::System,
                generation: $work->int('generation'),
            ));

            $this->outbox->enqueueWorkFeederWake(
                ProcessUuid::random(),
                $this->policy->parentLane($stage),
                new WorkId(new ProcessUuid($workId)),
            );

            if ($item !== null && $this->isOpenConsumerState($item->consumerState)) {
                $this->batches->updateItemConsumerStateLocked($item->id, DirectBatchItemConsumerState::Woken);
            }

            return true;
        }

        if ($state === WorkState::Blocked->value && $reasonCode === BlockedReason::ProviderResultUnknown->value) {
            return $this->work->scheduleProviderRecovery($workId);
        }

        return false;
    }

    private function buildRecoveryPlan(
        string $physicalCallId,
        string $expectedInputHash,
        string $recipeHash,
        ?VerifiedReceipt $receipt,
        bool $provedNotSent,
        bool $unknownUnresolved,
    ): ProviderRecoveryPlan {
        $call = $receipt !== null ? $receipt->call : $this->requests->get($physicalCallId);
        $purpose = match ($call->purpose) {
            OperationPurpose::Generate => ProviderOperationPurpose::Generation,
            OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh, OperationPurpose::CacheStorage => ProviderOperationPurpose::Cache,
            OperationPurpose::FileUpload => ProviderOperationPurpose::File,
            OperationPurpose::Lookup, OperationPurpose::Delete, OperationPurpose::InputTokenCount => ProviderOperationPurpose::Lookup,
        };

        $mode = match (true) {
            $receipt !== null => match ($receipt->assessment->outcome) {
                ReceiptOutcome::Success => $call->purpose === OperationPurpose::Generate
                    ? ProviderRecoveryMode::ResumeFromReceipt
                    : ProviderRecoveryMode::ResumeProviderAsset,
                ReceiptOutcome::NonbillableCacheMiss, ReceiptOutcome::NonbillableRetry => ProviderRecoveryMode::KnownRetryEligible,
                ReceiptOutcome::BilledError, ReceiptOutcome::Unknown => ProviderRecoveryMode::BlockedUnknown,
            },
            $provedNotSent && ! $unknownUnresolved => ProviderRecoveryMode::KnownRetryEligible,
            default => ProviderRecoveryMode::BlockedUnknown,
        };

        $receiptRef = $receipt === null ? null : new ReceiptRef(
            id: new ProcessUuid($call->receiptId),
            disk: $call->receiptDisk,
            key: $call->receiptUploadKey,
            sha256: new ContentHash($receipt->hash),
            schemaVersion: 1,
        );

        return new ProviderRecoveryPlan(
            mode: $mode,
            logicalRequestId: new ProcessUuid($call->authorization->logicalRequestId),
            physicalCallId: new ProcessUuid($call->authorization->physicalCallId),
            purpose: $purpose,
            receipt: $receiptRef,
            expectedInputHash: new ContentHash($expectedInputHash),
            recipeHash: new ContentHash($recipeHash),
            requestEpoch: $call->authorization->requestEpoch,
            verifiedReceipt: $receipt,
            recoveryExpired: $unknownUnresolved && $receipt === null,
        );
    }

    private function isOpenConsumerState(DirectBatchItemConsumerState $state): bool
    {
        return in_array($state, [
            DirectBatchItemConsumerState::Waiting,
            DirectBatchItemConsumerState::Woken,
        ], true);
    }
}
