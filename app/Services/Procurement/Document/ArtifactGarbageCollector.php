<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Enums\Procurement\Document\ArtifactDeletionState;
use App\Enums\Procurement\Document\StoragePhase;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Services\Procurement\Document\Workspace\WorkspaceLockHandle;
use App\Support\Database\TransactionGuard;
use Illuminate\Contracts\Filesystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

final readonly class ArtifactGarbageCollector
{
    public function __construct(private ArtifactGcRepository $artifacts) {}

    /**
     * Replaying a mark after crash is safe; references cannot be acquired while it is marked.
     *
     * @param  (\Closure(): void)|null  $heartbeat
     */
    public function deleteMarked(BlobDeletion $deletion, ?\Closure $heartbeat = null): bool
    {
        TransactionGuard::forbidActive('Artifact deletion');
        $heartbeat?->__invoke();
        $state = $this->artifacts->deletionState($deletion);
        $heartbeat?->__invoke();
        if ($state !== ArtifactDeletionState::Ready) {
            return $state === ArtifactDeletionState::Deleted;
        }
        $blob = $deletion->blob;
        $disk = GarbageCollectionDisk::for($blob->disk);
        $heartbeat?->__invoke();
        try {
            $deleted = $disk->delete($blob->objectKey);
            $heartbeat?->__invoke();
            if (! $deleted || $disk->exists($blob->objectKey)) {
                return false;
            }
        } finally {
            $heartbeat?->__invoke();
        }
        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $path = $disk->path($blob->objectKey);
            foreach (['.owner', '.lock', '.repair-owner', '.repair-lock'] as $suffix) {
                $sidecar = $path.$suffix;
                if (is_file($sidecar)) {
                    @unlink($sidecar);
                }
            }
            $parentDir = dirname($path);
            if (basename($parentDir) === $blob->id->value && is_dir($parentDir)) {
                @rmdir($parentDir);
            }
        }

        return $this->artifacts->finishDeletion($deletion);
    }

    /** @param  (\Closure(): bool)|null  $canCleanup */
    public function beginReservedCleanup(StorageReservationRequest $reservation, ?\Closure $canCleanup = null): bool
    {
        TransactionGuard::forbidActive('Artifact deletion');

        return $this->artifacts->beginReservedCleanup($reservation, $canCleanup);
    }

    /**
     * Running/uncertain writer and transferred original are never cleaned via reservation expiry.
     *
     * @param  (\Closure(): void)|null  $heartbeat
     */
    public function cleanup(StorageReservationRequest $reservation, ?\Closure $heartbeat = null): bool
    {
        TransactionGuard::forbidActive('Artifact deletion');
        $heartbeat?->__invoke();
        if (! $this->artifacts->beginCleanup($reservation)) {
            return false;
        }
        $disk = GarbageCollectionDisk::for($reservation->disk);
        $local = $disk->getAdapter() instanceof LocalFilesystemAdapter;
        if ($local && $reservation->phase === StoragePhase::Prepare) {
            $parent = dirname($disk->path($reservation->objectKey()));
            // The cleaning status now fences any new initializer. Wait for the existing one to leave.
            clearstatcache(true, $parent);
            if (is_dir($parent)) {
                $lock = @fopen($parent, 'r');
                if (! is_resource($lock)) {
                    return false;
                }
                try {
                    return flock($lock, LOCK_EX | LOCK_NB) && $this->deleteReservation($disk, $reservation, local: true, heartbeat: $heartbeat);
                } finally {
                    fclose($lock);
                }
            }
        }

        return $this->deleteReservation($disk, $reservation, $local, $heartbeat);
    }

    /** @param  (\Closure(): void)|null  $heartbeat */
    private function deleteReservation(Filesystem $disk, StorageReservationRequest $reservation, bool $local, ?\Closure $heartbeat = null): bool
    {
        $heartbeat?->__invoke();
        try {
            if ($local && WorkspaceLockHandle::isLocked($disk->path($reservation->objectKey()).'.lock')) {
                return false;
            }
            if ($local && $reservation->phase === StoragePhase::Prepare && is_dir($disk->path($reservation->objectKey()))) {
                $dirDeleted = $disk->deleteDirectory($reservation->objectKey());
                $heartbeat?->__invoke();
                if (! $dirDeleted) {
                    return false;
                }
            }
            $deleted = $disk->delete($reservation->objectKey());
            $heartbeat?->__invoke();
            if (! $deleted || $disk->exists($reservation->objectKey())) {
                return false;
            }
            $heartbeat?->__invoke();
            if ($reservation->phase === StoragePhase::Prepare) {
                $proof = $reservation->objectKey().'.cleanup';
                $proofDeleted = $disk->delete($proof);
                $heartbeat?->__invoke();
                if (! $proofDeleted || $disk->exists($proof)) {
                    return false;
                }
            }
        } finally {
            $heartbeat?->__invoke();
        }
        if ($local) {
            $path = $disk->path($reservation->objectKey());
            foreach (['.cleanup', '.owner', '.lock'] as $suffix) {
                $sidecar = $path.$suffix;
                if (is_file($sidecar) && (! @unlink($sidecar) || is_file($sidecar))) {
                    return false;
                }
            }
            $parentDir = dirname($path);
            if (basename($parentDir) === $reservation->id->value && is_dir($parentDir)) {
                @rmdir($parentDir);
            }
        }
        $this->artifacts->finishCleanup($reservation);

        return true;
    }
}
