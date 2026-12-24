<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\RestoreAuthorization;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Document\StorageReservationStatus;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\ManualRestoreSuperseded;
use App\Repositories\Procurement\Document\Storage\StorageReservationSql;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Repair lease workflow for durable document blobs. No object I/O here. */
final readonly class ArtifactRepairRepository
{
    public function __construct(private StorageCapacityRepository $capacity, private ProcessTransaction $transactions) {}

    /** A cancelled restore must never fall back to an ordinary download, even after a new request. */
    public static function restoreAuthorization(ProcessUuid $workId, ?int $generation = null, bool $lock = false): ?RestoreAuthorization
    {
        $owner = LedgerRow::one("SELECT w.stage,o.configuration_snapshot->>'restore_request_id' AS request_id,
                o.configuration_snapshot->>'restore_deletion_generation' AS deletion_generation
            FROM prc_process_work w JOIN prc_process_runs o ON o.id=w.origin_run_id
            WHERE w.id=? AND ((w.stage='".StageCode::Download->value."' AND o.configuration_snapshot->>'restore_request_id' IS NOT NULL)
                OR (w.stage='".StageCode::Prepare->value."' AND o.trigger_key LIKE 'archive-member-restore:%'))",
            [$workId->value]);
        if ($owner === null) {
            return null;
        }
        if ($owner->string('stage') === StageCode::Prepare->value) {
            return self::archiveAuthorization($workId, $generation, $lock);
        }
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $runKindManual = RunKind::Manual->value;
        $workRunning = WorkState::Running->value;
        $stageDownload = StageCode::Download->value;
        $intentActive = IntentState::Active->value;
        $workStateOutstanding = WorkStateSql::OUTSTANDING;
        $row = LedgerRow::one("SELECT b.*, encode(b.content_hash, 'hex') AS hash, w.generation AS work_generation
            FROM prc_process_work w
            JOIN prc_operation_intents i ON i.id=w.intent_id AND i.state='{$intentActive}'
            JOIN prc_documents d ON d.id=w.document_id AND d.head_generation=w.input_revision
            JOIN prc_document_versions v ON v.id=d.current_version_id AND v.document_id=d.id
            JOIN prc_document_blobs b ON b.id=v.blob_id
            JOIN prc_process_runs r ON r.id=?
            WHERE w.id=? AND w.stage='{$stageDownload}' AND d.removed_at IS NULL
              AND w.state IN ({$workStateOutstanding})
              AND (w.state<>'{$workRunning}' OR w.lease_until>clock_timestamp())
              AND b.deletion_generation=? AND (b.deletion_marked_at IS NULL OR b.evicted_at IS NOT NULL)
              AND r.kind='{$runKindManual}' AND r.trigger_key LIKE 'document-analysis:' || d.id::text || ':%'
              AND r.requested_by IS NOT NULL AND r.discovery_outcome='{$discoveryCollecting}' AND r.cancel_requested_at IS NULL
              AND r.configuration_snapshot->>'document_id'=d.id::text
              AND r.configuration_snapshot->>'restore_version_id'=v.id::text
              AND (r.configuration_snapshot->>'previous_analysis_run_id' IS NULL
                OR r.configuration_snapshot->>'previous_analysis_run_id'=v.current_analysis_run_id::text)"
            .($lock ? ' FOR SHARE OF r,w,i,d' : ''),
            [$owner->string('request_id'), $workId->value, $owner->string('deletion_generation')]);
        if ($row === null || ($generation !== null && $row->int('work_generation') !== $generation)) {
            throw new ManualRestoreSuperseded('Manual source restore is no longer authorized.');
        }

        return new RestoreAuthorization($workId, $row->int('work_generation'), ArtifactRepository::reference($row));
    }

    private static function archiveAuthorization(ProcessUuid $workId, ?int $generation, bool $lock): RestoreAuthorization
    {
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $runKindManual = RunKind::Manual->value;
        $documentExpanded = DocumentStatus::Expanded->value;
        $workRunning = WorkState::Running->value;
        $stagePrepare = StageCode::Prepare->value;
        $workStateOutstanding = WorkStateSql::OUTSTANDING;
        $row = LedgerRow::one("SELECT b.*, encode(b.content_hash,'hex') AS hash, w.generation AS work_generation, v.normalized_entry_path
            FROM prc_process_work w JOIN prc_process_runs o ON o.id=w.origin_run_id
            JOIN prc_process_runs r ON r.id=CASE WHEN o.trigger_key LIKE 'archive-member-restore:%' THEN substring(o.trigger_key FROM length('archive-member-restore:')+1)::uuid END
            JOIN prc_document_versions pv ON pv.id=w.document_version_id
            JOIN prc_documents p ON p.current_version_id=pv.id AND p.id=pv.document_id AND p.head_generation=w.input_revision
            JOIN prc_document_blobs pb ON pb.id=pv.blob_id
            JOIN prc_document_versions v ON v.parent_version_id=pv.id AND v.id=(r.configuration_snapshot->>'restore_version_id')::bigint
            JOIN prc_documents d ON d.current_version_id=v.id AND d.id=v.document_id AND d.parent_document_id=p.id
            JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE w.id=? AND w.stage='{$stagePrepare}' AND o.kind='{$runKindManual}' AND o.requested_by=r.requested_by
              AND o.trigger_key='archive-member-restore:' || r.id::text AND o.cancel_requested_at IS NULL
              AND w.state IN ({$workStateOutstanding})
              AND (w.state<>'{$workRunning}' OR w.lease_until>clock_timestamp())
              AND p.status='{$documentExpanded}' AND p.removed_at IS NULL AND d.removed_at IS NULL
              AND pb.verified_at IS NOT NULL AND pb.deletion_marked_at IS NULL AND pb.evicted_at IS NULL
              AND v.normalized_entry_path IS NOT NULL AND (b.deletion_marked_at IS NULL OR b.evicted_at IS NOT NULL)
              AND r.kind='{$runKindManual}' AND r.trigger_key LIKE 'document-analysis:' || d.id::text || ':%'
              AND r.discovery_outcome='{$discoveryCollecting}' AND r.cancel_requested_at IS NULL
              AND r.configuration_snapshot->>'document_id'=d.id::text
              AND r.configuration_snapshot->>'archive_deletion_generation'=b.deletion_generation::text
              AND r.configuration_snapshot->>'previous_analysis_run_id' IS NOT DISTINCT FROM v.current_analysis_run_id::text"
            .($lock ? ' FOR SHARE OF r,o,w,p,d,pb' : ''), [$workId->value]);
        if ($row === null || ($generation !== null && $row->int('work_generation') !== $generation)) {
            throw new ManualRestoreSuperseded('Archive member restore is no longer authorized.');
        }

        return new RestoreAuthorization($workId, $row->int('work_generation'), ArtifactRepository::reference($row), $row->string('normalized_entry_path'));
    }

    /** Durable repair ownership survives connection loss; an uncertain writer never loses its pin. */
    public function beginLocalRepair(BlobReference $blob, bool $takeoverStopped, ?RestoreAuthorization $restore = null): ?string
    {
        return $this->claimRepair($blob, takeoverStopped: $takeoverStopped, restore: $restore);
    }

    public function beginRemoteRepair(BlobReference $blob, StorageReservationRequest $source, bool $storedUpload = false, ?string $stoppedClaim = null, ?RestoreAuthorization $restore = null): ?string
    {
        return $this->claimRepair($blob, source: $source, storedUpload: $storedUpload, stoppedClaim: $stoppedClaim, restore: $restore);
    }

    /** Caller holds the local writer lock or the remote claim and just verified the canonical bytes. */
    public function finishVerifiedRepair(BlobReference $blob, string $claim): void
    {
        if (! $this->completeRepair($blob, claim: $claim, verified: true)) {
            throw new ArtifactUnavailable('Canonical repair ownership changed.');
        }
    }

    /** A confirmed completed write can release its extra charge even if read-back is unavailable. */
    public function finishRemoteRepair(BlobReference $blob, string $claim): bool
    {
        return $this->completeRepair($blob, claim: $claim);
    }

    public function remoteRepairClaim(BlobReference $blob): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT repair_attempt_id, repair_claimed_at, repair_deletion_generation FROM prc_storage_reservations
                WHERE id=? AND domain_id=? AND disk=? AND object_key=? AND status='".StorageReservationStatus::Writing->value."'",
            [$blob->id->value, $blob->domainId->value, $blob->disk, $blob->objectKey],
        );
    }

    /** @return list<BlobReference> */
    public function repairCandidates(?ProcessUuid $afterId = null, int $limit = 25): array
    {
        $rows = LedgerRow::all(
            "SELECT b.*, encode(b.content_hash, 'hex') AS hash
             FROM prc_document_blobs b
             JOIN prc_storage_reservations s ON s.id = b.id
             WHERE s.status = '".StorageReservationStatus::Writing->value."' AND (b.deletion_marked_at IS NULL
                OR (b.evicted_at IS NOT NULL AND s.repair_deletion_generation=b.deletion_generation))
               AND (?::uuid IS NULL OR b.id>?::uuid)
             ORDER BY b.id LIMIT ?",
            [$afterId?->value, $afterId?->value, max(1, min(100, $limit))],
        );

        return array_map(ArtifactRepository::reference(...), $rows);
    }

    private function claimRepair(
        BlobReference $blob,
        ?StorageReservationRequest $source = null,
        bool $takeoverStopped = false,
        bool $storedUpload = false,
        ?string $stoppedClaim = null,
        ?RestoreAuthorization $restore = null,
    ): ?string {
        return $this->transactions->run(function () use ($blob, $source, $takeoverStopped, $storedUpload, $stoppedClaim, $restore): ?string {
            $this->capacity->lockDomains([$blob->domainId]);
            $row = LedgerRow::one("SELECT *,encode(content_hash,'hex') AS hash FROM prc_document_blobs WHERE id=? FOR UPDATE", [$blob->id->value]);
            if ($row === null) {
                return null;
            }
            $generation = $row->nullableString('evicted_at') !== null ? $row->int('deletion_generation') : null;
            if (ArtifactRepository::reference($row) != $blob || ($row->nullableString('deletion_marked_at') !== null && $generation === null)) {
                throw new ArtifactUnavailable('Canonical repair requires an active catalogued blob.');
            }
            $reservation = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=? FOR UPDATE', [$blob->id->value]);
            if ($restore !== null && (self::restoreAuthorization($restore->workId, $restore->generation, lock: true) != $restore
                || $restore->blob != $blob || $reservation === null)) {
                throw new ManualRestoreSuperseded('Manual restore target changed.');
            }
            if ($reservation?->nullableString('repair_restore_work_id') !== null && $restore === null) {
                throw new ArtifactUnavailable('Interrupted manual restore requires a new authorization.');
            }
            $takingOver = false;
            if ($reservation === null) {
                // Guard against any conflicting reservation row occupying the same (disk, object_key).
                $byKey = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE disk=? AND object_key=? FOR UPDATE', [$blob->disk, $blob->objectKey]);
                if ($byKey !== null) {
                    throw new ArtifactUnavailable('Canonical repair requires an unclaimed durable reservation.');
                }
            } elseif ((($takeoverStopped && $source === null && $reservation->nullableString('repair_attempt_id') === null)
                    || ($stoppedClaim !== null && $source !== null && $reservation->nullableString('repair_claimed_at') === $stoppedClaim))
                && $reservation->nullableInt('repair_deletion_generation') === $generation
                && $this->matchesReservation($reservation, $row, $blob, StorageReservationStatus::Writing->value)) {
                $takingOver = true;
            } elseif (! $this->matchesReservation($reservation, $row, $blob, StorageReservationStatus::Transferred->value)) {
                throw new ArtifactUnavailable('Canonical repair requires an unclaimed durable reservation.');
            }
            if (! $takingOver) {
                $chargeBytes = $reservation !== null ? $reservation->int('byte_upper_bound') : max(1, $blob->sizeBytes);
                $domain = LedgerRow::one('SELECT * FROM prc_storage_domains WHERE id=?', [$blob->domainId->value]);
                $accountedStatuses = StorageReservationSql::ACCOUNTED;
                $reserved = LedgerRow::one("SELECT COALESCE(SUM(byte_upper_bound),0)::bigint AS bytes FROM prc_storage_reservations
                    WHERE domain_id=? AND status IN ({$accountedStatuses})", [$blob->domainId->value])?->int('bytes') ?? 0;
                if ($domain === null || $chargeBytes > $domain->int('capacity_bytes') - $domain->int('accounted_durable_bytes') - $reserved) {
                    throw new ArtifactUnavailable('Canonical repair storage capacity unavailable.');
                }
            }
            if ($source !== null) {
                $isStoredUpload = $storedUpload || ($source->workId === null && $source->attemptId === null && $source->operationId === null && $source->phase === StoragePhase::Prepare);
                if ($isStoredUpload) {
                    $this->capacity->assertStoredUploadLease($source);
                } elseif (LedgerRow::one("SELECT 1 FROM prc_process_attempts a
                    JOIN prc_process_work w ON w.id=a.work_id WHERE a.id=? AND w.id=? AND a.generation=?
                    AND a.finished_at IS NULL AND w.generation=a.generation AND w.owner_token=?
                    AND w.state='".WorkState::Running->value."' AND w.lease_until > clock_timestamp() FOR SHARE OF w",
                    [$source->attemptId?->value, $source->workId?->value, $source->generation, $source->ownerToken->value]) === null) {
                    throw new ArtifactUnavailable('Canonical repair requires a live writer lease.');
                }
            }

            if ($reservation === null) {
                $storagePhasePrepare = StoragePhase::Prepare->value;

                return LedgerRow::one(
                    "INSERT INTO prc_storage_reservations(id,domain_id,work_id,attempt_id,operation_id,upload_intent_id,owner_token,generation,byte_upper_bound,phase,status,repair_attempt_id,repair_claimed_at,repair_deletion_generation,disk,object_key,created_at)
                     VALUES (?,?,NULL,NULL,NULL,?,?,1,?,'{$storagePhasePrepare}','".StorageReservationStatus::Writing->value."',?,clock_timestamp(),?,?,?,clock_timestamp())
                     RETURNING repair_claimed_at::text AS claim",
                    [
                        $blob->id->value,
                        $blob->domainId->value,
                        $blob->id->value,
                        $source?->ownerToken->value ?? (string) Str::uuid(),
                        $chargeBytes,
                        $source?->attemptId?->value,
                        $generation,
                        $blob->disk,
                        $blob->objectKey,
                    ],
                )?->string('claim');
            }

            return LedgerRow::one("UPDATE prc_storage_reservations
                SET status='".StorageReservationStatus::Writing->value."', repair_attempt_id=?, repair_claimed_at=clock_timestamp(), repair_deletion_generation=?,
                    repair_restore_work_id=?, repair_restore_generation=?
                WHERE id=? RETURNING repair_claimed_at::text AS claim",
                [$source?->attemptId?->value, $generation, $generation === null ? null : $restore?->workId->value,
                    $generation === null ? null : $restore?->generation, $blob->id->value])?->string('claim');
        });
    }

    private function completeRepair(BlobReference $blob, ?string $claim = null, bool $verified = false): bool
    {
        return $this->transactions->run(function () use ($blob, $claim, $verified): bool {
            $this->capacity->lockDomains([$blob->domainId]);
            $reservation = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=? FOR UPDATE', [$blob->id->value]);
            $row = LedgerRow::one("SELECT *,encode(content_hash,'hex') AS hash FROM prc_document_blobs WHERE id=? FOR UPDATE", [$blob->id->value]);
            if ($row === null || $reservation === null || ! $this->matchesReservation($reservation, $row, $blob, StorageReservationStatus::Writing->value)
                || ($claim === null && $reservation->nullableString('repair_attempt_id') !== null)
                || ($claim !== null && $reservation->nullableString('repair_claimed_at') !== $claim)) {
                return false;
            }
            $restoreWork = $reservation->nullableString('repair_restore_work_id');
            if ($restoreWork !== null && self::restoreAuthorization(new ProcessUuid($restoreWork),
                $reservation->int('repair_restore_generation'), lock: true)?->blob != $blob) {
                throw new ManualRestoreSuperseded('Manual restore target changed.');
            }
            $generation = $reservation->nullableInt('repair_deletion_generation');
            if ($generation !== null || $row->nullableString('evicted_at') !== null) {
                if (! $verified || $generation === null || DB::update(
                    'UPDATE prc_document_blobs SET evicted_at=NULL, deletion_marked_at=NULL, verified_at=clock_timestamp()
                     WHERE id=? AND deletion_generation=? AND evicted_at IS NOT NULL AND deletion_marked_at IS NOT NULL',
                    [$blob->id->value, $generation],
                ) !== 1) {
                    return false;
                }
                // The writing reservation already holds at least size_bytes of capacity.
                DB::update('UPDATE prc_storage_domains SET accounted_durable_bytes=accounted_durable_bytes+? WHERE id=?',
                    [$blob->sizeBytes, $blob->domainId->value]);
            }
            DB::update("UPDATE prc_storage_reservations SET status='".StorageReservationStatus::Transferred->value."', repair_attempt_id=NULL,
                repair_claimed_at=NULL, repair_deletion_generation=NULL, repair_restore_work_id=NULL, repair_restore_generation=NULL WHERE id=?", [$blob->id->value]);

            return true;
        });
    }

    private function matchesReservation(LedgerRow $reservation, LedgerRow $blobRow, BlobReference $blob, string $expectedStatus): bool
    {
        return ArtifactRepository::reference($blobRow) == $blob
            && ($blobRow->nullableString('deletion_marked_at') === null || $blobRow->nullableString('evicted_at') !== null)
            && $reservation->int('byte_upper_bound') >= $blob->sizeBytes
            && $reservation->string('status') === $expectedStatus
            && $reservation->string('domain_id') === $blob->domainId->value
            && $reservation->string('disk') === $blob->disk
            && $reservation->string('object_key') === $blob->objectKey;
    }

    public function findByHash(ProcessUuid $domain, ContentHash $hash): ?LedgerRow
    {
        return LedgerRow::one("SELECT id,disk,object_key,size_bytes,deletion_marked_at,evicted_at,
            EXISTS (SELECT FROM prc_document_versions v WHERE v.blob_id=b.id) AS linked
            FROM prc_document_blobs b
            WHERE storage_domain_id=? AND content_hash=decode(?,'hex')",
            [$domain->value, $hash->hex]);
    }

    public function exists(ProcessUuid $id): bool
    {
        return LedgerRow::one('SELECT 1 FROM prc_document_blobs WHERE id=?', [$id->value]) !== null;
    }

    public function assertRemoteWriter(StorageReservationRequest $writer): void
    {
        if (LedgerRow::one(
            sql: "SELECT 1 FROM prc_process_attempts a JOIN prc_process_work w ON w.id = a.work_id
                WHERE a.id = ? AND w.id = ? AND a.generation = ? AND a.finished_at IS NULL
                AND w.generation = a.generation AND w.owner_token = ? AND w.state = '".WorkState::Running->value."'
                AND w.lease_until > clock_timestamp()",
            bindings: [$writer->attemptId?->value, $writer->workId?->value, $writer->generation, $writer->ownerToken->value],
        ) === null) {
            throw new ArtifactUnavailable('Remote upload requires a live writer lease.');
        }
    }
}
