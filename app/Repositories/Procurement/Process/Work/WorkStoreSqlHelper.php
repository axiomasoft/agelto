<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Work;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\ProviderCheckpointSync;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Governance\WorkClaimIds;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ConsumesProviderOperation;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\CheckpointStatus;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Procurement\Process\AttemptCheckpointClosed;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Support\Facades\DB;

/**
 * SQL-хелперы WorkStoreRepository для provider checkpoint linkage, admission group transitions,
 * supersede successor carry и run-work связей.
 */
final readonly class WorkStoreSqlHelper
{
    public function __construct(
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private ProcessPolicy $policy,
        private SubjectLockResolver $resolver,
        private StageRegistry $registry,
    ) {}

    public function pinProviderOperationLocked(ExecutionLease $lease, ProviderRecoveryPlan $plan): ProviderCheckpointSync
    {
        CallerTransaction::require('Provider operation checkpoint linkage');
        $row = LedgerRow::one(
            "SELECT checkpoint::text AS checkpoint,checkpoint_schema_version,checkpoint_seq FROM prc_process_work
             WHERE id=? AND generation=? AND owner_token=? AND state='".WorkState::Running->value."'",
            [$lease->workId->value->value, $lease->generation, $lease->token->value],
        ) ?? throw LeaseLost::forWork($lease->workId->value->value);
        $current = $this->lockedCheckpoint($row);
        $envelope = new WorkCheckpointEnvelope($current->stageProgress ?? $this->registry->initialProgress($lease->stage), $plan);
        $payload = $this->registry->payloadCodec()->encodeCheckpoint($envelope);
        $workRunning = WorkState::Running->value;
        $updated = LedgerRow::one(
            "UPDATE prc_process_work SET checkpoint=?::jsonb,checkpoint_schema_version=?,checkpoint_seq=checkpoint_seq+1
             WHERE id=? AND generation=? AND owner_token=? AND state='{$workRunning}' AND checkpoint_seq=? AND lease_until > clock_timestamp()
             RETURNING checkpoint_seq",
            [$payload->json, $payload->schemaVersion, $lease->workId->value->value, $lease->generation, $lease->token->value, $row->int('checkpoint_seq')],
        ) ?? throw LeaseLost::forWork($lease->workId->value->value);

        return new ProviderCheckpointSync($updated->int('checkpoint_seq'), $envelope);
    }

    public function consumeProviderRetryLocked(WorkId $workId, LedgerRow $work, ProcessUuid $physical): ProviderCheckpointSync
    {
        CallerTransaction::require('Provider retry directive consumption');
        $envelope = $this->lockedCheckpoint($work);
        $plan = $envelope?->providerRecoveryPlan;
        if (! $plan instanceof ProviderRecoveryPlan
            || $plan->physicalCallId != $physical || $plan->mode !== ProviderRecoveryMode::KnownRetryEligible) {
            throw new \LogicException('Retry requires the exact known-safe recovery directive.');
        }
        $nextEnvelope = $envelope->withoutProviderRecovery();
        $payload = $this->registry->payloadCodec()->encodeCheckpoint($nextEnvelope);
        $updated = LedgerRow::one(
            'UPDATE prc_process_work SET checkpoint=?::jsonb,checkpoint_schema_version=?,checkpoint_seq=checkpoint_seq+1 WHERE id=? AND checkpoint_seq=? RETURNING checkpoint_seq',
            [$payload->json, $payload->schemaVersion, $workId->value->value, $work->int('checkpoint_seq')],
        ) ?? throw new \LogicException('Provider retry checkpoint conflict.');

        return new ProviderCheckpointSync($updated->int('checkpoint_seq'), $nextEnvelope);
    }

    public function clearSettledProviderOperationLocked(WorkId $workId, LedgerRow $work, ProcessUuid $physical): ProviderCheckpointSync
    {
        CallerTransaction::require('Provider settled operation checkpoint cleanup');
        $envelope = $this->lockedCheckpoint($work);
        $plan = $envelope?->providerRecoveryPlan;
        if (! $plan instanceof ProviderRecoveryPlan) {
            return new ProviderCheckpointSync($work->int('checkpoint_seq'), $envelope);
        }
        if ($plan->physicalCallId != $physical) {
            throw new \LogicException('Settled cleanup cannot clear a different pinned provider operation.');
        }
        $nextEnvelope = $envelope->withoutProviderRecovery();
        $payload = $this->registry->payloadCodec()->encodeCheckpoint($nextEnvelope);
        $updated = LedgerRow::one(
            'UPDATE prc_process_work SET checkpoint=?::jsonb,checkpoint_schema_version=?,checkpoint_seq=checkpoint_seq+1 WHERE id=? AND checkpoint_seq=? RETURNING checkpoint_seq',
            [$payload->json, $payload->schemaVersion, $workId->value->value, $work->int('checkpoint_seq')],
        ) ?? throw new \LogicException('Provider settled cleanup checkpoint conflict.');

        return new ProviderCheckpointSync($updated->int('checkpoint_seq'), $nextEnvelope);
    }

    /**
     * @param  \Closure(StoreWorkData): void  $storeWork
     * @return bool true, если активный intent перенесён на нетерминального преемника
     */
    public function carrySupersededRequirement(
        AuthoritySnapshot $snapshot,
        LockedPrefix $prefix,
        ProcessUuid $eventId,
        \Closure $storeWork,
    ): bool {
        $input = $snapshot->input;
        if (! $input instanceof DetailInput) {
            return false;
        }
        $owner = $prefix->subjects[$this->resolver->subjects($input)[0]->key()]
            ?? throw new \LogicException('Owner subject must be locked before supersede.');
        if ($owner->headGeneration === $input->expectedHeadGeneration) {
            return false;
        }
        $intentId = new ProcessUuid($prefix->work->nullableString('intent_id') ?? $input->intentId->value);
        $intent = LedgerRow::one('SELECT state FROM prc_operation_intents WHERE id = ? FOR UPDATE', [$intentId->value]);
        if ($intent === null || $intent->string('state') === IntentState::Pending->value) {
            return false;
        }
        $repinned = new DetailInput(
            $input->procurementId,
            $intentId,
            $owner->headGeneration,
            $input->semanticPolicyHash,
            $input->accessPolicyHash,
            $input->adapterVersion,
        );
        $identity = new WorkIdentity($repinned);
        $existing = LedgerRow::one(
            "SELECT id, state, work_identity = ?::jsonb AS same FROM prc_process_work WHERE work_key = decode(?, 'hex')",
            [$identity->payload()->json, $identity->key()->hex],
        );
        if ($existing !== null && ! $existing->bool('same')) {
            throw new \LogicException('Successor work_key collides with a different immutable identity.');
        }
        if ($existing !== null) {
            $successor = new WorkId(new ProcessUuid($existing->string('id')));
            $carried = $intent->string('state') === IntentState::Active->value
                && ! in_array($existing->string('state'), [
                    WorkState::Succeeded->value,
                    WorkState::FailedItem->value,
                    WorkState::Cancelled->value,
                    WorkState::Superseded->value,
                ], true);
        } elseif ($intent->string('state') === IntentState::Active->value) {
            $successor = new WorkId(ProcessUuid::derived('process-derived:v1:superseded-successor:work:'.$eventId->value));
            $work = $prefix->work;
            $origin = $work->nullableString('origin_run_id');
            $storeWork(new StoreWorkData(
                id: $successor,
                input: $repinned,
                inputRevision: $snapshot->inputRevision,
                intentId: $intentId,
                cohortKey: $work->string('cohort_key'),
                platformId: $work->nullableInt('platform_id'),
                originRunId: $origin === null ? null : new ProcessUuid($origin),
                priority: $work->int('priority'),
                eventId: ProcessUuid::derived('process-derived:v1:superseded-successor:event:'.$eventId->value),
                projectionMessageId: ProcessUuid::derived('process-derived:v1:superseded-successor:projection:'.$eventId->value),
                identity: $identity,
            ));
            DB::update(
                'UPDATE prc_operation_intents SET expected_head_generation = ? WHERE id = ?',
                [$owner->headGeneration, $intentId->value],
            );
            $carried = true;
        } else {
            return false;
        }
        $this->carryRunLinks($snapshot->workId, $successor);

        return $carried;
    }

    public function carryRunLinks(WorkId $from, WorkId $to): void
    {
        CallerTransaction::require('Run link carry');
        foreach ($this->lockRunLinks($from) as $link) {
            $required = $link->string('accounting_role') === AccountingRole::Required->value && ! $link->bool('cancelled');
            $this->upsertDiscoveredRunLink($link->string('run_id'), $to, $required ? AccountingRole::Required->value : AccountingRole::Observes->value);
            if ($required) {
                DB::update(
                    'UPDATE prc_process_run_work SET accounting_role = ? WHERE run_id = ? AND work_id = ?',
                    [AccountingRole::Observes->value, $link->string('run_id'), $from->value->value],
                );
            }
        }
    }

    /** @return list<LedgerRow> */
    public function lockRunLinks(WorkId $workId): array
    {
        CallerTransaction::require('Run link lock');

        return LedgerRow::all(
            'SELECT rw.run_id, rw.accounting_role, r.cancel_requested_at IS NOT NULL AS cancelled
             FROM prc_process_run_work rw JOIN prc_process_runs r ON r.id = rw.run_id
             WHERE rw.work_id = ? ORDER BY rw.run_id FOR UPDATE OF r',
            [$workId->value->value],
        );
    }

    public function upsertDiscoveredRunLink(string $runId, WorkId $workId, string $role): void
    {
        CallerTransaction::require('Run link upsert');
        $accountingRoleRequired = AccountingRole::Required->value;
        DB::insert(
            "INSERT INTO prc_process_run_work (run_id, work_id, relation, accounting_role) VALUES (?, ?, ?, ?)
             ON CONFLICT (run_id, work_id) DO UPDATE SET accounting_role = CASE
               WHEN EXCLUDED.accounting_role = '{$accountingRoleRequired}' THEN '".AccountingRole::Required->value."' ELSE prc_process_run_work.accounting_role END",
            [$runId, $workId->value->value, RunWorkRelation::Discovered->value, $role],
        );
    }

    public function releaseGroupLocked(LedgerRow $group, int $expectedMembers, string $reason): void
    {
        CallerTransaction::require('Admission group release');
        $deleted = DB::delete('DELETE FROM prc_process_reservations WHERE admission_group_id = ?', [$group->string('id')]);
        $groupReleased = AdmissionGroupState::Released->value;
        $released = DB::update(
            "UPDATE prc_admission_groups SET state = '{$groupReleased}', version = version + 1, released_at = clock_timestamp(), release_reason = ?
             WHERE id = ? AND version = ? AND state <> '".AdmissionGroupState::Released->value."'",
            [$reason, $group->string('id'), $group->int('version')],
        );
        if ($deleted !== $expectedMembers || $released !== 1) {
            throw new \LogicException('Admission group release did not match its locked membership.');
        }
    }

    public function linkRun(ProcessUuid $runId, WorkId $workId, RunWorkRelation $relation, AccountingRole $role): void
    {
        CallerTransaction::require('Run work link insert');
        if (LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR KEY SHARE', [$workId->value->value]) === null) {
            throw new \LogicException('Cannot attach missing work to a run.');
        }
        $run = LedgerRow::one('SELECT cancel_requested_at IS NOT NULL AS cancelled FROM prc_process_runs WHERE id = ? FOR UPDATE', [$runId->value]);
        if ($run === null || ($role === AccountingRole::Required && $run->bool('cancelled'))) {
            throw new \LogicException('Cannot attach required work to a cancelled or missing run.');
        }
        DB::insert(
            'INSERT INTO prc_process_run_work (run_id, work_id, relation, accounting_role) VALUES (?, ?, ?, ?)',
            [$runId->value, $workId->value->value, $relation->value, $role->value],
        );
    }

    public function grantLocked(AuthoritySnapshot $snapshot, LockedPrefix $prefix, WorkClaimIds $ids): ExecutionLease
    {
        $workId = $snapshot->workId->value->value;
        $dispatchGeneration = $prefix->work->int('dispatch_generation');
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '".WorkState::Running->value."', generation = generation + 1, owner_token = ?,
                 lease_until = clock_timestamp() + make_interval(secs => ?), heartbeat_at = clock_timestamp(),
                 dispatch_claim_until = NULL, execution_attempts = execution_attempts + 1,
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = '".WorkState::Admitted->value."' AND dispatch_generation = ?
             RETURNING generation, lease_until::text AS lease_until, transition_seq",
            [$ids->token->value, $this->policy->leaseSeconds($snapshot->handler->stage), $workId, $dispatchGeneration],
        ) ?? throw new \LogicException('Claim fence did not match the locked admitted work.');
        $generation = $row->int('generation');
        DB::insert(
            "INSERT INTO prc_process_attempts
               (id, work_id, generation, owner_token_fingerprint, handler_version, started_at, worker_host, worker_pid)
             VALUES (?, ?, ?, decode(?, 'hex'), ?, clock_timestamp(), ?, ?)",
            [$ids->attemptId->value, $workId, $generation, hash('sha256', $ids->token->value), $snapshot->handler->handlerVersion, gethostname() ?: 'unknown', getmypid() ?: 0],
        );
        $group = $prefix->group ?? throw new \LogicException('Claim requires the exact admission group.');
        $groupUpdated = DB::update(
            "UPDATE prc_admission_groups SET state = '".AdmissionGroupState::Running->value."', attempt_id = ?, version = version + 1
             WHERE id = ? AND state = '".AdmissionGroupState::Admitted->value."' AND dispatch_generation = ? AND version = ?",
            [$ids->attemptId->value, $group->string('id'), $dispatchGeneration, $group->int('version')],
        );
        $membersUpdated = DB::update(
            "UPDATE prc_process_reservations SET state = '".AdmissionGroupState::Running->value."' WHERE admission_group_id = ? AND state = '".AdmissionGroupState::Admitted->value."'",
            [$group->string('id')],
        );
        if ($groupUpdated !== 1 || $membersUpdated !== count($prefix->members)) {
            throw new \LogicException('Claim must move the whole admission group to running.');
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids->eventId,
            projectionMessageId: $ids->projectionMessageId,
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: WorkState::Admitted->value,
            newState: WorkState::Running->value,
            reasonCode: null,
            actor: ActorKind::Worker,
            generation: $generation,
        ));

        return new ExecutionLease(
            workId: $snapshot->workId,
            attemptId: $ids->attemptId,
            generation: $generation,
            token: $ids->token,
            leaseUntil: new \DateTimeImmutable($row->string('lease_until')),
            inputRevision: $snapshot->inputRevision,
            inputHash: $snapshot->inputHash,
            checkpointSeq: $prefix->work->int('checkpoint_seq'),
            checkpoint: $this->lockedCheckpoint($prefix->work),
            stage: $snapshot->handler->stage,
            handlerVersion: $snapshot->handler->handlerVersion,
        );
    }

    public function waitForCapacityLocked(AuthoritySnapshot $snapshot, LockedPrefix $prefix, WorkClaimIds $ids): void
    {
        $stage = $snapshot->handler->stage;
        $previous = $prefix->work->int('dispatch_generation');
        $group = $prefix->group ?? throw new \LogicException('CapacityWait keeps the exact admission group.');
        $claimVisibility = $this->policy->claimVisibilitySeconds($stage);
        $maxClaimWindow = $claimVisibility * 2;
        $row = LedgerRow::one(
            "UPDATE prc_process_work w
             SET dispatch_generation = w.dispatch_generation + 1,
                 dispatch_claim_until = LEAST(
                     clock_timestamp() + make_interval(secs => ?),
                     g.admitted_at + make_interval(secs => ?)
                 ),
                 updated_at = clock_timestamp()
             FROM prc_admission_groups g
             WHERE w.id = ? AND w.state = '".WorkState::Admitted->value."' AND w.dispatch_generation = ?
               AND g.id = ? AND g.state = '".AdmissionGroupState::Admitted->value."' AND g.dispatch_generation = ?
             RETURNING w.dispatch_generation",
            [$claimVisibility, $maxClaimWindow, $snapshot->workId->value->value, $previous, $group->string('id'), $previous],
        ) ?? throw new \LogicException('CapacityWait fence did not match the locked admitted work.');
        $updated = DB::update(
            "UPDATE prc_admission_groups SET dispatch_generation = ?, version = version + 1
             WHERE id = ? AND state = '".AdmissionGroupState::Admitted->value."' AND dispatch_generation = ? AND version = ?",
            [$row->int('dispatch_generation'), $group->string('id'), $previous, $group->int('version')],
        );
        if ($updated !== 1) {
            throw new \LogicException('CapacityWait must move the whole admission group to the new delivery generation.');
        }
        $delayMs = random_int($this->policy->capacityWaitMinMs, $this->policy->capacityWaitMaxMs);
        $this->outbox->enqueueWorkWake($ids->wakeMessageId, $snapshot->workId, new DeliveryGeneration($row->int('dispatch_generation')), $stage, $delayMs / 1000);
    }

    public function persistCheckpointCas(
        AuthoritySnapshot $snapshot,
        ExecutionLease $lease,
        LedgerRow $work,
        StageCheckpoint $progress,
        int $expectedSeq,
    ): CheckpointResult {
        $current = $this->lockedCheckpoint($work);
        $merged = self::mergeProgress($current, $progress);
        $payload = $this->registry->payloadCodec()->encodeCheckpoint($merged);
        // Повторная запись того же прогресса тоже увеличивает checkpoint_seq и продлевает аренду.
        $baseline = $current->stageProgress ?? $this->registry->initialProgress($lease->stage);
        $advanced = $baseline != $progress;
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET checkpoint = ?::jsonb, checkpoint_schema_version = ?, checkpoint_seq = checkpoint_seq + 1,
                 consecutive_deferrals = CASE WHEN ?::boolean THEN 0 ELSE consecutive_deferrals END,
                 lease_until = clock_timestamp() + make_interval(secs => ?), heartbeat_at = clock_timestamp(), updated_at = clock_timestamp()
             WHERE id = ? AND generation = ? AND owner_token = ? AND state = '".WorkState::Running->value."'
               AND lease_until > clock_timestamp() AND checkpoint_seq = ?
             RETURNING checkpoint_seq, lease_until::text AS lease_until",
            [$payload->json, $payload->schemaVersion, $advanced, $this->policy->leaseSeconds($lease->stage),
                $lease->workId->value->value, $lease->generation, $lease->token->value, $expectedSeq],
        );
        if ($row === null) {
            return CheckpointResult::refused(CheckpointStatus::LostOwnership);
        }
        $this->registry->resultRepository($lease->stage)->storeProgress($snapshot->input, $progress);
        $updated = DB::update(
            'UPDATE prc_process_attempts SET last_checkpoint_at = clock_timestamp() WHERE id = ? AND finished_at IS NULL',
            [$lease->attemptId->value],
        );
        if ($updated !== 1) {
            // Не QueryException: closure не ретраится, а исключение откатывает work CAS и storeProgress.
            throw new AttemptCheckpointClosed;
        }

        return CheckpointResult::saved($row->int('checkpoint_seq'), new DbInstant(new \DateTimeImmutable($row->string('lease_until'))), $merged);
    }

    public function lockedCheckpoint(LedgerRow $work): ?WorkCheckpointEnvelope
    {
        $checkpoint = $work->nullableString('checkpoint');

        return $this->registry->payloadCodec()->decodeCheckpoint(
            new VersionedPayload($checkpoint, $checkpoint === null ? null : $work->int('checkpoint_schema_version')),
        );
    }

    public static function mergeProgress(?WorkCheckpointEnvelope $current, StageCheckpoint $progress): WorkCheckpointEnvelope
    {
        $merged = $current === null ? new WorkCheckpointEnvelope($progress, new NoProviderRecovery) : $current->withProgress($progress);
        if ($progress instanceof ConsumesProviderOperation
            && ($physical = $progress->consumedPhysicalCallId()) !== null) {
            $plan = $merged->providerRecoveryPlan;
            if ($plan instanceof ProviderRecoveryPlan && $plan->physicalCallId != $physical) {
                throw new \LogicException('Progress cannot consume a different pinned provider operation.');
            }
            $merged = $merged->withoutProviderRecovery();
        }

        return $merged;
    }
}
