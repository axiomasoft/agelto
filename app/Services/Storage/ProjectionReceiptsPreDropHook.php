<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Telemetry\LogChannel;
use App\Repositories\Procurement\Process\Projection\ProjectionCheckpointRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRetentionRepository;
use App\Services\Procurement\Process\Projection\ProjectionRegistry;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * Pre-DROP хук для дневных партиций `prc_process_projection_receipts` (ADR 0012, M3.2):
 * 1) запрещает снятие партиций моложе TTL (минимум 7 дней);
 * 2) запрещает снятие, пока `partition.upper_bound > min(checkpoint.covered_until)` по всем проекторам;
 * 3) полностью идемпотентен при повторном вызове.
 */
final readonly class ProjectionReceiptsPreDropHook implements PartitionPreDropHook
{
    public const int MIN_TTL_DAYS = 7;

    public const int DEFAULT_TTL_DAYS = 7;

    public function __construct(
        private ProjectionRegistry $registry,
        private ProjectionCheckpointRepository $checkpoints,
        private TransitionRetentionRepository $transitions,
    ) {}

    public function verifyAndPrepareBeforeDetach(
        string $parentTable,
        string $partitionName,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): PreDropVerdict {
        $ttlDays = $this->resolveMinTtlDays($parentTable);
        $cutoff = Carbon::now('UTC')->toDateTimeImmutable()->modify("-{$ttlDays} days");

        if ($to > $cutoff) {
            return PreDropVerdict::block('partition_younger_than_ttl');
        }

        $projectorKeys = array_keys($this->registry->all());
        $minCoveredUntil = $this->checkpoints->minCoveredUntil($projectorKeys);
        $toIso = $to->setTimezone(new \DateTimeZone('UTC'))->format(DateTimeImmutable::ATOM);

        if ($minCoveredUntil === null || $this->checkpoints->compareTimestamps($minCoveredUntil, $toIso) < 0) {
            LogChannel::Storage->warning('Снятие партиции projection_receipts заблокировано: checkpoint не покрывает верхнюю границу партиции.', [
                'parent_table' => $parentTable,
                'partition' => $partitionName,
                'partition_to' => $toIso,
                'min_checkpoint_covered_until' => $minCoveredUntil,
            ]);

            return PreDropVerdict::block('checkpoint_not_covered');
        }

        if (! $this->transitions->partitionExists($partitionName)) {
            return PreDropVerdict::allow('partition_already_dropped');
        }

        return PreDropVerdict::allow('verified_checkpoint_covered');
    }

    private function resolveMinTtlDays(string $parentTable): int
    {
        $unqualified = str_contains($parentTable, '.')
            ? substr($parentTable, (int) strrpos($parentTable, '.') + 1)
            : $parentTable;

        $tables = config('partitioning.tables');
        $spec = is_array($tables) ? ($tables[$parentTable] ?? $tables[$unqualified] ?? null) : null;

        if (is_array($spec)) {
            if (is_int($spec['retention_days'] ?? null)) {
                return max(self::MIN_TTL_DAYS, $spec['retention_days']);
            }
            if (is_int($spec['retention_months'] ?? null)) {
                return max(self::MIN_TTL_DAYS, $spec['retention_months'] * 30);
            }
            if (is_int($spec['retention_hours'] ?? null)) {
                return max(self::MIN_TTL_DAYS, intdiv($spec['retention_hours'], 24));
            }
        }

        return self::DEFAULT_TTL_DAYS;
    }
}
