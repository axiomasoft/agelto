<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Process\Contracts\HeartbeatReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Closure;

/** Object I/O stays outside DB locks. A dead lease alone never releases uncertain tool bytes. */
final class DocumentStorageReconciler implements HeartbeatReconcileCategory
{
    private const int RESERVATION_BATCH = 50;

    private const int BLOB_BATCH = 25;

    private const int SOURCE_RECOVERY_BATCH = 50;

    private ?ProcessUuid $cursor = null;

    private ?ProcessUuid $repairCursor = null;

    private ?string $blobVerifiedAtCursor = null;

    private ?ProcessUuid $blobIdCursor = null;

    private ?ProcessUuid $sourceRecoveryCursor = null;

    public function __construct(
        private readonly PrepareWorkspace $workspace,
        private readonly ArtifactGarbageCollector $gc,
        private readonly ArtifactRepairRepository $repairs,
        private readonly ArtifactGcRepository $gcRepository,
        private readonly BlobStore $blobs,
        private readonly StorageCapacityRepository $capacity,
        private readonly DocumentRevalidator $revalidator,
    ) {}

    public function name(): string
    {
        return 'document_storage_cleanup';
    }

    public function reconcile(?Closure $heartbeat = null): int
    {
        return $this->reconcileWithHeartbeat($heartbeat);
    }

    /**
     * @param  (Closure(): void)|null  $heartbeat
     */
    public function reconcileWithHeartbeat(?Closure $heartbeat = null): int
    {
        $rows = $this->capacity->cleanupCandidates(afterId: $this->cursor, limit: self::RESERVATION_BATCH);
        if ($rows === [] && $this->cursor !== null) {
            $this->cursor = null;
            $rows = $this->capacity->cleanupCandidates(limit: self::RESERVATION_BATCH);
        }
        if ($rows === []) {
            $this->cursor = null;
        }
        $cleaned = 0;
        $firstFailure = null;
        foreach ($rows as $candidate) {
            $heartbeat?->__invoke();
            $reservation = $candidate->reservation;
            $this->cursor = $reservation->id;
            $heartbeat?->__invoke();
            try {
                $cleaned += (int) ($candidate->writing
                    ? $this->workspace->cleanupOrStoppedFile($reservation, $heartbeat)
                    : $this->gc->cleanup($reservation, $heartbeat));
            } catch (\LogicException $invariant) {
                throw $invariant;
            } catch (\Throwable $failure) {
                $firstFailure ??= $failure;
                ProcessLog::daemonError('reconcile', 'document_storage_reservation_cleanup_failed', $failure, [
                    'reservation_id' => $reservation->id->value,
                    'disk' => $reservation->disk,
                ]);
            }
        }
        if (count($rows) < self::RESERVATION_BATCH) {
            $this->cursor = null;
        }

        $repairs = $this->repairs->repairCandidates(afterId: $this->repairCursor, limit: self::BLOB_BATCH);
        if ($repairs === [] && $this->repairCursor !== null) {
            $this->repairCursor = null;
            $repairs = $this->repairs->repairCandidates(limit: self::BLOB_BATCH);
        }
        foreach ($repairs as $blob) {
            $heartbeat?->__invoke();
            $this->repairCursor = $blob->id;
            $heartbeat?->__invoke();
            try {
                $cleaned += (int) $this->blobs->recoverStoppedRepair($blob, $heartbeat);
                $heartbeat?->__invoke();
            } catch (\LogicException $invariant) {
                throw $invariant;
            } catch (\Throwable $failure) {
                $firstFailure ??= $failure;
                ProcessLog::daemonError('reconcile', 'document_storage_repair_recovery_failed', $failure, [
                    'blob_id' => $blob->id->value,
                    'disk' => $blob->disk,
                ]);
            }
        }
        if (count($repairs) < self::BLOB_BATCH) {
            $this->repairCursor = null;
        }

        $candidates = $this->gcRepository->unreferencedBatch(graceSeconds: ArtifactGcRepository::ORPHAN_GRACE_SECONDS, limit: self::BLOB_BATCH,
            afterVerifiedAt: $this->blobVerifiedAtCursor, afterId: $this->blobIdCursor);
        if ($candidates === [] && $this->blobIdCursor !== null) {
            $this->blobVerifiedAtCursor = null;
            $this->blobIdCursor = null;
            $candidates = $this->gcRepository->unreferencedBatch(graceSeconds: ArtifactGcRepository::ORPHAN_GRACE_SECONDS, limit: self::BLOB_BATCH);
        }
        foreach ($candidates as $candidate) {
            $heartbeat?->__invoke();
            $blob = $candidate->blob;
            $this->blobVerifiedAtCursor = $candidate->verifiedAt;
            $this->blobIdCursor = $blob->id;
            $heartbeat?->__invoke();
            try {
                $mark = $this->gcRepository->markDeletion($blob, ArtifactGcRepository::ORPHAN_GRACE_SECONDS);
                $heartbeat?->__invoke();
                if ($mark !== null && $this->gc->deleteMarked($mark, $heartbeat)) {
                    $cleaned++;
                }
                $heartbeat?->__invoke();
            } catch (\LogicException $invariant) {
                throw $invariant;
            } catch (\Throwable $failure) {
                $firstFailure ??= $failure;
                ProcessLog::daemonError('reconcile', 'document_storage_blob_cleanup_failed', $failure, [
                    'blob_id' => $blob->id->value,
                    'disk' => $blob->disk,
                ]);
            }
        }
        if (count($candidates) < self::BLOB_BATCH) {
            $this->blobVerifiedAtCursor = null;
            $this->blobIdCursor = null;
        }
        try {
            $cleaned += $this->revalidator->recoverPreparationSources(
                heartbeat: $heartbeat,
                cursor: $this->sourceRecoveryCursor,
                limit: self::SOURCE_RECOVERY_BATCH,
            );
        } catch (\LogicException $invariant) {
            throw $invariant;
        } catch (\Throwable $failure) {
            $firstFailure ??= $failure;
            ProcessLog::daemonError('reconcile', 'document_source_recovery_failed', $failure);
        }
        if ($firstFailure !== null) {
            throw $firstFailure;
        }

        return $cleaned;
    }
}
