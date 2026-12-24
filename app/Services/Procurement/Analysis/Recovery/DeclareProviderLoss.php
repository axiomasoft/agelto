<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Process\Core\RecoveryNamespace;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\ProviderOperationPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryState;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\SecretRedactor;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Operator-only decision. Never called by the automatic recovery loop. */
final readonly class DeclareProviderLoss
{
    public function __construct(
        private AuthorityRepository $authority,
        private SubjectLockResolver $subjects,
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private WorkStoreRepository $works,
        private ProviderRecoverySchedule $schedule,
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private ProcessPolicy $policy,
        private ProcessTransaction $transactions,
    ) {}

    public function execute(
        User $actor,
        WorkId $work,
        ProcessUuid $physical,
        int $expectedTransitionSeq,
        ProcessUuid $command,
        string $reason,
        bool $authorizeLogicalRetry = false,
    ): void {
        if (! $actor->hasPermission(ProcessControlPermission::CancelWork)
            || ($authorizeLogicalRetry && ! $actor->hasPermission(ProcessControlPermission::RetryHandlerFault))) {
            throw new AuthorizationException('Provider loss decision denied.');
        }
        $reason = SecretRedactor::text(trim($reason));
        if ($reason === '' || mb_strlen($reason) > 200 || str_contains($reason, "\0")) {
            throw new \InvalidArgumentException('A short reason is required.');
        }

        $snapshot = $this->authority->readRecoverySnapshot($work, false);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw new OperationDenied('provider_owner_missing');
        }
        $actorId = $actor->id;
        $intent = $authorizeLogicalRetry ? ProcessUuid::derived('provider-retry:'.$physical->value.':'.$command->value)->value : null;
        $decision = ['command' => $command->value, 'actor' => $actorId, 'reason' => $reason,
            'transition_seq' => $expectedTransitionSeq, 'retry_intent' => $intent];
        if ($this->alreadyApplied($work, $physical, $decision)) {
            return;
        }
        if ($this->mapping->active($work)?->physicalCallId !== $physical->value) {
            throw new OperationDenied(OperationDenialCode::ProviderLinkageChanged->value);
        }
        $expected = $this->requests->get($physical->value);
        // Includes an orphan upload even when the receipt reference has not been committed.
        if ($this->receipts->inspect($expected) !== null) {
            throw new OperationDenied('provider_receipt_available');
        }

        $projection = ProcessUuid::random();
        $feed = ProcessUuid::random();
        $this->transactions->run(function () use ($snapshot, $work, $physical, $expected, $expectedTransitionSeq,
            $command, $actorId, $decision, $intent, $reason, $projection, $feed): void {
            $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false);
            if (! $prefix instanceof LockedPrefix) {
                throw new OperationDenied(OperationDenialCode::ProviderOwnerChanged->value);
            }
            if ($this->alreadyApplied($work, $physical, $decision)) {
                return;
            }
            $row = $prefix->work;
            if ($row->int('transition_seq') !== $expectedTransitionSeq || $row->string('state') !== WorkState::Blocked->value
                || $row->nullableString('reason_code') !== BlockedReason::ProviderResultUnknown->value
                || $prefix->group !== null || $prefix->members !== [] || ! $prefix->intentActive
                || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)
                || ! $this->mapping->current($physical->value)) {
                throw new OperationDenied(OperationDenialCode::ProviderOwnerChanged->value);
            }
            if ($intent !== null && (! $prefix->controlsEnabled || ! $prefix->handlerHealthy)) {
                throw new OperationDenied('provider_retry_paused');
            }
            if ($intent !== null && $snapshot->handler->stage === StageCode::Screening
                && LedgerRow::one("SELECT 1 FROM prc_work_runtime_states WHERE work_id=? AND namespace='".RecoveryNamespace::ProviderRecovery->value."'
                    AND payload->>'retry_intent' IS NOT NULL", [$work->value->value]) !== null) {
                throw new OperationDenied('screening_retry_exhausted');
            }
            $plan = $this->works->lockedCheckpoint($row)?->providerRecoveryPlan;
            $call = $this->requests->lock($expected);
            if (! $plan instanceof ProviderRecoveryPlan || $plan->mode !== ProviderRecoveryMode::BlockedUnknown
                || $plan->purpose !== ProviderOperationPurpose::Generation || $call->purpose !== OperationPurpose::Generate
                || $plan->physicalCallId != $physical || $plan->receipt !== null || $plan->expectedInputHash != $snapshot->inputHash
                || $plan->recipeHash->hex !== $call->recipeHash || $plan->requestEpoch !== $call->authorization->requestEpoch
                || $plan->logicalRequestId->value !== $call->authorization->logicalRequestId) {
                throw new OperationDenied(OperationDenialCode::ProviderLinkageChanged->value);
            }
            $evidence = $this->schedule->evidence($work, $plan);
            if ($evidence === null || $evidence->int('age') < 86400 || $evidence->int('stable') < 3) {
                throw new OperationDenied('provider_loss_unconfirmed');
            }
            $this->requests->abandon($call, 'user:'.$actorId, $reason);
            $this->mapping->consumeLocked($work, $physical->value);
            $this->works->clearSettledProviderOperationLocked($work, $row, $physical);
            $changed = DB::update(<<<'SQL'
                UPDATE prc_work_runtime_states SET payload=payload || ?::jsonb, updated_at=clock_timestamp()
                WHERE work_id=? AND namespace='provider_recovery' AND state_key=? AND payload->>'mode'='cold'
                SQL, [json_encode([...$decision, 'mode' => ProviderRecoveryState::Lost->value, 'receipt_id' => $call->receiptId], JSON_THROW_ON_ERROR),
                $work->value->value, $physical->value]);
            if ($changed !== 1) {
                throw new OperationDenied('provider_loss_unconfirmed');
            }
            $next = $intent === null ? WorkState::Cancelled->value : WorkState::Ready->value;
            $updated = LedgerRow::one(<<<'SQL'
                UPDATE prc_process_work SET state=?,reason_code=?,provider_recovery_due_at=NULL,
                    generation=generation+1,transition_seq=transition_seq+1,updated_at=clock_timestamp()
                WHERE id=? AND transition_seq=? AND state='blocked' AND reason_code='provider_result_unknown'
                RETURNING generation,transition_seq
                SQL, [$next, $intent === null ? WorkState::Cancelled->value : null, $work->value->value, $expectedTransitionSeq])
                ?? throw new OperationDenied(OperationDenialCode::ProviderOwnerChanged->value);
            $this->transitions->recordWork(new TransitionData(
                eventId: $command, projectionMessageId: $projection, entityId: $work->value,
                entitySeq: $updated->int('transition_seq'), previousState: WorkState::Blocked->value, newState: $next,
                reasonCode: $intent === null ? 'provider_result_lost' : 'provider_logical_retry',
                actor: ActorKind::Operator, generation: $updated->int('generation'), actorId: $actorId,
                details: ['reason' => $reason, 'physical_call_id' => $physical->value, 'receipt_id' => $call->receiptId,
                    'logical_request_id' => $plan->logicalRequestId->value, 'retry_intent' => $intent ?? 'none'],
            ));
            $this->outbox->enqueueFeederWake($feed, $this->policy->parentLane($snapshot->handler->stage));
        });
    }

    /** @param array<string,int|string|null> $decision */
    private function alreadyApplied(WorkId $work, ProcessUuid $physical, array $decision): bool
    {
        $recoveryLost = ProviderRecoveryState::Lost->value;
        $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;

        return LedgerRow::one(<<<SQL
            SELECT 1 FROM prc_work_runtime_states WHERE work_id=? AND namespace='{$recoveryNamespace}'
                AND state_key=? AND payload->>'mode'='{$recoveryLost}' AND payload @> ?::jsonb
            SQL, [$work->value->value, $physical->value, json_encode($decision, JSON_THROW_ON_ERROR)]) !== null;
    }
}
