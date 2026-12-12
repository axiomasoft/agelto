<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Workspace;

/** Instance-scoped registry keeping acquired WorkspaceLockHandle descriptors open for a writer's lifetime. */
final class WorkspaceLockPool
{
    /** @var array<string, WorkspaceLockHandle> */
    private array $handles = [];

    public function acquire(string $lockPath): WorkspaceLockHandle
    {
        if (isset($this->handles[$lockPath])) {
            return $this->handles[$lockPath];
        }

        return $this->handles[$lockPath] = WorkspaceLockHandle::acquire($lockPath);
    }

    public function has(string $lockPath): bool
    {
        return isset($this->handles[$lockPath]);
    }

    public function release(string $lockPath, bool $unlink = false): void
    {
        if (isset($this->handles[$lockPath])) {
            $this->handles[$lockPath]->release(unlink: false);
            unset($this->handles[$lockPath]);
        }
    }

    public function __destruct()
    {
        foreach ($this->handles as $handle) {
            $handle->release(unlink: false);
        }
        $this->handles = [];
    }
}
