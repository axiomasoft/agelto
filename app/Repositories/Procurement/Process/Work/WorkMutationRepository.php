<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Work;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Governance\ManualRetryKind;
use App\Enums\Procurement\Process\Outcomes\AttemptTerminalKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Services\Procurement\Process\Contracts\ProviderRecoveryResolver;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\DB;

/**
 * Управляющие мутации ledger под полным prefix: CancelWork —
 * hard cancel конкретного nonterminal work, CancelRun — отмена намерения run без слепой отмены
 * shared work, RetryWork — новый manual intent/work key для заблокированной или неудачной работы.
 * Все методы выполняются в ProcessTransaction вызывающего Action;
 * RBAC проверяет caller, bypass state через adapters запрещён. Generation+1 отзывает владельца,
 * поздняя публикация невозможна; история (attempts, transitions, run links) не удаляется.
 */
final readonly class WorkMutationRepository
{
    private const int REASON_LIMIT = 200;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkStoreRepository $works,
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private SubjectLockResolver $resolver,
        private ProcessPolicy $policy,
        private IntentRepository $intents,
        private DetailSnapshotRepository $details,
    ) {}

    /** @param array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid} $ids */
    public function releaseReviewedWork(AuthoritySnapshot $snapshot, string $reason, int $expectedTransitionSeq,
        int $actorId, array $ids): WorkMutationResult|PrefixFailure
    {
        CallerTransaction::require('Work policy review');
        $reason = self::reason($reason);
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
        if ($prefix instanceof PrefixFailure) {
            return $prefix;
        }
        $work = $prefix->work;
        if ($work->int('transition_seq') !== $expectedTransitionSeq) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }
        if ($work->string('state') !== WorkState::Blocked->value
            || $work->nullableString('reason_code') !== BlockedReason::PolicyReview->value
            || $prefix->group !== null || $prefix->members !== [] || ! $prefix->intentActive
            || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            return WorkMutationResult::refused(WorkMutationStatus::NotEligible);
        }
        if ($this->works->lockedCheckpoint($work)?->providerRecoveryPlan instanceof ProviderRecoveryPlan
            || $this->hasActiveProviderRequest($snapshot->workId)) {
            return WorkMutationResult::refused(WorkMutationStatus::ProviderUnresolved);
        }
        // Нестабильные части detail при повторном чтении снова сравнились бы со старым снимком.
        // В screening сохраняем уже принятый прогресс анализа.
        $resetDetail = $snapshot->input instanceof DetailInput
            ? 'checkpoint = NULL, checkpoint_schema_version = NULL, checkpoint_seq = checkpoint_seq + 1,'
            : '';
        $blockedPolicyReview = BlockedReason::PolicyReview->value;
        $workBlocked = WorkState::Blocked->value;
        $workReady = WorkState::Ready->value;
        $changed = DB::update("UPDATE prc_process_work SET state = '{$workReady}', reason_code = NULL,
            {$resetDetail} transition_seq = transition_seq + 1, updated_at = clock_timestamp()
            WHERE id = ? AND transition_seq = ? AND state = '{$workBlocked}' AND reason_code = '{$blockedPolicyReview}'",
            [$snapshot->workId->value->value, $expectedTransitionSeq]);
        if ($changed !== 1) {
            throw new \LogicException('Locked work changed during operator review.');
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'], projectionMessageId: $ids['projection'], entityId: $snapshot->workId->value,
            entitySeq: $expectedTransitionSeq + 1, previousState: WorkState::Blocked->value, newState: WorkState::Ready->value,
            reasonCode: $snapshot->handler->stage->value.'_policy_reviewed', actor: ActorKind::Operator, generation: $work->int('generation'),
            actorId: $actorId, details: ['reason' => $reason],
        ));
        $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($snapshot->handler->stage));

        return new WorkMutationResult(WorkMutationStatus::Applied);
    }

    /**
     * Hard cancel: generation+1, token/lease/claim/due/provider_recovery_due_at/checkpoint очищены,
     * active attempt закрыт, вся group освобождена, transition+projection+feed wake. Уже claimed
     * provider send не отзывается; ещё не claimed send authorization инвалидируется resolver-ом.
     *
     * @param  array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid}  $ids
     */
    public function cancelWork(
        AuthoritySnapshot $snapshot,
        string $reason,
        ?int $expectedTransitionSeq,
        ?int $actorId,
        ProviderRecoveryResolver $provider,
        array $ids,
        ?ProviderRecoveryPlan $finding = null,
    ): WorkMutationResult|PrefixFailure {
        CallerTransaction::require('Work cancel');
        $reason = self::reason($reason);
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
        if ($prefix === PrefixFailure::WorkMissing) {
            return WorkMutationResult::refused(WorkMutationStatus::NotFound);
        }
        if ($prefix instanceof PrefixFailure) {
            return $prefix;
        }
        $refused = $this->validateCancelPreconditions($snapshot, $prefix, $expectedTransitionSeq);
        if ($refused !== null) {
            return $refused;
        }

        $pinnedPlan = $this->works->lockedCheckpoint($prefix->work)?->providerRecoveryPlan;
        $hadActiveLinkage = $pinnedPlan instanceof ProviderRecoveryPlan
            && $this->hasActiveProviderRequest($snapshot->workId, $pinnedPlan->physicalCallId);

        $this->applyCancelUpdate($snapshot, $prefix, WorkState::from($prefix->work->string('state')), $reason, $actorId, $ids, false);

        $provider->revokeUnclaimedLocked($snapshot->workId, $finding);

        if ($hadActiveLinkage && ! $this->hasActiveProviderRequest($snapshot->workId, $pinnedPlan->physicalCallId)) {
            DB::update(
                'UPDATE prc_process_work
                 SET checkpoint = NULL,
                     checkpoint_schema_version = NULL,
                     checkpoint_seq = checkpoint_seq + 1
                 WHERE id = ? AND checkpoint IS NOT NULL',
                [$snapshot->workId->value->value],
            );
        }

        return new WorkMutationResult(WorkMutationStatus::Applied);
    }

    private function hasActiveProviderRequest(WorkId $workId, ?ProcessUuid $physicalCall = null): bool
    {
        $active = DB::table('prc_analysis_llm_requests')
            ->where('work_id', $workId->value->value)
            ->where('recovery_active', true);
        if ($physicalCall !== null) {
            $active->where('physical_call_id', $physicalCall->value);
        }

        return $active->exists();
    }

    private function validateCancelPreconditions(
        AuthoritySnapshot $snapshot,
        LockedPrefix $prefix,
        ?int $expectedTransitionSeq,
    ): ?WorkMutationResult {
        $work = $prefix->work;
        $state = WorkState::from($work->string('state'));
        if (in_array($state, [WorkState::Succeeded, WorkState::FailedItem, WorkState::Cancelled, WorkState::Superseded], true)) {
            return WorkMutationResult::refused(WorkMutationStatus::Terminal);
        }
        if ($expectedTransitionSeq !== null && $work->int('transition_seq') !== $expectedTransitionSeq) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }
        if (in_array($state, [WorkState::Admitted, WorkState::Running], true)) {
            if (! $this->authority->exactMembership($snapshot, $prefix, $state->value)) {
                throw new \LogicException('Cancel requires the exact active admission group.');
            }
            if ($state === WorkState::Running) {
                $attempt = LedgerRow::one('SELECT id FROM prc_process_attempts WHERE work_id = ? AND generation = ? AND finished_at IS NULL', [$snapshot->workId->value->value, $work->int('generation')]);
                if ($attempt === null || $prefix->group?->nullableString('attempt_id') !== $attempt->string('id')) {
                    throw new \LogicException('Cancel requires the active group to belong to the current attempt.');
                }
            }
        } elseif ($prefix->group !== null) {
            throw new \LogicException('Non-admitted work cannot own an active admission group.');
        }

        return null;
    }

    /**
     * @param  array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid}  $ids
     */
    private function applyCancelUpdate(
        AuthoritySnapshot $snapshot,
        LockedPrefix $prefix,
        WorkState $state,
        string $reason,
        ?int $actorId,
        array $ids,
        bool $clearPinnedPlan = false,
    ): void {
        $work = $prefix->work;
        $generation = $work->int('generation');
        // Любая pinned operation остаётся durable до settlement, включая cancel живого send:
        // claimed call может получить receipt уже после отзыва worker или его падения.
        // Работа уходит из running/blocked selectors, но остаётся в cancelled-provider recovery
        // пока settlement (например, BilledError) не потребил активную связку.
        $plan = $this->works->lockedCheckpoint($work)?->providerRecoveryPlan;
        $keepPlan = $plan instanceof ProviderRecoveryPlan && ! $clearPinnedPlan;
        $workBlocked = WorkState::Blocked->value;
        $workRunning = WorkState::Running->value;
        $workAdmitted = WorkState::Admitted->value;
        $workDeferred = WorkState::Deferred->value;
        $workReady = WorkState::Ready->value;
        $workCancelled = WorkState::Cancelled->value;
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '{$workCancelled}', reason_code = '{$workCancelled}', generation = generation + 1, owner_token = NULL, lease_until = NULL,
                 dispatch_claim_until = NULL, due_at = NULL, provider_recovery_due_at = NULL,
                 quarantine_tier = NULL, quarantined_at = NULL,
                 checkpoint = CASE WHEN ?::boolean THEN checkpoint ELSE NULL END,
                 checkpoint_schema_version = CASE WHEN ?::boolean THEN checkpoint_schema_version ELSE NULL END,
                 checkpoint_seq = CASE WHEN ?::boolean OR checkpoint IS NULL THEN checkpoint_seq ELSE checkpoint_seq + 1 END,
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND generation = ? AND state IN ('{$workReady}', '{$workDeferred}', '{$workAdmitted}', '{$workRunning}', '{$workBlocked}')
             RETURNING generation, transition_seq",
            [$keepPlan, $keepPlan, $keepPlan, $snapshot->workId->value->value, $generation],
        ) ?? throw new \LogicException('Cancel fence did not match the locked work.');
        if ($state === WorkState::Running) {
            $closed = DB::update(
                "UPDATE prc_process_attempts SET finished_at = clock_timestamp(), terminal_kind = '".AttemptTerminalKind::Cancelled->value."'
                 WHERE work_id = ? AND generation = ? AND finished_at IS NULL",
                [$snapshot->workId->value->value, $generation],
            );
            if ($closed !== 1) {
                throw new \LogicException('Running cancel must close exactly the current attempt.');
            }
        }
        if ($prefix->group !== null) {
            $this->works->releaseGroupLocked($prefix->group, count($prefix->members), 'cancelled');
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: $state->value,
            newState: WorkState::Cancelled->value,
            reasonCode: 'cancelled',
            actor: $actorId === null ? ActorKind::System : ActorKind::Operator,
            generation: $row->int('generation'),
            actorId: $actorId,
            details: ['reason' => $reason],
        ));
        // Cancelled work без successor освобождает свой intent: очередь subject/stage не зависает.
        if (($intentId = $work->nullableString('intent_id')) !== null) {
            $this->intents->releaseLocked($intentId);
        }
        $parentLaneKey = $this->policy->parentLane($snapshot->handler->stage);
        $this->outbox->enqueueFeederWake($ids['feed'], $parentLaneKey);
        if ($state === WorkState::Running) {
            $this->outbox->wakeAdmittedForLane($prefix->lane($parentLaneKey)->id);
        }
    }

    /**
     * CancelRun: run row FOR UPDATE с expected transition_seq. cancel_requested_at, collecting →
     * incomplete(reason=cancelled), discovery_closed_at и audit event атомарны. Shared work других
     * runs не отменяется: он может завершиться и сохранить provenance этого run.
     *
     * @param  array{event: ProcessUuid, projection: ProcessUuid}  $ids  event, projection
     */
    public function cancelRun(ProcessUuid $runId, string $reason, ?int $expectedTransitionSeq, ?int $actorId, array $ids): WorkMutationResult
    {
        CallerTransaction::require('Run cancel');
        $reason = self::reason($reason);
        $run = LedgerRow::one(
            'SELECT discovery_outcome, transition_seq, cancel_requested_at IS NOT NULL AS cancelled FROM prc_process_runs WHERE id = ? FOR UPDATE',
            [$runId->value],
        );
        if ($run === null) {
            return WorkMutationResult::refused(WorkMutationStatus::NotFound);
        }
        if ($run->bool('cancelled')) {
            return WorkMutationResult::refused(WorkMutationStatus::Terminal);
        }
        if ($expectedTransitionSeq !== null && $run->int('transition_seq') !== $expectedTransitionSeq) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $discoveryIncomplete = DiscoveryOutcome::Incomplete->value;
        $row = LedgerRow::one(
            "UPDATE prc_process_runs
             SET cancel_requested_at = clock_timestamp(),
                 discovery_outcome = CASE WHEN discovery_outcome = '{$discoveryCollecting}' THEN '{$discoveryIncomplete}' ELSE discovery_outcome END,
                 discovery_closed_at = COALESCE(discovery_closed_at, clock_timestamp()),
                 discovery_reason_code = CASE WHEN discovery_outcome = '{$discoveryCollecting}' THEN 'cancelled' ELSE discovery_reason_code END,
                 transition_seq = transition_seq + 1
             WHERE id = ? AND cancel_requested_at IS NULL
             RETURNING discovery_outcome, transition_seq",
            [$runId->value],
        ) ?? throw new \LogicException('Run cancel fence did not match the locked run.');
        $this->transitions->recordRun(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $runId,
            entitySeq: $row->int('transition_seq'),
            previousState: $run->string('discovery_outcome'),
            newState: $row->string('discovery_outcome'),
            reasonCode: 'cancelled',
            actor: $actorId === null ? ActorKind::System : ActorKind::Operator,
            actorId: $actorId,
            details: ['reason' => $reason],
        ));

        return new WorkMutationResult(WorkMutationStatus::Applied);
    }

    /**
     * Заблокированная работа переходит в superseded, failed_item сохраняет состояние.
     * Обе получают один переход manual_retry. Преемник получает новый intent, свежие
     * бюджеты и required-связи запусков. Повтор той же команды возвращает Duplicate.
     *
     * @param  array{intent: ProcessUuid, feed: ProcessUuid, work: ProcessUuid, work_event: ProcessUuid, work_projection: ProcessUuid, event: ProcessUuid, projection: ProcessUuid}  $ids
     */
    public function retryFaulted(
        AuthoritySnapshot $snapshot,
        int $expectedTransitionSeq,
        ProcessUuid $commandId,
        string $reason,
        ?int $actorId,
        array $ids,
        ManualRetryKind $kind,
    ): WorkMutationResult|PrefixFailure {
        CallerTransaction::require('Manual work retry');
        $reason = self::reason($reason);
        // intent_key уникален во всех полосах. Один UUID команды на двух разных работах
        // должен дать VersionConflict даже при одновременной отправке.
        $intentKey = ContentHash::of('manual-retry:v1:'.$commandId->value);
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$intentKey->hex]);
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
        if ($prefix === PrefixFailure::WorkMissing) {
            return WorkMutationResult::refused(WorkMutationStatus::NotFound);
        }
        if ($prefix instanceof PrefixFailure) {
            return $prefix;
        }
        if (($existingResult = $this->findExistingManualRetry($intentKey, $snapshot->workId)) !== null) {
            return $existingResult;
        }
        if (($refused = $this->validateRetryEligibility($snapshot, $prefix, $expectedTransitionSeq, $kind)) !== null) {
            return $refused;
        }

        $newIntent = $ids['intent'];
        $this->replaceIntentForRetry($snapshot, $prefix, $intentKey, $newIntent);
        $successor = $this->storeManualRetry($snapshot, $prefix->work, $commandId, $newIntent, $reason, $actorId, $ids, $kind);
        $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($snapshot->handler->stage));

        return new WorkMutationResult(WorkMutationStatus::Applied, $successor);
    }

    private function findExistingManualRetry(ContentHash $intentKey, WorkId $workId): ?WorkMutationResult
    {
        // При смене head один detail intent может иметь несколько работ. Команда
        // возвращает исходного преемника, указанного в событии manual_retry.
        $existing = LedgerRow::one(
            "SELECT w.id AS work_id, w.work_identity->'manual_retry'->>'retry_of_work_id' AS retry_of_work_id
             FROM prc_operation_intents i
             LEFT JOIN prc_process_work w ON w.intent_id = i.id AND w.work_identity->'manual_retry'->>'intent_id' = i.id::text
             WHERE i.intent_key = decode(?, 'hex')",
            [$intentKey->hex],
        );
        if ($existing === null) {
            return null;
        }
        if ($existing->nullableString('retry_of_work_id') !== $workId->value->value) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }

        return new WorkMutationResult(WorkMutationStatus::Duplicate, new WorkId(new ProcessUuid($existing->string('work_id'))));
    }

    private function validateRetryEligibility(
        AuthoritySnapshot $snapshot,
        LockedPrefix $prefix,
        int $expectedTransitionSeq,
        ManualRetryKind $kind,
    ): ?WorkMutationResult {
        $work = $prefix->work;
        if ($work->int('transition_seq') !== $expectedTransitionSeq) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }
        $state = WorkState::from($work->string('state'));
        $eligible = match ($kind) {
            ManualRetryKind::HandlerFault => $state === WorkState::Blocked
                && $work->nullableString('reason_code') === BlockedReason::HandlerFaultLimit->value,
            ManualRetryKind::Quarantine => $state === WorkState::Blocked && $work->nullableString('quarantine_tier') !== null,
            ManualRetryKind::FailedItem => $state === WorkState::FailedItem
                && FailedItemRetryQuery::unretried()->where('w.id', $snapshot->workId->value->value)->exists(),
        };
        if (! $eligible) {
            return WorkMutationResult::refused(WorkMutationStatus::NotEligible);
        }
        if ($prefix->group !== null) {
            throw new \LogicException('Fault-limited work cannot retain an active admission group.');
        }
        if (($kind !== ManualRetryKind::FailedItem && ! $prefix->intentActive)
            || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            return WorkMutationResult::refused(WorkMutationStatus::VersionConflict);
        }
        $envelope = $this->works->lockedCheckpoint($work);
        if ($envelope?->providerRecoveryPlan instanceof ProviderRecoveryPlan || $this->hasActiveProviderRequest($snapshot->workId)) {
            return WorkMutationResult::refused(WorkMutationStatus::ProviderUnresolved);
        }

        return null;
    }

    private function replaceIntentForRetry(
        AuthoritySnapshot $snapshot,
        LockedPrefix $prefix,
        ContentHash $intentKey,
        ProcessUuid $newIntent,
    ): void {
        $input = $snapshot->input;
        $stage = $snapshot->handler->stage;
        $owner = $this->resolver->ownerSubject($stage, $prefix->subjects, $input);
        $subject = $owner->subject;
        // Authority прежнего intent — колонка work, а при её отсутствии identity внутри immutable input.
        $oldIntentId = $prefix->work->nullableString('intent_id')
            ?? match (true) {
                $input instanceof DetailInput => $input->intentId->value,
                $input instanceof DownloadInput => $input->acquisitionIntentId->value,
                default => null,
            };
        $oldIntent = $oldIntentId === null ? null : LedgerRow::one(
            "SELECT encode(semantic_policy_hash, 'hex') AS semantic, encode(access_policy_hash, 'hex') AS access, cycle_seq, expected_head_generation
             FROM prc_operation_intents WHERE id = ?",
            [$oldIntentId],
        );
        if ($oldIntentId !== null) {
            DB::update("UPDATE prc_operation_intents SET state = '".IntentState::Terminal->value."' WHERE id = ? AND state = '".IntentState::Active->value."'", [$oldIntentId]);
        }
        // Without an existing intent, the entire unchanged typed input is the conservative policy identity.
        $semantic = new ContentHash($oldIntent?->string('semantic') ?? $snapshot->inputHash->hex);
        $access = new ContentHash($oldIntent?->string('access') ?? $snapshot->inputHash->hex);
        $this->works->storeIntent(
            id: $newIntent,
            intentKey: $intentKey,
            stage: $stage,
            subject: $subject,
            semanticPolicyHash: $semantic,
            accessPolicyHash: $access,
            cycleSeq: ($oldIntent?->int('cycle_seq') ?? 0) + 1,
            expectedHeadGeneration: $owner->headGeneration,
            // Один active intent на subject/stage: если очередь уже продвинута, retry ждёт в pending.
            state: $this->intents->admissionState($stage->value, $subject->kind->value, is_int($subject->id) ? (string) $subject->id : $subject->id->value),
        );
        if ($input instanceof DetailInput) {
            // Synthetic execution-layer fixtures may retry DetailInput without acquisition snapshots.
            $detailRequest = $this->details->findRequest($input->procurementId, $input->intentId);
            if ($detailRequest !== null) {
                $this->details->saveRequest($input->procurementId, $owner->headGeneration, $newIntent, $detailRequest);
            }
        }
    }

    /**
     * @param  array{event: ProcessUuid, projection: ProcessUuid, work: ProcessUuid, work_event: ProcessUuid, work_projection: ProcessUuid}  $ids
     */
    private function storeManualRetry(
        AuthoritySnapshot $snapshot,
        LedgerRow $work,
        ProcessUuid $commandId,
        ProcessUuid $newIntent,
        string $reason,
        ?int $actorId,
        array $ids,
        ManualRetryKind $kind,
    ): WorkId {
        $failedItem = $kind === ManualRetryKind::FailedItem;
        $generation = $work->int('generation');
        $blockedHandlerFaultLimit = BlockedReason::HandlerFaultLimit->value;
        $workBlocked = WorkState::Blocked->value;
        $workSuperseded = WorkState::Superseded->value;
        $row = $failedItem ? LedgerRow::one(
            "UPDATE prc_process_work SET transition_seq=transition_seq+1, updated_at=clock_timestamp(), quarantine_tier=NULL, quarantined_at=NULL
             WHERE id=? AND generation=? AND state='".WorkState::FailedItem->value."' RETURNING generation,transition_seq",
            [$snapshot->workId->value->value, $generation],
        ) : LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '{$workSuperseded}', reason_code = 'manual_retry', generation = generation + 1, owner_token = NULL, lease_until = NULL,
                 dispatch_claim_until = NULL, due_at = NULL, provider_recovery_due_at = NULL,
                 quarantine_tier = NULL, quarantined_at = NULL,
                 checkpoint = NULL, checkpoint_schema_version = NULL, transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND generation = ? AND state = '{$workBlocked}' AND (reason_code = '{$blockedHandlerFaultLimit}' OR quarantine_tier IS NOT NULL)
             RETURNING generation, transition_seq",
            [$snapshot->workId->value->value, $generation],
        );
        $row ??= throw new \LogicException('Manual retry fence did not match the locked work.');
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: $failedItem ? WorkState::FailedItem->value : WorkState::Blocked->value,
            newState: $failedItem ? WorkState::FailedItem->value : WorkState::Superseded->value,
            reasonCode: 'manual_retry',
            actor: ActorKind::Operator,
            generation: $row->int('generation'),
            actorId: $actorId,
            details: ['reason' => $reason, 'command_id' => $commandId->value, 'successor_work_id' => $ids['work']->value],
        ));

        $successor = new WorkId($ids['work']);
        $originRun = $work->nullableString('origin_run_id');
        $this->works->storeWork(new StoreWorkData(
            id: $successor,
            input: $snapshot->input,
            inputRevision: $snapshot->inputRevision,
            intentId: $newIntent,
            cohortKey: $work->string('cohort_key'),
            platformId: $work->nullableInt('platform_id'),
            originRunId: $originRun === null ? null : new ProcessUuid($originRun),
            priority: $work->int('priority'),
            eventId: $ids['work_event'],
            projectionMessageId: $ids['work_projection'],
            identity: new WorkIdentity($snapshot->input, $newIntent, $snapshot->workId),
        ));
        $this->works->carryRunLinks($snapshot->workId, $successor);

        return $successor;
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::REASON_LIMIT || str_contains($reason, "\0")) {
            throw new \InvalidArgumentException('Control action requires a short nonempty reason.');
        }

        return SecretRedactor::text($reason);
    }
}
