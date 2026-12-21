<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Telemetry\LogChannel;
use App\Repositories\Cleanup\OutboxCleanup;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * Pre-DROP хук для дневных партиций prc_process_outbox (S13 §3, M2.1):
 * 1) запрещает снятие партиций моложе 48–72 ч (минимум 48 ч);
 * 2) проверяет отсутствие недоставленных сообщений (published_at IS NULL),
 *    перенося просроченные (>TTL) в DLQ prc_process_outbox_dead с алертом;
 * 3) синхронно очищает соответствующие ключи из prc_process_outbox_dedup;
 * 4) полностью идемпотентен при повторном вызове.
 */
final readonly class OutboxPartitionPreDropHook implements PartitionPreDropHook
{
    public const int MIN_TTL_HOURS = 48;

    public const int DEFAULT_TTL_HOURS = 72;

    public function __construct(
        private OutboxCleanup $cleanup,
    ) {}

    public function verifyAndPrepareBeforeDetach(
        string $parentTable,
        string $partitionName,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): PreDropVerdict {
        $ttlHours = $this->resolveMinTtlHours($parentTable);
        $now = Carbon::now('UTC')->toDateTimeImmutable();
        $cutoff = $now->modify("-{$ttlHours} hours");

        if ($to > $cutoff) {
            return PreDropVerdict::block('partition_younger_than_ttl');
        }

        $result = $this->cleanup->preparePartitionForDrop(
            partitionName: $partitionName,
            from: $from,
            to: $to,
            dlqCutoff: $cutoff,
        );

        if (! $result['exists']) {
            return PreDropVerdict::allow('partition_already_dropped');
        }

        if ($result['moved_to_dead'] > 0) {
            LogChannel::Storage->error('Недоставленные сообщения outbox перенесены в DLQ перед снятием партиции.', [
                'parent_table' => $parentTable,
                'partition' => $partitionName,
                'moved_to_dead' => $result['moved_to_dead'],
                'ttl_hours' => $ttlHours,
                'partition_from' => $from->format(DateTimeImmutable::ATOM),
                'partition_to' => $to->format(DateTimeImmutable::ATOM),
            ]);
        }

        if ($result['remaining_unpublished'] > 0) {
            LogChannel::Storage->warning('Снятие партиции outbox заблокировано: остались недоставленные сообщения моложе DLQ-порога.', [
                'parent_table' => $parentTable,
                'partition' => $partitionName,
                'remaining_unpublished' => $result['remaining_unpublished'],
                'ttl_hours' => $ttlHours,
            ]);

            return PreDropVerdict::block('unpublished_rows_present');
        }

        return PreDropVerdict::allow(
            $result['moved_to_dead'] > 0 ? 'unpublished_moved_to_dlq' : 'verified_no_unpublished',
        );
    }

    private function resolveMinTtlHours(string $parentTable): int
    {
        $unqualified = str_contains($parentTable, '.')
            ? substr($parentTable, (int) strrpos($parentTable, '.') + 1)
            : $parentTable;

        $tables = config('partitioning.tables');
        $spec = is_array($tables) ? ($tables[$parentTable] ?? $tables[$unqualified] ?? null) : null;

        if (is_array($spec)) {
            if (is_int($spec['retention_hours'] ?? null)) {
                return max(self::MIN_TTL_HOURS, $spec['retention_hours']);
            }
            if (is_int($spec['retention_days'] ?? null)) {
                return max(self::MIN_TTL_HOURS, $spec['retention_days'] * 24);
            }
        }

        return self::DEFAULT_TTL_HOURS;
    }
}
