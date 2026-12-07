<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Enums\Procurement\Document\ArtifactDeletionState;
use App\Enums\Procurement\Document\StoragePhase;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Support\Database\TransactionGuard;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

final readonly class ArtifactGarbageCollector
{
    private const int MAX_RECONCILE_S3_TIMEOUT_SECONDS = 10;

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
        $disk = $this->boundedDisk($blob->disk);
        $heartbeat?->__invoke();
        $deleted = $disk->delete($blob->objectKey);
        $heartbeat?->__invoke();
        if (! $deleted || $disk->exists($blob->objectKey)) {
            $heartbeat?->__invoke();

            return false;
        }
        $heartbeat?->__invoke();

        return $this->artifacts->finishDeletion($deletion);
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
        $disk = $this->boundedDisk($reservation->disk);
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
        if ($local && $reservation->phase === StoragePhase::Prepare && is_dir($disk->path($reservation->objectKey()))
            && ! $disk->deleteDirectory($reservation->objectKey())) {
            return false;
        }
        $deleted = $disk->delete($reservation->objectKey());
        $heartbeat?->__invoke();
        if (! $deleted || $disk->exists($reservation->objectKey())) {
            $heartbeat?->__invoke();

            return false;
        }
        $heartbeat?->__invoke();
        if ($reservation->phase === StoragePhase::Prepare) {
            $proof = $reservation->objectKey().'.cleanup';
            $proofDeleted = $disk->delete($proof);
            $heartbeat?->__invoke();
            if (! $proofDeleted || $disk->exists($proof)) {
                $heartbeat?->__invoke();

                return false;
            }
            $heartbeat?->__invoke();
        }
        if ($local) {
            foreach (['.cleanup', '.owner'] as $suffix) {
                $sidecar = $disk->path($reservation->objectKey()).$suffix;
                if (is_file($sidecar) && (! @unlink($sidecar) || is_file($sidecar))) {
                    return false;
                }
            }
        }
        $this->artifacts->finishCleanup($reservation);

        return true;
    }

    /** Bounds uninterrupted S3 GC HTTP calls strictly below daemon liveness TTL with zero SDK retries. */
    private function boundedDisk(string $diskName): Filesystem
    {
        $disk = Storage::disk($diskName);
        if (! $disk instanceof AwsS3V3Adapter) {
            return $disk;
        }
        $config = $disk->getConfig();
        $rawLive = config('process.daemons.live_seconds', 30);
        $liveSeconds = is_numeric($rawLive) ? (int) $rawLive : 30;
        $maxTimeout = max(1, min(self::MAX_RECONCILE_S3_TIMEOUT_SECONDS, $liveSeconds - 1));
        $http = is_array($config['http'] ?? null) ? $config['http'] : [];
        $currentTimeout = $http['timeout'] ?? null;
        $timeout = is_numeric($currentTimeout) && (float) $currentTimeout > 0
            ? min((float) $currentTimeout, (float) $maxTimeout)
            : (float) $maxTimeout;
        $connectTimeout = is_numeric($http['connect_timeout'] ?? null) && (float) $http['connect_timeout'] > 0
            ? min((float) $http['connect_timeout'], $timeout)
            : min(5.0, $timeout);

        return Storage::build([
            ...$config,
            'http' => [...$http, 'connect_timeout' => $connectTimeout, 'timeout' => $timeout],
            'retries' => 0,
        ]);
    }
}
