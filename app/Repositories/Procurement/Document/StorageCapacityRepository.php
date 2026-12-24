<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageCleanupCandidate;
use App\Dto\Procurement\Document\Storage\StorageDomainRef;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StorageDomainKey;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Document\StorageReservationStatus;
use App\Enums\Procurement\Network\OutboundOperationState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Document\Storage\StorageReservationSql;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Capacity tier precedes subjects/work. Slot release never releases storage reservations. */
final readonly class StorageCapacityRepository
{
    public const int IMPORT_LEASE_SECONDS = 120;

    private const string STORED_UPLOAD = "s.work_id IS NULL AND s.operation_id IS NULL AND s.phase = '".StoragePhase::Prepare->value."'
        AND EXISTS (SELECT 1 FROM prc_storage_domains d WHERE d.id = s.domain_id AND d.domain_key = '".StorageDomainRef::IMPORT_PREFIX."' || s.disk)";

    public function __construct(private ProcessTransaction $transactions) {}

    /** Explicit provisioning only, never boot-time schema/catalog mutation. */
    public function ensureDomain(ProcessUuid $id, string $key, int $capacity, int $highWatermark): void
    {
        StorageDomainRef::validate($key);
        if ($capacity < 1 || $highWatermark < 1 || $highWatermark > $capacity) {
            throw new \InvalidArgumentException('Invalid storage domain policy.');
        }
        $this->transactions->run(function () use ($id, $key, $capacity, $highWatermark): void {
            DB::insert('INSERT INTO prc_storage_domains(id,domain_key,capacity_bytes,high_watermark_bytes,accounted_durable_bytes,policy_version)
                VALUES (?,?,?,?,0,1) ON CONFLICT DO NOTHING', [$id->value, $key, $capacity, $highWatermark]);
            $row = LedgerRow::one('SELECT * FROM prc_storage_domains WHERE id=? FOR UPDATE', [$id->value])
                ?? throw new \LogicException('Missing storage domain.');
            if ($row->string('domain_key') !== $key) {
                throw new \LogicException('Storage domain key mismatch.');
            }
            if ($row->int('capacity_bytes') === $capacity && $row->int('high_watermark_bytes') === $highWatermark) {
                return;
            }
            $accountedStatuses = StorageReservationSql::ACCOUNTED;
            $reserved = LedgerRow::one(
                "SELECT COALESCE(SUM(byte_upper_bound),0)::bigint AS bytes FROM prc_storage_reservations
                 WHERE domain_id=? AND status IN ({$accountedStatuses})",
                [$id->value],
            )?->int('bytes') ?? 0;
            if ($capacity < $row->int('accounted_durable_bytes') + $reserved) {
                throw new \LogicException('Storage capacity cannot be reduced below accounted durable and active reserved bytes.');
            }
            DB::update(
                'UPDATE prc_storage_domains SET capacity_bytes=?, high_watermark_bytes=?, policy_version=policy_version+1 WHERE id=?',
                [$capacity, $highWatermark, $id->value],
            );
        });
    }

    /** Explicit stored-import provisioning, independent of the reservation-backed upload lifecycle. */
    public function provisionImportDomain(string $disk): ProcessUuid
    {
        // Dotted storage keys are literal array keys.
        $policies = config('documents.storage');
        $limits = is_array($policies) ? ($policies[StorageDomainKey::Originals->value] ?? null) : null;
        if (! is_array($limits) || ! is_int($limits['capacity_bytes'] ?? null) || ! is_int($limits['high_watermark_bytes'] ?? null)) {
            throw new \LogicException('Missing documents storage policy.');
        }
        $domain = StorageDomainRef::forImport($disk);
        $this->ensureDomain($domain->id, $domain->key, $limits['capacity_bytes'], $limits['high_watermark_bytes']);

        return $domain->id;
    }

    public function reserveStoredUpload(string $disk, int $sizeBytes, bool $prepareOutput = false): StorageReservationRequest
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Stored upload reservation requires its own transaction.');
        }
        if ($sizeBytes < 0 || $sizeBytes > config()->integer('documents.download.max_bytes')) {
            throw new ArtifactUnavailable('Stored object exceeds the document byte ceiling.');
        }
        $request = new StorageReservationRequest(
            id: new ProcessUuid((string) Str::uuid()),
            domainId: $this->provisionImportDomain($disk),
            ownerToken: new ProcessUuid((string) Str::uuid()),
            generation: 1,
            byteUpperBound: max(1, $sizeBytes),
            phase: StoragePhase::Prepare,
            disk: $disk,
        );
        $this->transactions->run(function () use ($request, $prepareOutput): void {
            $this->lockDomains([$request->domainId]);
            if (! $this->reserveLocked(request: $request, useHighWatermark: true, prepareOutput: $prepareOutput)) {
                throw new ArtifactUnavailable('Stored object capacity unavailable.');
            }
        });

        return $request;
    }

    public function assertStoredUploadLease(StorageReservationRequest $request): void
    {
        if ($this->storedUploadLeaseExpired(request: $request, graceSeconds: 0) !== false) {
            throw new ArtifactUnavailable('Stored upload requires a live writer lease.');
        }
    }

    public function storedUploadLeaseExpired(StorageReservationRequest $request, int $graceSeconds): ?bool
    {
        $predicate = self::STORED_UPLOAD;

        $reservationStaged = StorageReservationStatus::Staged->value;
        $reservationWriting = StorageReservationStatus::Writing->value;
        $reservationReserved = StorageReservationStatus::Reserved->value;

        return LedgerRow::one(
            sql: "SELECT (s.status NOT IN ('{$reservationReserved}', '{$reservationWriting}', '{$reservationStaged}') OR clock_timestamp() >= s.created_at + make_interval(secs => ?)) AS expired
             FROM prc_storage_reservations s WHERE s.id = ? AND s.owner_token = ? AND s.generation = ? AND {$predicate}",
            bindings: [self::IMPORT_LEASE_SECONDS + $graceSeconds, $request->id->value, $request->ownerToken->value, $request->generation],
        )?->bool('expired');
    }

    /** Caller holds the blob's capacity domain; accounting and import publication commit together. */
    public function accountStoredLocked(BlobReference $blob): void
    {
        CallerTransaction::require('Stored artifact accounting');
        $accountedStatuses = StorageReservationSql::ACCOUNTED;
        $changed = DB::update("UPDATE prc_storage_domains SET accounted_durable_bytes=accounted_durable_bytes+? WHERE id=? AND accounted_durable_bytes+?+
            (SELECT coalesce(sum(byte_upper_bound),0) FROM prc_storage_reservations WHERE domain_id=? AND status IN ({$accountedStatuses})) <= high_watermark_bytes", [$blob->sizeBytes, $blob->domainId->value, $blob->sizeBytes, $blob->domainId->value]);
        if ($changed !== 1) {
            throw new ArtifactUnavailable('Stored object capacity unavailable.');
        }
    }

    /** @param list<ProcessUuid> $domains */
    public function lockDomains(array $domains): void
    {
        CallerTransaction::require('Storage capacity locks');
        $ids = array_values(array_unique(array_map(fn (ProcessUuid $id): string => $id->value, $domains)));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            if (LedgerRow::one('SELECT id FROM prc_storage_domains WHERE id=? FOR UPDATE', [$id]) === null) {
                throw new \LogicException('Unprovisioned storage domain.');
            }
        }
    }

    /** Caller holds this domain in the complete early capacity tier. False means storage_capacity. */
    public function reserveLocked(StorageReservationRequest $request, bool $useHighWatermark = false, bool $prepareOutput = false): bool
    {
        CallerTransaction::require('Storage reservation');
        $existing = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=?', [$request->id->value]);
        if ($existing !== null) {
            $this->assertIdentity($request, $existing);

            return in_array($existing->string('status'), [StorageReservationStatus::Reserved->value, StorageReservationStatus::Writing->value, StorageReservationStatus::Staged->value], true);
        }
        $domain = LedgerRow::one('SELECT * FROM prc_storage_domains WHERE id=?', [$request->domainId->value]) ?? throw new \LogicException('Missing storage domain.');
        $used = LedgerRow::one('SELECT COALESCE(SUM(byte_upper_bound),0)::bigint AS bytes FROM prc_storage_reservations WHERE domain_id=? AND status IN ('.StorageReservationSql::ACCOUNTED.')', [$request->domainId->value])?->int('bytes') ?? 0;
        $limit = $useHighWatermark ? $domain->int('high_watermark_bytes') : $domain->int('capacity_bytes');
        $available = $limit - $domain->int('accounted_durable_bytes') - $used;
        if ($request->byteUpperBound > $available || ! (new DocumentBackpressure)->fitsLocked($request, $prepareOutput)) {
            return false;
        }
        DB::insert("INSERT INTO prc_storage_reservations(id,domain_id,work_id,attempt_id,operation_id,upload_intent_id,owner_token,generation,byte_upper_bound,phase,status,disk,object_key,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,'".StorageReservationStatus::Reserved->value."',?,?,clock_timestamp())", [$request->id->value, $request->domainId->value,
            $request->workId?->value, $request->attemptId?->value, $request->operationId?->value, $request->id->value,
            $request->ownerToken->value, $request->generation, $request->byteUpperBound, $request->phase->value, $request->disk, $request->objectKey()]);

        return true;
    }

    /** Single writer claim. A crash in writing retains the full charge until verified stop/cleanup. */
    public function beginWrite(StorageReservationRequest $request): void
    {
        $this->mutate($request, function (LedgerRow $row) use ($request): void {
            if ($row->string('status') !== StorageReservationStatus::Reserved->value) {
                throw new \LogicException('Upload already claimed; verify or reconcile instead of overwriting.');
            }
            DB::update("UPDATE prc_storage_reservations SET status='".StorageReservationStatus::Writing->value."' WHERE id=?", [$request->id->value]);
        });
    }

    public function finishWrite(StorageReservationRequest $request): void
    {
        $this->mutate($request, function (LedgerRow $row) use ($request): void {
            if ($row->string('status') !== StorageReservationStatus::Writing->value) {
                throw new \LogicException('Upload writer ownership changed.');
            }
            DB::update("UPDATE prc_storage_reservations SET status='".StorageReservationStatus::Staged->value."' WHERE id=?", [$request->id->value]);
        });
    }

    /** Idempotent writer stop acknowledgement. The reservation stays charged until verified cleanup. */
    public function finishStoppedWrite(StorageReservationRequest $request): void
    {
        $this->mutate($request, function (LedgerRow $row) use ($request): void {
            if (LedgerRow::one('SELECT 1 AS canonical FROM prc_document_blobs WHERE id=? OR (disk=? AND object_key=?)', [$request->id->value, $request->disk, $request->objectKey()]) !== null) {
                throw new \LogicException('Canonical blob reservation cannot be stopped as staging.');
            }
            if ($row->string('status') === StorageReservationStatus::Writing->value) {
                DB::update("UPDATE prc_storage_reservations SET status='".StorageReservationStatus::Staged->value."' WHERE id=?", [$request->id->value]);
            } elseif (! in_array($row->string('status'), [StorageReservationStatus::Staged->value, StorageReservationStatus::Cleaning->value, StorageReservationStatus::Cleaned->value], true)) {
                throw new \LogicException('Workspace stop acknowledgement has no writer.');
            }
        });
    }

    public function assertStaged(StorageReservationRequest $request): void
    {
        $row = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=?', [$request->id->value]) ?? throw new \LogicException('Missing reservation.');
        $this->assertIdentity($request, $row);
        if ($row->string('status') !== StorageReservationStatus::Staged->value) {
            throw new \LogicException('Object is not a stopped, staged upload.');
        }
    }

    public function assertIdentity(StorageReservationRequest $request, LedgerRow $row): void
    {
        if ($row->string('domain_id') !== $request->domainId->value || $row->string('owner_token') !== $request->ownerToken->value
            || $row->int('generation') !== $request->generation || $row->int('byte_upper_bound') !== $request->byteUpperBound
            || $row->string('phase') !== $request->phase->value || $row->string('disk') !== $request->disk
            || $row->string('object_key') !== $request->objectKey() || $row->string('upload_intent_id') !== $request->id->value
            || $row->nullableString('work_id') !== $request->workId?->value || $row->nullableString('attempt_id') !== $request->attemptId?->value
            || $row->nullableString('operation_id') !== $request->operationId?->value) {
            throw new \LogicException('Storage reservation identity changed.');
        }
    }

    /** @return list<StorageCleanupCandidate> */
    public function cleanupCandidates(?ProcessUuid $afterId = null, int $limit = 50): array
    {
        $storedUpload = self::STORED_UPLOAD;
        $operationOpen = OutboundOperationState::Open->value;
        $workRunning = WorkState::Running->value;
        $accountedStatuses = StorageReservationSql::ACCOUNTED;
        $rows = LedgerRow::all(
            "SELECT s.* FROM prc_storage_reservations s
             LEFT JOIN prc_process_work w ON w.id = s.work_id
             LEFT JOIN prc_outbound_operations o ON o.id = s.operation_id
             WHERE s.status IN ({$accountedStatuses})
               AND NOT EXISTS (SELECT 1 FROM prc_document_blobs b WHERE b.disk=s.disk AND b.object_key=s.object_key)
               AND (
                   (s.work_id IS NOT NULL AND (w.state<>'{$workRunning}' OR w.generation<>s.generation OR w.owner_token IS DISTINCT FROM s.owner_token))
                   OR (s.work_id IS NULL AND s.operation_id IS NOT NULL AND o.state IS DISTINCT FROM '{$operationOpen}')
                   OR (({$storedUpload}) AND clock_timestamp() >= s.created_at + make_interval(secs => ?))
               )
               AND (s.operation_id IS NULL OR o.state IS DISTINCT FROM '{$operationOpen}')
               AND (?::uuid IS NULL OR s.id>?::uuid)
             ORDER BY s.id LIMIT ?",
            [self::IMPORT_LEASE_SECONDS, $afterId?->value, $afterId?->value, max(1, min(100, $limit))],
        );

        return array_map(static fn (LedgerRow $row): StorageCleanupCandidate => new StorageCleanupCandidate(
            reservation: self::requestFromRow($row),
            writing: $row->string('status') === StorageReservationStatus::Writing->value,
        ), $rows);
    }

    /** @return list<StorageReservationRequest> */
    public function abandonedPrepareWrites(?ProcessUuid $afterId, int $limit): array
    {
        $workRunning = WorkState::Running->value;
        $stagePrepare = StageCode::Prepare->value;
        $storagePhasePrepare = StoragePhase::Prepare->value;
        $reservationWriting = StorageReservationStatus::Writing->value;
        $rows = LedgerRow::all(
            "SELECT s.* FROM prc_storage_reservations s
             JOIN prc_storage_domains d ON d.id=s.domain_id
             JOIN prc_process_work w ON w.id=s.work_id
             WHERE s.status='{$reservationWriting}' AND s.phase='{$storagePhasePrepare}' AND s.operation_id IS NULL
               AND d.domain_key=? AND s.disk=? AND w.stage='{$stagePrepare}' AND w.state<>'{$workRunning}'
               AND NOT EXISTS (SELECT 1 FROM prc_document_blobs b WHERE b.disk=s.disk AND b.object_key=s.object_key)
               AND (?::uuid IS NULL OR s.id>?::uuid)
             ORDER BY s.id LIMIT ?",
            [config()->string('documents.prepare.temporary_domain'), config()->string('documents.prepare.temporary_disk'),
                $afterId?->value, $afterId?->value, $limit],
        );

        return array_map(self::requestFromRow(...), $rows);
    }

    private static function requestFromRow(LedgerRow $row): StorageReservationRequest
    {
        return new StorageReservationRequest(
            id: new ProcessUuid($row->string('id')),
            domainId: new ProcessUuid($row->string('domain_id')),
            ownerToken: new ProcessUuid($row->string('owner_token')),
            generation: $row->int('generation'),
            byteUpperBound: $row->int('byte_upper_bound'),
            phase: StoragePhase::from($row->string('phase')),
            disk: $row->string('disk'),
            workId: self::uuid($row->nullableString('work_id')),
            attemptId: self::uuid($row->nullableString('attempt_id')),
            operationId: self::uuid($row->nullableString('operation_id')),
        );
    }

    private static function uuid(?string $value): ?ProcessUuid
    {
        return $value === null ? null : new ProcessUuid($value);
    }

    /** @param \Closure(LedgerRow): void $write */
    private function mutate(StorageReservationRequest $request, \Closure $write): void
    {
        $this->transactions->run(function () use ($request, $write): void {
            $this->lockDomains([$request->domainId]);
            $row = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=? FOR UPDATE', [$request->id->value]) ?? throw new \LogicException('Missing reservation.');
            $this->assertIdentity($request, $row);
            $write($row);
        });
    }

    public function reservation(StorageReservationRequest $reservation): LedgerRow
    {
        return LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])
            ?? throw new \LogicException('Missing reservation.');
    }

    public function lockReservationClaim(StorageReservationRequest $reservation): void
    {
        DB::selectOne(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            [ArtifactGcRepository::reservationClaimLockKey($reservation)],
        );
    }

    public function reservationStatus(StorageReservationRequest $reservation): ?string
    {
        return LedgerRow::one('SELECT status FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])?->string('status');
    }

    /** Cross-check ledger ownership so an unlocked file never frees a still-running work attempt or lease. */
    public function isLedgerOwnerActive(StorageReservationRequest $reservation): bool
    {
        if ($reservation->workId !== null) {
            return LedgerRow::one(
                "SELECT 1 FROM prc_process_work WHERE id = ? AND state = '".WorkState::Running->value."' AND generation = ? AND owner_token = ?",
                [$reservation->workId->value, $reservation->generation, $reservation->ownerToken->value],
            ) !== null;
        }

        if ($reservation->operationId !== null) {
            return LedgerRow::one(
                "SELECT 1 FROM prc_outbound_operations WHERE id = ? AND state = '".OutboundOperationState::Open->value."'",
                [$reservation->operationId->value],
            ) !== null;
        }

        return $this->storedUploadLeaseExpired(request: $reservation, graceSeconds: 0) === false;
    }

    public function writerAttempt(ProcessUuid $attemptId): ?LedgerRow
    {
        return LedgerRow::one("SELECT w.stage, clock_timestamp()::text AS db_now, a.finished_at,
            GREATEST(a.started_at, a.last_heartbeat_at, a.last_checkpoint_at) AS last_renewal,
            CASE WHEN w.state = '".WorkState::Running->value."' AND w.generation = a.generation THEN w.lease_until END AS lease_until
            FROM prc_process_attempts a JOIN prc_process_work w ON w.id = a.work_id WHERE a.id = ?", [$attemptId->value]);
    }

    public function repairLeaseExpired(string $claimedAt, int $margin): bool
    {
        return LedgerRow::one(
            'SELECT (clock_timestamp() >= ?::timestamptz + make_interval(secs => ?)) AS stopped',
            [$claimedAt, self::IMPORT_LEASE_SECONDS + $margin],
        )?->bool('stopped') === true;
    }
}
