<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\AsyncPollError;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Outcomes\AttemptTerminalKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\ClaimStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Enums\Procurement\Process\Outcomes\RecoveryOutcome;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Diagnostics\AttemptFailureRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Contracts\ProviderRecoveryPolicy;
use App\Services\Procurement\Process\Contracts\ProviderRecoveryResolver;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Support\Facades\DB;

/**
 * Candidate selectors и locked recovery transitions RecoveryReconciler.
 */
final readonly class RecoveryRepository
{
    private const int PROVIDER_RECOVERY_SECONDS = 30;

    /**
     * `prc_process_work_provider_recovery_due_check` requires a non-null due timestamp
     * whenever state='blocked' AND reason_code='provider_result_unknown'; defer 24h to stop 30s wake loops.
     */
    private const int EXPIRED_PROVIDER_RECOVERY_SECONDS = 86_400;

    private const int FAULT_WINDOW_MINUTES = 5;

    private const int FAULT_HOLD_DISTINCT_INPUTS = 3;

    private const int MAX_INFRASTRUCTURE_INTERRUPTIONS = 5;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkStoreRepository $works,
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private IncidentRepository $incidents,
        private SubjectLockResolver $resolver,
        private StageRegistry $registry,
        private ProcessPolicy $policy,
        private ?RecoveryQueryRepository $queries = null,
    ) {}

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function expiredRunning(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->expiredRunning($limit, $cursor);
    }

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function admittedCandidates(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->admittedCandidates($limit, $cursor);
    }

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function releasableBlocked(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->releasableBlocked($limit, $cursor);
    }

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function cancelledProvider(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->cancelledProvider($limit, $cursor);
    }

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function blockedProvider(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->blockedProvider($limit, $cursor);
    }

    /**
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<array{attempt_id: string, work_id: string, handler_version: string, signature: string, finished_at: string, stage: StageCode}>
     */
    public function uncheckedFaults(int $limit, ?array &$cursor = null): array
    {
        return $this->queries()->uncheckedFaults($limit, $cursor);
    }

    /** @return array{plan: ProviderRecoveryPlan|null, seq: int}|null */
    public function pinnedPlan(WorkId|LedgerRow $work): ?array
    {
        return $this->queries()->pinnedPlan($work);
    }

    /** @param array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid, incident?: ProcessUuid, incident_event?: ProcessUuid, incident_projection?: ProcessUuid} $ids */
    public function recoverRunning(AuthoritySnapshot $snapshot, ?ProviderRecoveryPlan $finding, int $pinnedSeq, ProviderRecoveryResolver $resolver, array $ids): RecoveryOutcome
    {
        CallerTransaction::require('Expired running recovery');
        $prefix = $this->lock($snapshot);
        if ($prefix instanceof RecoveryOutcome) {
            return $prefix;
        }
        $work = $prefix->work;
        if ($work->string('state') !== WorkState::Running->value || ! $work->bool('lease_expired') || $work->int('checkpoint_seq') !== $pinnedSeq) {
            return RecoveryOutcome::Skipped;
        }
        $generation = $work->int('generation');
        $attempt = $this->queries()->runningAttempt($snapshot->workId, $generation);
        $group = $prefix->group;
        if ($group === null || $attempt === null || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
            || $group->nullableString('attempt_id') !== $attempt->string('id')) {
            return RecoveryOutcome::Corrupt;
        }
        if ($attempt->string('handler_version') !== $snapshot->handler->handlerVersion) {
            return RecoveryOutcome::Reload;
        }
        $hasProviderPlan = ($this->pinnedPlan($work)['plan'] ?? null) instanceof ProviderRecoveryPlan;
        $current = $finding !== null || $hasProviderPlan ? $this->works->lockedCheckpoint($work) : null;
        $pinned = $current?->providerRecoveryPlan;
        if ($pinned instanceof ProviderRecoveryPlan && $finding !== null && ! RecoveryQueryRepository::sameOperation($pinned, $finding)) {
            throw new \LogicException('Provider recovery finding does not match the pinned operation.');
        }
        $missingResolution = $pinned instanceof ProviderRecoveryPlan && $finding === null;
        $plan = $finding ?? ($pinned instanceof ProviderRecoveryPlan ? $pinned : null);
        $stage = $snapshot->handler->stage;
        $parentLaneKey = $this->policy->parentLane($stage);
        $isSuperseded = ($plan !== null && $plan->expectedInputHash->hex !== $snapshot->inputHash->hex)
            || ! $prefix->intentActive
            || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects);
        if ($isSuperseded) {
            $this->works->supersedeLocked($snapshot, $prefix, $ids['event'], $ids['projection'], ActorKind::Reconciler);
            $resolver->revokeUnclaimedLocked($snapshot->workId, $finding);
            $this->settle($resolver, $finding);
            if ($pinned instanceof ProviderRecoveryPlan && $finding !== null && $finding->mode !== ProviderRecoveryMode::ResumeAsyncOperation) {
                $this->clearTerminalProviderCheckpoint($snapshot->workId, WorkState::Superseded->value, $work->int('checkpoint_seq'));
            }
            $this->outbox->enqueueFeederWake($ids['feed'], $parentLaneKey);
            $this->outbox->wakeAdmittedForLane($prefix->lane($parentLaneKey)->id);

            return RecoveryOutcome::Recovered;
        }
        if ($finding?->mode !== ProviderRecoveryMode::ResumeAsyncOperation) {
            $resolver->revokeUnclaimedLocked($snapshot->workId, $finding);
        }

        $terminal = $plan !== null && $resolver instanceof ProviderRecoveryPolicy ? $resolver->terminalReason($plan) : null;
        $unknown = $plan?->mode === ProviderRecoveryMode::BlockedUnknown && $terminal === null;
        $hold = $terminal ?? $this->queries()->holdReason($prefix);
        $nextInterruptions = $work->int('infrastructure_interruptions') + 1;
        $interruptionLimitReached = $nextInterruptions >= self::MAX_INFRASTRUCTURE_INTERRUPTIONS;
        if ($unknown) {
            [$state, $reason] = [WorkState::Blocked, BlockedReason::ProviderResultUnknown->value];
        } elseif ($missingResolution) {
            [$state, $reason] = [WorkState::Blocked, BlockedReason::PolicyReview->value];
        } elseif ($hold !== null) {
            [$state, $reason] = [WorkState::Blocked, $hold->value];
        } elseif ($interruptionLimitReached) {
            [$state, $reason] = [WorkState::Blocked, BlockedReason::HandlerFaultLimit->value];
        } else {
            [$state, $reason] = [WorkState::Ready, null];
        }
        $this->settle($resolver, $finding);
        $payload = $plan === null ? null : $this->queries()->envelope($snapshot, $current, $terminal !== null ? new NoProviderRecovery : $plan);
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET state = ?, reason_code = ?, generation = generation + 1, owner_token = NULL, lease_until = NULL,
                 dispatch_claim_until = NULL, due_at = NULL,
                 provider_recovery_due_at = CASE WHEN ?::int = 1 THEN clock_timestamp() + make_interval(secs => ?) ELSE NULL END,
                 checkpoint = CASE WHEN ?::int = 1 THEN ?::jsonb ELSE checkpoint END,
                 checkpoint_schema_version = CASE WHEN ?::int = 1 THEN ?::smallint ELSE checkpoint_schema_version END,
                 checkpoint_seq = checkpoint_seq + ?, infrastructure_interruptions = infrastructure_interruptions + 1,
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND generation = ? AND owner_token = ? AND state = '".WorkState::Running->value."' AND lease_until <= clock_timestamp()
             RETURNING generation, transition_seq",
            [
                $state->value, $reason, (int) $unknown, self::PROVIDER_RECOVERY_SECONDS,
                (int) ($payload !== null), $payload?->json, (int) ($payload !== null), $payload?->schemaVersion, (int) ($payload !== null),
                $snapshot->workId->value->value, $generation, $work->nullableString('owner_token'),
            ],
        ) ?? throw new \LogicException('Recovery fence did not match the locked expired work.');
        if (DB::update("UPDATE prc_process_attempts SET finished_at = clock_timestamp(), terminal_kind = '".AttemptTerminalKind::Interrupted->value."' WHERE id = ? AND finished_at IS NULL", [$attempt->string('id')]) !== 1) {
            throw new \LogicException('Recovery must close exactly the expired attempt.');
        }
        $details = AttemptFailureRepository::record($snapshot->workId->value->value, $attempt->string('id'),
            $state, $reason, $reason ?? DeferralReason::LeaseRecovery->value, $snapshot->input, $current?->stageProgress, interrupted: true);
        $this->works->releaseGroupLocked($group, count($prefix->members), DeferralReason::LeaseRecovery->value);
        if (! $unknown && ! $missingResolution && $hold === null && $interruptionLimitReached) {
            $this->incidents->open(
                fingerprint: ContentHash::of('infrastructure-interruption-limit:v1:'.$snapshot->workId->value->value),
                scopeKey: 'work:'.$snapshot->workId->value->value,
                kind: BlockedReason::HandlerFaultLimit->value,
                evidence: [
                    'work_id' => $snapshot->workId->value->value,
                    'stage' => $stage->value,
                    'infrastructure_interruptions' => $nextInterruptions,
                ],
                incidentId: $ids['incident'] ?? ProcessUuid::random(),
                eventId: $ids['incident_event'] ?? ProcessUuid::random(),
                projectionMessageId: $ids['incident_projection'] ?? ProcessUuid::random(),
            );
            ProcessLog::deliveryWarning('infrastructure_interruption_limit_reached', [
                'stage' => $stage->value,
                'work_id' => $snapshot->workId->value->value,
                'infrastructure_interruptions' => $nextInterruptions,
                'reason' => BlockedReason::HandlerFaultLimit->value,
            ]);
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: WorkState::Running->value,
            newState: $state->value,
            reasonCode: $reason ?? DeferralReason::LeaseRecovery->value,
            details: $details,
            actor: ActorKind::Reconciler,
            generation: $row->int('generation'),
        ));
        if ($state === WorkState::Ready) {
            $this->outbox->enqueueFeederWake($ids['feed'], $parentLaneKey);
        }
        $this->outbox->wakeAdmittedForLane($prefix->lane($parentLaneKey)->id);

        return RecoveryOutcome::Recovered;
    }

    /** @param array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid, wake: ProcessUuid} $ids */
    public function recoverAdmitted(AuthoritySnapshot $snapshot, array $ids): RecoveryOutcome
    {
        CallerTransaction::require('Admitted recovery');
        $prefix = $this->lock($snapshot);
        if ($prefix instanceof RecoveryOutcome) {
            return $prefix;
        }
        $work = $prefix->work;
        if ($work->string('state') !== WorkState::Admitted->value) {
            return RecoveryOutcome::Skipped;
        }
        $group = $prefix->group;
        if ($group === null || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Admitted->value)) {
            return RecoveryOutcome::Corrupt;
        }
        $stage = $snapshot->handler->stage;
        if (! $prefix->intentActive || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            $this->works->supersedeLocked($snapshot, $prefix, $ids['event'], $ids['projection'], ActorKind::Reconciler);
            $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($stage));

            return RecoveryOutcome::Recovered;
        }

        $dispatch = $work->int('dispatch_generation');
        $hold = $this->queries()->holdReason($prefix);
        if ($hold !== null) {
            $row = LedgerRow::one(
                "UPDATE prc_process_work SET state = '".WorkState::Blocked->value."', reason_code = ?, dispatch_claim_until = NULL,
                     transition_seq = transition_seq + 1, updated_at = clock_timestamp()
                 WHERE id = ? AND state = '".WorkState::Admitted->value."' AND dispatch_generation = ?
                 RETURNING transition_seq",
                [$hold->value, $snapshot->workId->value->value, $dispatch],
            ) ?? throw new \LogicException('Admitted release fence did not match the locked work.');
            $this->works->releaseGroupLocked($group, count($prefix->members), $hold->value);
            $this->transitions->recordWork(new TransitionData(
                eventId: $ids['event'],
                projectionMessageId: $ids['projection'],
                entityId: $snapshot->workId->value,
                entitySeq: $row->int('transition_seq'),
                previousState: WorkState::Admitted->value,
                newState: WorkState::Blocked->value,
                reasonCode: $hold->value,
                actor: ActorKind::Reconciler,
                generation: $work->int('generation'),
            ));

            return RecoveryOutcome::Recovered;
        }
        $claimVisibility = $this->policy->claimVisibilitySeconds($stage);
        $maxClaimWindow = $claimVisibility * 2;
        $groupDeadlineExpired = LedgerRow::one(
            "SELECT g.admitted_at + make_interval(secs => ?) <= clock_timestamp() AS expired
             FROM prc_admission_groups g
             WHERE g.id = ? AND g.state = '".AdmissionGroupState::Admitted->value."' AND g.dispatch_generation = ?",
            [$maxClaimWindow, $group->string('id'), $dispatch],
        )?->bool('expired') ?? false;
        if (! $work->bool('claim_expired') && ! $groupDeadlineExpired) {
            return RecoveryOutcome::Skipped;
        }

        $row = $groupDeadlineExpired ? null : LedgerRow::one(
            "UPDATE prc_process_work w
             SET dispatch_generation = w.dispatch_generation + 1,
                 dispatch_claim_until = LEAST(
                     clock_timestamp() + make_interval(secs => ?),
                     g.admitted_at + make_interval(secs => ?)
                 ),
                 transition_seq = w.transition_seq + 1, updated_at = clock_timestamp()
             FROM prc_admission_groups g
             WHERE w.id = ? AND w.state = '".WorkState::Admitted->value."' AND w.dispatch_generation = ? AND w.dispatch_claim_until <= clock_timestamp()
               AND g.id = ? AND g.state = '".AdmissionGroupState::Admitted->value."' AND g.dispatch_generation = ?
               AND g.admitted_at + make_interval(secs => ?) > clock_timestamp()
             RETURNING w.dispatch_generation, w.transition_seq",
            [$claimVisibility, $maxClaimWindow, $snapshot->workId->value->value, $dispatch, $group->string('id'), $dispatch, $maxClaimWindow],
        );
        if ($row === null) {
            $groupAdmitted = AdmissionGroupState::Admitted->value;
            $workAdmitted = WorkState::Admitted->value;
            $workReady = WorkState::Ready->value;
            $released = LedgerRow::one(
                "UPDATE prc_process_work w
                 SET state = '{$workReady}', reason_code = NULL, dispatch_claim_until = NULL,
                     transition_seq = w.transition_seq + 1, updated_at = clock_timestamp()
                 FROM prc_admission_groups g
                 WHERE w.id = ? AND w.state = '{$workAdmitted}' AND w.dispatch_generation = ?
                   AND g.id = ? AND g.state = '{$groupAdmitted}' AND g.dispatch_generation = ?
                   AND (w.dispatch_claim_until <= clock_timestamp() OR g.admitted_at + make_interval(secs => ?) <= clock_timestamp())
                 RETURNING w.transition_seq",
                [$snapshot->workId->value->value, $dispatch, $group->string('id'), $dispatch, $maxClaimWindow],
            ) ?? throw new \LogicException('Admitted deadline release fence did not match the locked work.');
            $this->works->releaseGroupLocked($group, count($prefix->members), ClaimStatus::ClaimExpired->value);
            $this->transitions->recordWork(new TransitionData(
                eventId: $ids['event'],
                projectionMessageId: $ids['projection'],
                entityId: $snapshot->workId->value,
                entitySeq: $released->int('transition_seq'),
                previousState: WorkState::Admitted->value,
                newState: WorkState::Ready->value,
                reasonCode: ClaimStatus::ClaimExpired->value,
                actor: ActorKind::Reconciler,
                generation: $work->int('generation'),
            ));
            $parentLaneKey = $this->policy->parentLane($stage);
            $this->outbox->enqueueFeederWake($ids['feed'], $parentLaneKey);
            $this->outbox->wakeAdmittedForLane($prefix->lane($parentLaneKey)->id);

            return RecoveryOutcome::Recovered;
        }
        if (DB::update(
            "UPDATE prc_admission_groups SET dispatch_generation = ?, version = version + 1
             WHERE id = ? AND state = '".AdmissionGroupState::Admitted->value."' AND dispatch_generation = ? AND version = ?",
            [$row->int('dispatch_generation'), $group->string('id'), $dispatch, $group->int('version')],
        ) !== 1) {
            throw new \LogicException('Redelivery must move the whole admission group to the new delivery generation.');
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: WorkState::Admitted->value,
            newState: WorkState::Admitted->value,
            reasonCode: 'claim_redelivery',
            actor: ActorKind::Reconciler,
            generation: $work->int('generation'),
        ));
        $this->outbox->enqueueWorkWake($ids['wake'], $snapshot->workId, new DeliveryGeneration($row->int('dispatch_generation')), $stage);

        return RecoveryOutcome::Recovered;
    }

    /** @param array{event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid} $ids */
    public function releaseBlocked(AuthoritySnapshot $snapshot, array $ids): RecoveryOutcome
    {
        CallerTransaction::require('Blocked release');
        $prefix = $this->lock($snapshot);
        if ($prefix instanceof RecoveryOutcome) {
            return $prefix;
        }
        $work = $prefix->work;
        $reason = $work->nullableString('reason_code');
        if ($work->string('state') !== WorkState::Blocked->value
            || ! in_array($reason, [BlockedReason::Paused->value, BlockedReason::HandlerHold->value], true)) {
            return RecoveryOutcome::Skipped;
        }
        if ($prefix->group !== null || $prefix->members !== []) {
            return RecoveryOutcome::Corrupt;
        }
        $stage = $snapshot->handler->stage;
        if (! $prefix->intentActive || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            $this->works->supersedeLocked($snapshot, $prefix, $ids['event'], $ids['projection'], ActorKind::Reconciler);
            $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($stage));

            return RecoveryOutcome::Recovered;
        }
        if ($this->queries()->holdReason($prefix) !== null || $this->queries()->blockedByUnavailableCatalogAccount($snapshot->workId)) {
            return RecoveryOutcome::Skipped;
        }
        $workReady = WorkState::Ready->value;
        $row = LedgerRow::one(
            "UPDATE prc_process_work SET state = '{$workReady}', reason_code = NULL, transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = '".WorkState::Blocked->value."' AND reason_code = ?
             RETURNING transition_seq",
            [$snapshot->workId->value->value, $reason],
        ) ?? throw new \LogicException('Blocked release fence did not match the locked work.');
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: WorkState::Blocked->value,
            newState: WorkState::Ready->value,
            reasonCode: 'control_released',
            actor: ActorKind::Reconciler,
            generation: $work->int('generation'),
        ));
        $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($stage));

        return RecoveryOutcome::Recovered;
    }

    /** @param array{incident: ProcessUuid, incident_event: ProcessUuid, incident_projection: ProcessUuid, event: ProcessUuid, projection: ProcessUuid, feed: ProcessUuid} $ids */
    public function recoverProvider(AuthoritySnapshot $snapshot, ?ProviderRecoveryPlan $finding, int $pinnedSeq, ProviderRecoveryResolver $resolver, array $ids): RecoveryOutcome
    {
        CallerTransaction::require('Blocked provider recovery');
        $prefix = $this->lock($snapshot);
        if ($prefix instanceof RecoveryOutcome) {
            return $prefix;
        }
        $work = $prefix->work;
        $state = $work->string('state');
        $unknown = $state === WorkState::Blocked->value && $work->nullableString('reason_code') === BlockedReason::ProviderResultUnknown->value;
        $terminal = $finding !== null && $resolver instanceof ProviderRecoveryPolicy ? $resolver->terminalReason($finding) : null;
        if (! $unknown) {
            if (in_array($state, [WorkState::Cancelled->value, WorkState::Superseded->value], true)) {
                return $this->recoverTerminalProvider($snapshot, $work, $finding, $terminal, $pinnedSeq, $resolver);
            }

            return RecoveryOutcome::Skipped;
        }
        if ($prefix->group !== null || $prefix->members !== []) {
            return RecoveryOutcome::Corrupt;
        }
        if (! $this->queries()->providerRecoveryDue($snapshot->workId) || $work->int('checkpoint_seq') !== $pinnedSeq) {
            return RecoveryOutcome::Skipped;
        }
        $current = $this->works->lockedCheckpoint($work);
        $pinned = $current?->providerRecoveryPlan;
        if (! $pinned instanceof ProviderRecoveryPlan || $pinned->mode !== ProviderRecoveryMode::BlockedUnknown) {
            $this->incidents->open(
                fingerprint: ContentHash::of('provider-unknown-linkage:v1:'.$snapshot->workId->value->value),
                scopeKey: 'work:'.$snapshot->workId->value->value,
                kind: 'provider_unknown_linkage_missing',
                evidence: ['work_id' => $snapshot->workId->value->value],
                incidentId: $ids['incident'], eventId: $ids['incident_event'], projectionMessageId: $ids['incident_projection'],
            );
            $this->rescheduleProvider($snapshot->workId);

            return RecoveryOutcome::Skipped;
        }
        if ($finding === null || ! $this->settleProviderFinding($pinned, $finding, $terminal, $resolver)) {
            $this->rescheduleProvider(
                $snapshot->workId,
                $finding?->recoveryExpired === true ? self::EXPIRED_PROVIDER_RECOVERY_SECONDS : self::PROVIDER_RECOVERY_SECONDS,
            );

            return RecoveryOutcome::Skipped;
        }

        $stage = $snapshot->handler->stage;
        if ($finding->expectedInputHash->hex !== $snapshot->inputHash->hex || ! $prefix->intentActive
            || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            $this->works->supersedeLocked($snapshot, $prefix, $ids['event'], $ids['projection'], ActorKind::Reconciler);
            if ($finding->mode !== ProviderRecoveryMode::ResumeAsyncOperation) {
                $this->clearTerminalProviderCheckpoint($snapshot->workId, WorkState::Superseded->value, $pinnedSeq);
            }
            $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($stage));

            return RecoveryOutcome::Recovered;
        }

        $hold = $terminal ?? $this->queries()->holdReason($prefix);
        $next = $hold === null ? WorkState::Ready : WorkState::Blocked;
        $payload = $this->queries()->envelope($snapshot, $current, $terminal !== null ? new NoProviderRecovery : $finding);
        $workBlocked = WorkState::Blocked->value;
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET state = ?, reason_code = ?, provider_recovery_due_at = NULL, checkpoint = ?::jsonb, checkpoint_schema_version = ?::smallint,
                 checkpoint_seq = checkpoint_seq + 1, transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = '{$workBlocked}' AND reason_code = '".BlockedReason::ProviderResultUnknown->value."' AND checkpoint_seq = ?
             RETURNING transition_seq",
            [$next->value, $hold?->value, $payload->json, $payload->schemaVersion, $snapshot->workId->value->value, $pinnedSeq],
        ) ?? throw new \LogicException('Provider recovery fence did not match the locked blocked work.');
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: WorkState::Blocked->value,
            newState: $next->value,
            reasonCode: $hold->value ?? 'provider_outcome_verified',
            actor: ActorKind::Reconciler,
            generation: $work->int('generation'),
        ));
        if ($next === WorkState::Ready) {
            $this->outbox->enqueueFeederWake($ids['feed'], $this->policy->parentLane($stage));
        }

        return RecoveryOutcome::Recovered;
    }

    private function recoverTerminalProvider(AuthoritySnapshot $snapshot, LedgerRow $work, ?ProviderRecoveryPlan $finding, ?BlockedReason $terminal, int $pinnedSeq, ProviderRecoveryResolver $resolver): RecoveryOutcome
    {
        $pinned = $this->works->lockedCheckpoint($work)?->providerRecoveryPlan;
        if (! $pinned instanceof ProviderRecoveryPlan || $work->int('checkpoint_seq') !== $pinnedSeq) {
            return RecoveryOutcome::Skipped;
        }
        $due = LedgerRow::one('SELECT updated_at <= clock_timestamp() AS due FROM prc_process_work WHERE id = ?', [$snapshot->workId->value->value]);
        if ($due !== null && ! $due->bool('due')) {
            return RecoveryOutcome::Skipped;
        }
        if ($finding === null || $finding->mode === ProviderRecoveryMode::ResumeAsyncOperation
            || ! $this->settleProviderFinding($pinned, $finding, $terminal, $resolver)) {
            if ($finding?->recoveryExpired === true) {
                DB::update(
                    'UPDATE prc_process_work SET updated_at = clock_timestamp() + make_interval(secs => ?) WHERE id = ? AND state = ?',
                    [self::EXPIRED_PROVIDER_RECOVERY_SECONDS, $snapshot->workId->value->value, $work->string('state')],
                );
                DB::update(
                    "UPDATE llm_async_operations SET last_error_code = '".AsyncPollError::RecoveryTtlExpired->value."', next_poll_at = clock_timestamp() + make_interval(secs => ?), updated_at = clock_timestamp() WHERE physical_call_id = ?",
                    [self::EXPIRED_PROVIDER_RECOVERY_SECONDS, $pinned->physicalCallId->value],
                );
            } else {
                DB::update(
                    'UPDATE prc_process_work SET updated_at = clock_timestamp() + make_interval(secs => ?) WHERE id = ? AND state = ?',
                    [self::PROVIDER_RECOVERY_SECONDS, $snapshot->workId->value->value, $work->string('state')],
                );
            }

            return RecoveryOutcome::Skipped;
        }
        $this->clearTerminalProviderCheckpoint($snapshot->workId, $work->string('state'), $pinnedSeq);

        return RecoveryOutcome::Recovered;
    }

    private function clearTerminalProviderCheckpoint(WorkId $workId, string $state, int $pinnedSeq): void
    {
        $updated = DB::update(
            'UPDATE prc_process_work
             SET checkpoint = NULL, checkpoint_schema_version = NULL, checkpoint_seq = checkpoint_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = ? AND checkpoint_seq = ?',
            [$workId->value->value, $state, $pinnedSeq],
        );
        if ($updated !== 1) {
            throw new \LogicException('Provider recovery fence did not match the locked terminal work.');
        }
    }

    /** Settles financial evidence even if the verified receipt leaves the work blocked. */
    private function settleProviderFinding(ProviderRecoveryPlan $pinned, ProviderRecoveryPlan $finding, ?BlockedReason $terminal, ProviderRecoveryResolver $resolver): bool
    {
        if (! RecoveryQueryRepository::sameOperation($pinned, $finding)) {
            return false;
        }
        $resolved = $finding->mode !== ProviderRecoveryMode::BlockedUnknown || $terminal !== null;
        if ($resolved || ($finding->receipt !== null && $resolver instanceof ProviderRecoveryPolicy)) {
            $resolver->settleLocked($finding);
        }

        return $resolved;
    }

    /**
     * @param  array{attempt_id: string, handler_version: string, signature: string, finished_at: string, stage: StageCode}  $candidate
     * @param  array{incident: ProcessUuid, incident_event: ProcessUuid, incident_projection: ProcessUuid}  $ids
     */
    public function detectFault(array $candidate, array $ids): bool
    {
        CallerTransaction::require('Handler fault detector');
        $stage = $candidate['stage'];
        $version = $candidate['handler_version'];
        $hold = $this->queries()->lockFaultAuthorities($stage, $version);
        if (DB::update('UPDATE prc_process_attempts SET fault_policy_checked_at = clock_timestamp() WHERE id = ? AND fault_policy_checked_at IS NULL', [$candidate['attempt_id']]) !== 1) {
            return false;
        }
        if ($hold->string('state') === HandlerEligibility::Held->value) {
            return true;
        }
        $inputs = $this->queries()->distinctFaultInputs($stage, $version, $candidate['signature'], $candidate['finished_at'], self::FAULT_WINDOW_MINUTES);
        if ($inputs < self::FAULT_HOLD_DISTINCT_INPUTS) {
            return true;
        }
        $incident = $this->incidents->open(
            fingerprint: ContentHash::of('handler-hold:v1:'.$stage->value.':'.$version),
            scopeKey: 'handler:'.$stage->value.':'.$version,
            kind: 'handler_hold',
            evidence: ['stage' => $stage->value, 'handler_version' => $version, 'distinct_inputs' => $inputs],
            incidentId: $ids['incident'], eventId: $ids['incident_event'], projectionMessageId: $ids['incident_projection'],
        );
        $handlerEligibilityHeld = HandlerEligibility::Held->value;
        DB::update(
            "UPDATE prc_process_handler_holds
             SET state = '{$handlerEligibilityHeld}', version = version + 1, fault_signature = decode(?, 'hex'), incident_id = ?, held_at = clock_timestamp()
             WHERE id = ? AND state = '".HandlerEligibility::Healthy->value."'",
            [$candidate['signature'], $incident->value, $hold->string('id')],
        );

        return true;
    }

    private function rescheduleProvider(WorkId $workId, int $seconds = self::PROVIDER_RECOVERY_SECONDS): void
    {
        CallerTransaction::require('Provider recovery reschedule');
        DB::update(
            "UPDATE prc_process_work SET provider_recovery_due_at = clock_timestamp() + make_interval(secs => ?), updated_at = clock_timestamp()
             WHERE id = ? AND state = '".WorkState::Blocked->value."' AND reason_code = '".BlockedReason::ProviderResultUnknown->value."'",
            [$seconds, $workId->value->value],
        );
    }

    private function lock(AuthoritySnapshot $snapshot): LockedPrefix|RecoveryOutcome
    {
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: true);
        if ($prefix === PrefixFailure::SnapshotChanged) {
            return RecoveryOutcome::Reload;
        }

        return $prefix instanceof PrefixFailure ? RecoveryOutcome::Skipped : $prefix;
    }

    private function settle(ProviderRecoveryResolver $resolver, ?ProviderRecoveryPlan $finding): void
    {
        if ($finding !== null && ($finding->mode !== ProviderRecoveryMode::BlockedUnknown
            || ($finding->receipt !== null && $resolver instanceof ProviderRecoveryPolicy))) {
            $resolver->settleLocked($finding);
        }
    }

    private function queries(): RecoveryQueryRepository
    {
        return $this->queries ?? new RecoveryQueryRepository($this->registry, $this->policy);
    }
}
