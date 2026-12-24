<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Process\Diagnostics\RawArtifactRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\Storage;

/** Retired raw namespaces only. Canonical acquisition evidence remains pinned. */
final readonly class RawArtifactRetention
{
    public function __construct(private RawArtifactRepository $artifacts = new RawArtifactRepository) {}

    private const int ADVISORY_LOCK_MAX_ATTEMPTS = 25;

    private const int ADVISORY_LOCK_WAIT_US = 200_000;

    public function prune(int $limit, int $hours = 720, bool $dryRun = false): int
    {
        $rows = $this->artifacts->retired($limit, $hours);
        if ($dryRun) {
            return $rows->count();
        }
        $deleted = 0;
        foreach ($rows as $row) {
            if (! is_string($row->disk) || ! is_string($row->path) || ! str_starts_with($row->path, 'raw/')) {
                throw new \LogicException('Invalid retired raw artifact address.');
            }
            $diskName = $row->disk;
            $path = $row->path;
            $deleted += self::withAddress($diskName, $path, function () use ($row, $hours, $diskName, $path): int {
                // The producer shares this gate and refreshes last_seen_at before object I/O.
                $eligible = $this->artifacts->unchanged($row, $hours);
                if (! $eligible) {
                    return 0;
                }
                $disk = Storage::disk($diskName);
                if (! $disk->delete($path) && $disk->exists($path)) {
                    throw new \RuntimeException('Retired raw artifact deletion failed.');
                }

                return $this->artifacts->deleteUnchanged($row);
            });
        }

        return $deleted;
    }

    /** @template T
     * @param  \Closure(): T  $operation
     * @return T
     */
    public static function withAddress(string $disk, string $path, \Closure $operation): mixed
    {
        $key = $disk.':'.$path;
        // Session gate spans object I/O without opening a database transaction.
        $locked = false;
        for ($attempt = 0; $attempt < self::ADVISORY_LOCK_MAX_ATTEMPTS; $attempt++) {
            $row = RawArtifactRepository::tryLockAddress($key);
            if (is_object($row) && ($row->locked ?? false) === true) {
                $locked = true;
                break;
            }
            usleep(self::ADVISORY_LOCK_WAIT_US);
        }
        if (! $locked) {
            throw new DependencyUnavailable(Dependency::Database);
        }
        try {
            return $operation();
        } finally {
            try {
                RawArtifactRepository::unlockAddress($key);
            } catch (\Throwable $failure) {
                ProcessLog::dependencyUnavailable(Dependency::Database, $failure);
            }
        }
    }
}
