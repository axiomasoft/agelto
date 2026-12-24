<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use App\Services\Procurement\Document\Retention\RetentionPlatforms;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Database\SqlRow;
use DateTimeImmutable;
use Generator;
use Illuminate\Support\Facades\Cache;

final readonly class BlobSweep
{
    public function __construct(
        private BlobRetentionRepository $documents,
        private ArtifactGcRepository $artifacts,
        private StorageCapacityRepository $capacity,
        private ProcessTransaction $transactions,
    ) {}

    /** @return Generator<int,BlobRetentionCandidate|BlobReference> */
    public function candidates(BlobRetentionPolicy $policy, int $grace, int $limit, bool $apply, ?CleanupBudget $budget): Generator
    {
        $platform = RetentionPlatforms::configured()->cursorKey();
        $key = 'cleanup.blobs.'.$platform.'.'.$policy->mode->value;
        $scan = $limit === PHP_INT_MAX ? PHP_INT_MAX : max(10, $limit * 2);
        $originals = $this->originals($policy, $platform, $key, $scan, $apply, $budget);
        $orphans = $this->orphans($grace, $key, $scan, $apply, $budget);

        $orphanFirst = $limit === 1 && Cache::get($key.'.turn') === 'orphan';
        if ($apply && $limit === 1) {
            Cache::put($key.'.turn', $orphanFirst ? 'original' : 'orphan', 86400);
        }
        $quota = self::orphanQuota($limit, $orphanFirst);
        if ($quota === 0) {
            yield from $originals;
            yield from $orphans;

            return;
        }

        // Не выбираем следующую строку очереди, пока её квота занята соседом.
        foreach ($orphans as $orphan) {
            yield $orphan;
            if (--$quota === 0) {
                yield from $originals;
            }
        }
        if ($quota > 0) {
            yield from $originals;
        }
    }

    public static function orphanQuota(int $limit, bool $orphanFirst): int
    {
        return $limit === 1 ? (int) $orphanFirst : (int) ceil($limit / 5);
    }

    /** @return Generator<int,BlobRetentionCandidate> */
    private function originals(BlobRetentionPolicy $policy, string $platform, string $key, int $scan, bool $apply, ?CleanupBudget $budget): Generator
    {
        $cursor = RetentionCursor::originals($platform, $policy->mode);
        $start = $scan === PHP_INT_MAX ? 0 : $cursor->position();
        $upper = $apply ? filter_var(Cache::get($key.'.upper'), FILTER_VALIDATE_INT) : null;
        if (! is_int($upper)) {
            $upper = SqlRow::one('SELECT coalesce(max(id),0) AS id FROM prc_documents')?->int('id') ?? 0;
            if ($apply) {
                Cache::put($key.'.upper', $upper, 86400);
            }
        }

        foreach ($this->documents->scan($policy, $start, $scan) as $id => $candidate) {
            if ($budget !== null && $budget->stopReason() !== null) {
                return;
            }
            // scan() сам переходит в начало. Здесь это граница следующего оборота.
            if ($id <= $start || $id > $upper) {
                break;
            }
            if ($apply) {
                $cursor->advance($id === $upper ? 0 : $id);
                if ($id === $upper) {
                    Cache::forget($key.'.upper');
                }
            }
            if ($candidate !== null) {
                yield $candidate;
            }
            if (--$scan === 0 || $id === $upper) {
                return;
            }
        }
        if ($apply) {
            $cursor->advance(0);
            Cache::forget($key.'.upper');
        }
    }

    /** @return Generator<int,BlobReference> */
    private function orphans(int $grace, string $key, int $scan, bool $apply, ?CleanupBudget $budget): Generator
    {
        $key .= '.orphans';
        $saved = $scan === PHP_INT_MAX ? null : Cache::get($key);
        $at = $id = null;
        if (is_array($saved) && is_string($saved['at'] ?? null) && is_string($saved['id'] ?? null) && is_string($saved['end'] ?? null)) {
            $at = $saved['at'];
            $id = new ProcessUuid($saved['id']);
            $end = $saved['end'];
        } else {
            // Исключающая верхняя граница по времени БД, включая все UUID до неё.
            $end = SqlRow::one("SELECT statement_timestamp() - (? * interval '1 second') AS cutoff", [$grace])?->string('cutoff')
                ?? throw new \LogicException('Missing orphan cutoff');
        }
        $cutoff = new DateTimeImmutable($end);
        while ($scan > 0) {
            if ($budget !== null && $budget->stopReason() !== null) {
                return;
            }
            $size = min(100, $scan);
            $batch = $this->artifacts->unreferencedBatch($grace, $size, $at, $id);
            foreach ($batch as $item) {
                if ($budget !== null && $budget->stopReason() !== null) {
                    return;
                }
                $at = $item->verifiedAt;
                $id = $item->blob->id;
                if (new DateTimeImmutable($at) >= $cutoff) {
                    break 2;
                }
                if ($apply) {
                    Cache::put($key, ['at' => $at, 'id' => $id->value, 'end' => $end], 86400);
                }
                yield $item->blob;
            }
            $scan -= count($batch);
            if (count($batch) < $size) {
                break;
            }
            if ($scan === 0) {
                return;
            }
        }
        if ($apply) {
            Cache::forget($key);
        }
    }

    /** Не переиспользуем разрешение после неопределённого исхода DELETE. */
    public function claimOrphan(BlobReference $blob, int $grace): ?BlobDeletion
    {
        return $this->transactions->run(function () use ($blob, $grace): ?BlobDeletion {
            $this->capacity->lockDomains([$blob->domainId]);
            $row = SqlRow::one('SELECT deletion_generation FROM prc_document_blobs
                WHERE id=? AND deletion_generation=0 AND deletion_marked_at IS NULL AND evicted_at IS NULL FOR UPDATE', [$blob->id->value]);
            if ($row === null) {
                return null;
            }

            return $this->artifacts->markDeletion($blob, $grace);
        });
    }
}
