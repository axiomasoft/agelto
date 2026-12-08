<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

/** Local stop evidence, not lease expiry, controls release of converter tmp capacity. */
final readonly class PrepareWorkspace
{
    /** Bounded owner.json, php-finished and cleanup proof in addition to spool bytes. */
    public const int SPOOL_PROOF_BYTES = 1024;

    private const int S3_GRACE_SECONDS = 30;

    private WorkspaceLockPool $locks;

    private ProcessTransaction $transactions;

    public function __construct(
        private StorageCapacityRepository $capacity,
        private ArtifactGarbageCollector $gc,
        private ProcessPolicy $policy,
        ?WorkspaceLockPool $locks = null,
        ?ProcessTransaction $transactions = null,
    ) {
        $this->locks = $locks ?? new WorkspaceLockPool;
        $this->transactions = $transactions ?? new ProcessTransaction;
    }

    public function open(StorageReservationRequest $reservation): string
    {
        return $this->initialize(reservation: $reservation, directory: true);
    }

    public function beginStoredFileWrite(StorageReservationRequest $reservation): void
    {
        $this->initialize(reservation: $reservation, directory: false);
    }

    private function initialize(StorageReservationRequest $reservation, bool $directory): string
    {
        $disk = Storage::disk($reservation->disk);
        if ($reservation->phase !== StoragePhase::Prepare || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new \InvalidArgumentException('Local prepare workspace required.');
        }
        $key = $reservation->objectKey();
        $dir = $disk->path($key);
        $lockPath = $dir.'.lock';
        $cleanupOnFailure = true;
        $writing = false;
        try {
            if (! $disk->makeDirectory(dirname($key))) {
                throw new ArtifactUnavailable('Prepare workspace unavailable.');
            }
            // The parent survives workspace cleanup, so concurrent opens lock the same directory.
            $lock = @fopen(dirname($dir), 'r');
            if (! is_resource($lock)) {
                throw new ArtifactUnavailable('Prepare workspace initialization lock unavailable.');
            }
            try {
                if (! flock($lock, LOCK_EX | LOCK_NB)) {
                    throw new ArtifactUnavailable('Prepare workspace initialization lock unavailable.');
                }
                // Acquire cross-container VFS flock() first, then inspect reservation status before touching .owner.
                $this->locks->acquire($lockPath);
                $row = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])
                    ?? throw new \LogicException('Missing reservation.');
                $this->capacity->assertIdentity($reservation, $row);
                if ($row->string('status') !== 'reserved') {
                    $cleanupOnFailure = false;

                    throw new \LogicException('Upload already claimed; verify or reconcile instead of overwriting.');
                }
                if (! $directory) {
                    $this->capacity->assertStoredUploadLease($reservation);
                }
                $this->writeFileOwner($reservation, $dir.'.owner');
                $this->capacity->beginWrite($reservation);
                $writing = true;
                if ($directory) {
                    if (! $disk->makeDirectory($key)) {
                        throw new ArtifactUnavailable('Prepare workspace unavailable.');
                    }
                    if (! @rename($dir.'.owner', $dir.'/owner.json')) {
                        throw new ArtifactUnavailable('Workspace owner proof unavailable.');
                    }
                }
            } finally {
                fclose($lock);
            }
        } catch (\Throwable $failure) {
            $this->locks->release($lockPath, unlink: false);
            // No caller has the workspace path yet, so no tool or spool writer can still use it.
            if ($cleanupOnFailure) {
                try {
                    if ($writing) {
                        $this->capacity->finishStoppedWrite($reservation);
                    }
                    $this->gc->cleanup($reservation);
                } catch (\Throwable $cleanupFailure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
                }
            }

            throw $failure;
        }

        return $dir;
    }

    /** The handler has left its tool/copy chain; remaining work belongs only to the supervisor. */
    public function finish(StorageReservationRequest $reservation): bool
    {
        $dir = Storage::disk($reservation->disk)->path($reservation->objectKey());
        if (is_dir($dir) && file_put_contents($dir.'/php-finished', $reservation->id->value) === false) {
            return false;
        }
        $this->locks->release($dir.'.lock', unlink: false);

        return $this->cleanup($reservation);
    }

    /** Safe to retry after a PHP kill and wrapper deadline; active flock(), DB lease, or tool marker holds bytes. */
    public function cleanup(StorageReservationRequest $reservation): bool
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter || $reservation->phase !== StoragePhase::Prepare) {
            throw new \InvalidArgumentException('Local prepare workspace required.');
        }
        $dir = $disk->path($reservation->objectKey());
        $cleanupProof = $dir.'.cleanup';
        if (! is_file($dir.'/owner.json')) {
            if (is_dir($dir) || is_file($dir.'.owner')) {
                return $this->cleanupStoppedFile($reservation);
            }
            if (is_file($cleanupProof) && trim((string) file_get_contents($cleanupProof)) === $reservation->id->value) {
                $this->locks->release($dir.'.lock', unlink: false);
                $this->capacity->finishStoppedWrite($reservation);
            }

            // A missing proof cannot stop a writing reservation. A previously acknowledged stop
            // may finish cleanup after a crash, or replay after its proof has been deleted.
            return $this->gc->cleanup($reservation);
        }
        $owner = $this->readOwnerProof($dir.'/owner.json', ['reservation' => $reservation->id->value]);
        if ($owner === null) {
            return false;
        }
        $finished = is_file($dir.'/php-finished') && trim((string) file_get_contents($dir.'/php-finished')) === $reservation->id->value;
        if (! $finished && (WorkspaceLockHandle::isLocked($dir.'.lock') || $this->isLedgerOwnerActive($reservation))) {
            return false;
        }
        if ($this->hasActiveSupervisorTools($dir)) {
            return false;
        }
        foreach (glob($dir.'/tool-*') ?: [] as $path) {
            if (str_contains(basename($path), '.')) {
                continue;
            }
            try {
                $proof = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return false;
            }
            if (! is_array($proof) || ($proof['stopped'] ?? null) !== true) {
                return false;
            }
        }
        if (file_put_contents($cleanupProof, $reservation->id->value) === false) {
            return false;
        }
        if (! $disk->deleteDirectory($reservation->objectKey()) || $disk->exists($reservation->objectKey())) {
            return false;
        }
        $this->locks->release($dir.'.lock', unlink: false);
        $this->capacity->finishStoppedWrite($reservation);

        return $this->gc->cleanup($reservation);
    }

    /** @param  (\Closure(): void)|null  $heartbeat */
    public function cleanupOrStoppedFile(StorageReservationRequest $reservation, ?\Closure $heartbeat = null): bool
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return $this->cleanupRemoteWriter($reservation, $heartbeat);
        }
        $path = $disk->path($reservation->objectKey());
        if ($reservation->phase === StoragePhase::Prepare && (is_dir($path) || (! is_file($path) && ! is_file($path.'.owner')))) {
            return $this->cleanup($reservation);
        }

        return $this->cleanupStoppedFile($reservation);
    }

    /** Atomically acquire flock(), verify reservation is still 'reserved', write .owner, and claim 'writing'. */
    public function beginFileWrite(StorageReservationRequest $reservation): void
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $this->capacity->beginWrite($reservation);

            return;
        }
        $path = $disk->path($reservation->objectKey());
        $lockPath = $path.'.lock';
        $ownerPath = $path.'.owner';
        $wroteOwner = false;
        try {
            $this->transactions->run(function () use ($reservation, $disk, $lockPath, $ownerPath, &$wroteOwner): void {
                DB::selectOne(
                    'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                    [ArtifactGcRepository::reservationClaimLockKey($reservation)],
                );
                $row = LedgerRow::one('SELECT * FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])
                    ?? throw new \LogicException('Missing reservation.');
                $this->capacity->assertIdentity($reservation, $row);
                if ($row->string('status') !== 'reserved') {
                    throw new \LogicException('Upload already claimed; verify or reconcile instead of overwriting.');
                }
                if (! $disk->makeDirectory(dirname($reservation->objectKey()))) {
                    throw new ArtifactUnavailable('Local writer directory unavailable.');
                }
                $this->locks->acquire($lockPath);
                $this->writeFileOwner($reservation, $ownerPath);
                $wroteOwner = true;
                $this->capacity->beginWrite($reservation);
            });
        } catch (\Throwable $failure) {
            if ($wroteOwner && is_file($ownerPath)) {
                $status = LedgerRow::one('SELECT status FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])?->string('status');
                if ($status === 'reserved') {
                    @unlink($ownerPath);
                }
            }
            $this->locks->release($lockPath, unlink: false);

            throw $failure;
        }
    }

    public function recordFileWriter(StorageReservationRequest $reservation): void
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        if (! $disk->makeDirectory(dirname($reservation->objectKey()))) {
            throw new ArtifactUnavailable('Local writer directory unavailable.');
        }
        $path = $disk->path($reservation->objectKey());
        $this->locks->acquire($path.'.lock');
        try {
            if (is_file($path.'.owner')) {
                $status = LedgerRow::one('SELECT status FROM prc_storage_reservations WHERE id=?', [$reservation->id->value])?->string('status');
                if ($status === 'writing') {
                    throw new \LogicException('Upload already claimed; verify or reconcile instead of overwriting.');
                }
            }
            $this->writeFileOwner($reservation, $path.'.owner');
        } catch (\Throwable $failure) {
            $this->locks->release($path.'.lock', unlink: false);

            throw $failure;
        }
    }

    public function clearFileWriter(StorageReservationRequest $reservation): void
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $path = $disk->path($reservation->objectKey());
        if (! $this->locks->has($path.'.lock')) {
            return;
        }
        $ownerPath = $path.'.owner';
        if (is_file($ownerPath)) {
            @unlink($ownerPath);
        }
        $this->locks->release($path.'.lock');
    }

    /** Clean up a failed local file-spool initialization only when this caller exclusively holds the lock. */
    public function cleanupUnclaimedFileWrite(StorageReservationRequest $reservation): bool
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return false;
        }
        $path = $disk->path($reservation->objectKey());
        $lockPath = $path.'.lock';
        $parent = dirname($path);
        clearstatcache(true, $parent);
        if (! is_dir($parent)) {
            if ($this->gc->beginReservedCleanup($reservation, static function () use ($parent): bool {
                clearstatcache(true, $parent);

                return ! is_dir($parent);
            })) {
                return $this->gc->cleanup($reservation);
            }
            clearstatcache(true, $parent);
            if (! is_dir($parent)) {
                return false;
            }
        }
        if (WorkspaceLockHandle::isLocked($lockPath)) {
            return false;
        }
        try {
            $lock = WorkspaceLockHandle::acquire($lockPath);
        } catch (ArtifactUnavailable) {
            return false;
        }
        try {
            if (! $this->gc->beginReservedCleanup($reservation)) {
                return false;
            }
        } finally {
            $lock->release(unlink: false);
        }

        return $this->gc->cleanup($reservation);
    }

    public function cleanupStoppedFile(StorageReservationRequest $reservation): bool
    {
        $disk = Storage::disk($reservation->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return false;
        }
        $path = $disk->path($reservation->objectKey());
        $ownerPath = $path.'.owner';
        $cleanupProof = $path.'.cleanup';
        if (is_file($cleanupProof) && trim((string) file_get_contents($cleanupProof)) === $reservation->id->value) {
            if ((is_file($path) && ! @unlink($path)) || (is_file($ownerPath) && ! @unlink($ownerPath)) || is_file($path) || is_file($ownerPath)) {
                return false;
            }
            $this->locks->release($path.'.lock', unlink: false);
            $this->capacity->finishStoppedWrite($reservation);

            return $this->gc->cleanup($reservation);
        }
        $rawProof = null;
        $owner = $this->readOwnerProof($ownerPath, [
            'reservation' => $reservation->id->value,
            'owner_token' => $reservation->ownerToken->value,
            'generation' => $reservation->generation,
            'key' => $reservation->objectKey(),
        ], $rawProof);
        if ($owner === null || WorkspaceLockHandle::isLocked($path.'.lock') || $this->isLedgerOwnerActive($reservation)) {
            return false;
        }
        // The owner may have published owner.json and started tools before it stopped.
        if (@file_get_contents($ownerPath) !== $rawProof) {
            return false;
        }
        if (file_put_contents($cleanupProof, $reservation->id->value) === false) {
            return false;
        }
        if ((is_file($path) && ! @unlink($path)) || (is_file($ownerPath) && ! @unlink($ownerPath)) || is_file($path) || is_file($ownerPath)) {
            return false;
        }
        $this->locks->release($path.'.lock', unlink: false);
        $this->capacity->finishStoppedWrite($reservation);

        return $this->gc->cleanup($reservation);
    }

    public function recordRepairWriter(BlobReference $blob): void
    {
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $path = $disk->path($blob->objectKey);
        $lockPath = $path.'.repair-lock';
        $this->locks->acquire($lockPath);
        $owner = [
            'blob' => $blob->id->value,
            'key' => $blob->objectKey,
            'pid' => $this->pid(),
            'lock' => basename($lockPath),
        ];
        if (@file_put_contents($path.'.repair-owner', json_encode($owner, JSON_THROW_ON_ERROR)) === false) {
            $this->locks->release($lockPath, unlink: true);

            throw new ArtifactUnavailable('Canonical repair owner proof unavailable.');
        }
    }

    public function clearRepairWriter(BlobReference $blob): void
    {
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $path = $disk->path($blob->objectKey);
        $lockPath = $path.'.repair-lock';
        if (! $this->locks->has($lockPath) && ! $this->repairWriterStopped($blob)) {
            return;
        }
        $ownerPath = $path.'.repair-owner';
        if (is_file($ownerPath)) {
            @unlink($ownerPath);
        }
        $this->locks->release($lockPath);
    }

    /** Acquire repair flock() without overwriting existing .repair-owner proof (used during recovery). */
    public function acquireRepairLock(BlobReference $blob): void
    {
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $this->locks->acquire($disk->path($blob->objectKey).'.repair-lock');
    }

    /** Release repair flock() after an unconfirmed write while keeping .repair-owner proof for reconciliation. */
    public function releaseRepairLock(BlobReference $blob): void
    {
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $this->locks->release($disk->path($blob->objectKey).'.repair-lock', unlink: false);
    }

    public function repairWriterStopped(BlobReference $blob): bool
    {
        $disk = Storage::disk($blob->disk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return false;
        }
        $path = $disk->path($blob->objectKey);
        $owner = $this->readOwnerProof($path.'.repair-owner', [
            'blob' => $blob->id->value,
            'key' => $blob->objectKey,
        ]);

        return $owner !== null && ! WorkspaceLockHandle::isLocked($path.'.repair-lock');
    }

    /**
     * @param  array<string, int|string>  $expectedFields
     * @return array{pid: int}|null
     */
    private function readOwnerProof(string $path, array $expectedFields = [], ?string &$rawProof = null): ?array
    {
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            $owner = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($owner) || ! is_int($owner['pid'] ?? null)) {
            return null;
        }
        foreach ($expectedFields as $field => $expected) {
            if (($owner[$field] ?? null) !== $expected) {
                return null;
            }
        }
        $rawProof = $raw;

        return ['pid' => $owner['pid']];
    }

    /** Cross-check ledger ownership so an unlocked file never frees a still-running work attempt or lease. */
    private function isLedgerOwnerActive(StorageReservationRequest $reservation): bool
    {
        if ($reservation->workId !== null) {
            return LedgerRow::one(
                "SELECT 1 FROM prc_process_work WHERE id = ? AND state = 'running' AND generation = ? AND owner_token = ?",
                [$reservation->workId->value, $reservation->generation, $reservation->ownerToken->value],
            ) !== null;
        }

        if ($reservation->operationId !== null) {
            return LedgerRow::one(
                "SELECT 1 FROM prc_outbound_operations WHERE id = ? AND state = 'open'",
                [$reservation->operationId->value],
            ) !== null;
        }

        return $this->capacity->storedUploadLeaseExpired(request: $reservation, graceSeconds: 0) === false;
    }

    // --- Remote S3 lease-margin checks ---

    /** @param  (\Closure(): void)|null  $heartbeat */
    private function cleanupRemoteWriter(StorageReservationRequest $reservation, ?\Closure $heartbeat = null): bool
    {
        $stopped = $reservation->attemptId !== null
            ? $this->remoteWriterStopped($reservation->disk, $reservation->attemptId)
            : $this->remoteStoredUploadStopped($reservation);
        if (! $stopped) {
            return false;
        }
        $this->capacity->finishStoppedWrite($reservation);

        return $this->gc->cleanup($reservation, $heartbeat);
    }

    public function remoteWriterStopped(string $disk, ProcessUuid $attemptId): bool
    {
        $margin = $this->remoteStopMargin($disk);
        if ($margin === null) {
            return false;
        }

        $attempt = LedgerRow::one("SELECT w.stage, clock_timestamp()::text AS db_now, a.finished_at,
            GREATEST(a.started_at, a.last_heartbeat_at, a.last_checkpoint_at) AS last_renewal,
            CASE WHEN w.state = 'running' AND w.generation = a.generation THEN w.lease_until END AS lease_until
            FROM prc_process_attempts a JOIN prc_process_work w ON w.id = a.work_id WHERE a.id = ?", [$attemptId->value]);
        if ($attempt === null) {
            return false;
        }
        $lease = $attempt->nullableString('lease_until');
        $finished = $attempt->nullableString('finished_at');
        $stageLease = $this->policy->leaseSeconds(StageCode::from($attempt->string('stage')));
        $until = $lease === null
            ? (new \DateTimeImmutable($attempt->string('last_renewal')))->modify("+{$stageLease} seconds")
            : new \DateTimeImmutable($lease);
        if ($finished !== null) {
            $until = max($until, new \DateTimeImmutable($finished));
        }

        return new \DateTimeImmutable($attempt->string('db_now')) >= $until->modify("+{$margin} seconds");
    }

    public function remoteStoredRepairStopped(string $disk, string $claimedAt): bool
    {
        $margin = $this->remoteStopMargin($disk);
        if ($margin === null) {
            return false;
        }

        return LedgerRow::one(
            'SELECT (clock_timestamp() >= ?::timestamptz + make_interval(secs => ?)) AS stopped',
            [$claimedAt, StorageCapacityRepository::IMPORT_LEASE_SECONDS + $margin],
        )?->bool('stopped') === true;
    }

    public static function directoryHasActiveTools(string $dir): bool
    {
        foreach (glob($dir.'/*.lock') ?: [] as $lockFile) {
            if (WorkspaceLockHandle::isLocked($lockFile)) {
                return true;
            }
        }
        foreach (glob($dir.'/*.stopped') ?: [] as $stopFile) {
            try {
                $proof = json_decode((string) @file_get_contents($stopFile), true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return true;
            }
            if (! is_array($proof) || ($proof['stopped'] ?? null) !== true) {
                return true;
            }
        }
        $currentPidNs = self::currentPidNamespace();
        foreach (glob($dir.'/*.active') ?: [] as $activeFile) {
            if (WorkspaceLockHandle::isLocked($activeFile)) {
                return true;
            }
            $raw = @file_get_contents($activeFile);
            if ($raw === false) {
                return true;
            }
            $trimmed = trim($raw);
            $pairedLock = preg_replace('/\.active$/', '.lock', $activeFile);
            $pairedStop = preg_replace('/\.active$/', '.stopped', $activeFile);
            if (! is_string($pairedLock) || ! is_string($pairedStop)) {
                return true;
            }
            if (! is_file($pairedLock) && $trimmed === 'starting') {
                continue;
            }
            if ($trimmed === 'unconfirmed') {
                return true;
            }
            if (is_file($pairedStop)) {
                continue;
            }
            try {
                $meta = json_decode($trimmed, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $meta = null;
            }
            if (is_array($meta)
                && ($meta['state'] ?? null) === 'supervised'
                && is_string($meta['pid_ns'] ?? null)
                && is_int($meta['supervisor_pid'] ?? null)
                && $meta['supervisor_pid'] > 0
                && $currentPidNs !== null
                && $meta['pid_ns'] === $currentPidNs) {
                $supervisorDead = self::isProcessDead($meta['supervisor_pid']);
                $pgid = $meta['pgid'] ?? null;
                $groupDead = $pgid === null || (is_int($pgid) && $pgid > 0 && self::isProcessGroupDead($pgid));
                if ($supervisorDead && $groupDead) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    private function hasActiveSupervisorTools(string $dir): bool
    {
        return self::directoryHasActiveTools($dir);
    }

    private static function currentPidNamespace(): ?string
    {
        $link = @readlink('/proc/self/ns/pid');

        return is_string($link) ? $link : null;
    }

    private static function isProcessDead(int $pid): bool
    {
        if (! function_exists('posix_kill')) {
            return false;
        }
        if (! posix_kill($pid, 0)) {
            return posix_get_last_error() === 3;
        }
        $stat = self::readProcStat("/proc/{$pid}/stat");

        return $stat !== null && in_array($stat['state'], ['Z', 'X'], strict: true);
    }

    private static function isProcessGroupDead(int $pgid): bool
    {
        if (! function_exists('posix_kill')) {
            return false;
        }
        if (! posix_kill(-$pgid, 0)) {
            return posix_get_last_error() === 3;
        }
        if (! is_dir('/proc/self')) {
            return false;
        }
        $stats = glob('/proc/[0-9]*/stat');
        if ($stats === false) {
            return false;
        }
        foreach ($stats as $path) {
            $stat = self::readProcStat($path);
            if ($stat !== null && $stat['pgrp'] === $pgid && ! in_array($stat['state'], ['Z', 'X'], strict: true)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{state: string, pgrp: int}|null */
    private static function readProcStat(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            return null;
        }
        $closeParen = strrpos($raw, ')');
        if ($closeParen === false) {
            return null;
        }
        $rest = preg_split('/\s+/', trim(substr($raw, $closeParen + 1)));
        if (! is_array($rest) || count($rest) < 3 || ! is_numeric($rest[2])) {
            return null;
        }

        return ['state' => $rest[0], 'pgrp' => (int) $rest[2]];
    }

    private function remoteStoredUploadStopped(StorageReservationRequest $reservation): bool
    {
        $margin = $this->remoteStopMargin($reservation->disk);

        return $margin !== null && $this->capacity->storedUploadLeaseExpired(request: $reservation, graceSeconds: $margin) === true;
    }

    private function remoteStopMargin(string $disk): ?int
    {
        $timeout = config("filesystems.disks.{$disk}.http.timeout");
        if (config("filesystems.disks.{$disk}.driver") !== 's3' || (! is_float($timeout) && ! is_int($timeout)) || ! is_finite($timeout) || $timeout <= 0) {
            return null;
        }

        return (int) ceil($timeout) + self::S3_GRACE_SECONDS;
    }

    private function writeFileOwner(StorageReservationRequest $reservation, string $path): void
    {
        $proof = json_encode([
            'reservation' => $reservation->id->value,
            'owner_token' => $reservation->ownerToken->value,
            'generation' => $reservation->generation,
            'key' => $reservation->objectKey(),
            'pid' => $this->pid(),
            'lock' => basename($reservation->objectKey()).'.lock',
        ], JSON_THROW_ON_ERROR);
        if (@file_put_contents($path, $proof) !== strlen($proof)) {
            throw new ArtifactUnavailable('Local writer owner proof unavailable.');
        }
    }

    private function pid(): int
    {
        $pid = getmypid();

        return $pid === false ? throw new \RuntimeException('Local process identity unavailable.') : $pid;
    }
}
