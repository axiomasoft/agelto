<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

/**
 * Writer prc_process_runs. Run начинается в discovery collecting (transition_seq 1) вместе со
 * своим transition и projection intent; closure complete/incomplete и CancelRun — отдельные
 * fenced lifecycle mutations под lock строки run.
 */
final readonly class RunStoreRepository
{
    public function __construct(private TransitionRepository $transitions) {}

    public function storeRun(
        ProcessUuid $id,
        RunKind $kind,
        ?string $triggerKey,
        ?int $profileId,
        VersionedPayload $configuration,
        ?int $requestedBy,
        ProcessUuid $eventId,
        ProcessUuid $projectionMessageId,
    ): void {
        CallerTransaction::require('Process run insert');
        if ($configuration->json === null) {
            throw new \InvalidArgumentException('Run configuration snapshot is required.');
        }
        DB::insert(
            "INSERT INTO prc_process_runs
               (id, kind, trigger_key, profile_id, configuration_snapshot, configuration_schema_version, configuration_hash,
                requested_by, requested_at, discovery_outcome, transition_seq)
             VALUES (?, ?, ?, ?, ?::jsonb, ?, decode(?, 'hex'), ?, clock_timestamp(), '".DiscoveryOutcome::Collecting->value."', 1)",
            [
                $id->value, $kind->value, $triggerKey, $profileId, $configuration->json, $configuration->schemaVersion,
                ContentHash::of($configuration->json)->hex, $requestedBy,
            ],
        );
        $this->transitions->recordRun(new TransitionData(
            eventId: $eventId,
            projectionMessageId: $projectionMessageId,
            entityId: $id,
            entitySeq: 1,
            previousState: null,
            newState: DiscoveryOutcome::Collecting->value,
            reasonCode: null,
            actor: ActorKind::System,
        ));
    }

    /** Close discovery in the same transaction that created and linked this run's required work. */
    public function completeCreatedRunLocked(
        ProcessUuid $runId,
        ProcessUuid $eventId,
        ProcessUuid $projectionMessageId,
        ActorKind $actor = ActorKind::System,
        ?int $actorId = null,
    ): void {
        CallerTransaction::require('New process run discovery completion');
        DB::update(
            "UPDATE prc_process_runs
             SET discovery_outcome='".DiscoveryOutcome::Complete->value."',discovery_closed_at=clock_timestamp(),transition_seq=2 WHERE id=?",
            [$runId->value],
        );
        $this->transitions->recordRun(new TransitionData(
            eventId: $eventId,
            projectionMessageId: $projectionMessageId,
            entityId: $runId,
            entitySeq: 2,
            previousState: DiscoveryOutcome::Collecting->value,
            newState: DiscoveryOutcome::Complete->value,
            reasonCode: null,
            actor: $actor,
            actorId: $actorId,
        ));
    }

    public function failCreatedRunLocked(ProcessUuid $runId, string $reason, ProcessUuid $eventId, ProcessUuid $projectionMessageId): void
    {
        CallerTransaction::require('Incomplete process run discovery closure');
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $changed = DB::update("UPDATE prc_process_runs SET discovery_outcome='".DiscoveryOutcome::Incomplete->value."',discovery_closed_at=clock_timestamp(),
            discovery_reason_code=?,transition_seq=2 WHERE id=? AND discovery_outcome='{$discoveryCollecting}' AND transition_seq=1", [$reason, $runId->value]);
        if ($changed !== 1) {
            throw new \LogicException('The process run discovery is no longer open.');
        }
        $this->transitions->recordRun(new TransitionData(
            eventId: $eventId,
            projectionMessageId: $projectionMessageId,
            entityId: $runId,
            entitySeq: 2,
            previousState: DiscoveryOutcome::Collecting->value,
            newState: DiscoveryOutcome::Incomplete->value,
            reasonCode: $reason,
            actor: ActorKind::System,
        ));
    }

    public function lockReprepareTrigger(string $triggerKey): bool
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$triggerKey]);

        return LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key = ? FOR UPDATE', [$triggerKey]) !== null;
    }

    public function lockDiscovery(ProcessUuid $runId): ?LedgerRow
    {
        return LedgerRow::one('SELECT discovery_outcome FROM prc_process_runs WHERE id = ? FOR UPDATE', [$runId->value]);
    }

    public function hasTrigger(string $triggerKey): bool
    {
        return LedgerRow::one('SELECT id FROM prc_process_runs WHERE trigger_key = ?', [$triggerKey]) !== null;
    }

    public function lockCommandSnapshot(ProcessUuid $runId): ?LedgerRow
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$runId->value]);

        return LedgerRow::one(
            'SELECT configuration_snapshot::text AS snapshot FROM prc_process_runs WHERE id = ? FOR UPDATE',
            [$runId->value],
        );
    }

    public function hasRun(ProcessUuid $itemRunId): bool
    {
        return LedgerRow::one('SELECT id FROM prc_process_runs WHERE id = ?', [$itemRunId->value]) !== null;
    }
}
