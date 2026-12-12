<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Workspace;

use App\Exceptions\Procurement\Document\ArtifactUnavailable;

/**
 * Cross-container advisory file lock backed by Linux VFS flock().
 *
 * Unlike /proc/$pid/stat checks, flock() works across distinct container PID
 * namespaces sharing a volume and is guaranteed to be released by the kernel on SIGKILL.
 */
final class WorkspaceLockHandle
{
    /** @var resource|null */
    private mixed $handle;

    /** @param resource $handle */
    private function __construct(
        mixed $handle,
        public readonly string $path,
    ) {
        $this->handle = $handle;
    }

    public static function acquire(string $lockPath): self
    {
        $handle = @fopen($lockPath, 'c+');
        if (! is_resource($handle)) {
            throw new ArtifactUnavailable('Workspace lock file unavailable.');
        }

        @chmod($lockPath, 0600);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new ArtifactUnavailable('Workspace lock is already held by an active writer.');
        }

        return new self($handle, $lockPath);
    }

    /**
     * Probes whether any open file description (in this or another container) holds LOCK_EX.
     * Fails closed (returns true) if an existing lock file cannot be opened.
     */
    public static function isLocked(string $lockPath): bool
    {
        clearstatcache(true, $lockPath);
        if (! is_file($lockPath)) {
            return false;
        }

        $handle = @fopen($lockPath, 'r+');
        if (! is_resource($handle)) {
            $handle = @fopen($lockPath, 'r');
        }
        if (! is_resource($handle)) {
            return true;
        }

        try {
            $acquired = flock($handle, LOCK_EX | LOCK_NB);
            if ($acquired) {
                flock($handle, LOCK_UN);
            }

            return ! $acquired;
        } finally {
            fclose($handle);
        }
    }

    public function release(bool $unlink = false): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        // On crash/destruction without explicit release, drop the lock without unlinking
        // so the reconciler observes an unlocked sentinel and cleans up durably.
        $this->release(unlink: false);
    }
}
