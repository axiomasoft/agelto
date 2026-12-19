<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupResult;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final readonly class OutboxCleanup
{
    private const string PICK = <<<'SQL'
        SELECT message_id FROM prc_process_outbox
        WHERE published_at IS NOT NULL AND published_at < ?::timestamptz
        ORDER BY published_at, message_id LIMIT ?
        SQL;

    public function __construct(private ProcessTransactionTimeoutRepository $timeouts) {}

    public function batch(CleanupContext $context, int $reserveMs): CleanupResult
    {
        if ($context->ttlHours < 0 || $context->limit < 1 || $context->limit > 5000) {
            throw new \InvalidArgumentException('Invalid outbox retention.');
        }
        $cutoff = $context->now->modify("-{$context->ttlHours} hours")->format('Y-m-d H:i:s.uP');
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($context, $cutoff, $nested, $reserveMs): CleanupResult {
            $saved = $nested ? $this->timeouts->readLocalTimeouts() : null;
            if (($stop = $context->budget?->stopReason()) !== null) {
                return new CleanupResult(reason: $stop);
            }
            $remaining = $context->budget?->remainingMs() ?? 50000;
            if ($remaining < max(101, $reserveMs)) {
                return new CleanupResult(reason: 'partial_budget');
            }
            $this->boundTimeouts($remaining);

            $picked = self::PICK;
            $rows = $context->dryRun
                ? DB::select($picked, [$cutoff, $context->limit])
                : DB::select("WITH picked AS ({$picked} FOR UPDATE SKIP LOCKED)
                    DELETE FROM prc_process_outbox o USING picked
                    WHERE o.message_id = picked.message_id AND o.published_at IS NOT NULL
                      AND o.published_at < ?::timestamptz
                    RETURNING o.message_id", [$cutoff, $context->limit, $cutoff], useReadPdo: false);
            if ($saved !== null) {
                $this->timeouts->restoreLocalTimeouts($saved);
            }

            return CleanupResult::counted(count($rows), $context->dryRun);
        });
    }

    /** @return array<string,int|string|bool|null> */
    public function sample(CleanupContext $context): array
    {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($context, $nested): array {
            $saved = $nested ? $this->timeouts->readLocalTimeouts() : null;
            $this->boundTimeouts($context->budget?->remainingMs() ?? 50000);
            $result = $this->pressure($context->now, $context->ttlHours, $context->intervalMinutes);
            if ($saved !== null) {
                $this->timeouts->restoreLocalTimeouts($saved);
            }

            return $result;
        });
    }

    private function boundTimeouts(int $remaining): void
    {
        $timeout = max(1, min(10000, $remaining - 100));
        $this->timeouts->restoreLocalTimeouts([
            'lock_timeout' => min(1000, $timeout).'ms',
            'statement_timeout' => $timeout.'ms',
        ]);
    }

    /** @return array{lag_seconds:int,oldest_published:?string,pending_age_seconds:int,backlog:int,capped:bool,incoming:int} */
    public function pressure(DateTimeImmutable $now, int $hours, int $minutes): array
    {
        $cutoff = $now->modify("-{$hours} hours");
        $from = $cutoff->format('Y-m-d H:i:s.uP');
        $row = LedgerRow::one(<<<'SQL'
            SELECT (SELECT min(published_at) FROM prc_process_outbox WHERE published_at IS NOT NULL) oldest,
                   (SELECT min(available_at) FROM prc_process_outbox WHERE published_at IS NULL) pending,
                   (SELECT count(*) FROM (SELECT 1 FROM prc_process_outbox
                       WHERE published_at < ?::timestamptz LIMIT 100001) bounded) backlog,
                   (SELECT count(*) FROM prc_process_outbox
                       WHERE published_at >= ?::timestamptz AND published_at < ?::timestamptz) incoming
            SQL, [$from, $from, $cutoff->modify("+{$minutes} minutes")->format('Y-m-d H:i:s.uP')])
            ?? throw new \LogicException('Missing outbox pressure');
        $oldest = $row->nullableString('oldest');
        $pending = $row->nullableString('pending');

        return [
            'lag_seconds' => $oldest === null ? 0 : max(0, $cutoff->getTimestamp() - (new DateTimeImmutable($oldest))->getTimestamp()),
            'oldest_published' => $oldest,
            'pending_age_seconds' => $pending === null ? 0 : max(0, $now->getTimestamp() - (new DateTimeImmutable($pending))->getTimestamp()),
            'backlog' => min(100000, $row->int('backlog')),
            'capped' => $row->int('backlog') > 100000,
            'incoming' => $row->int('incoming'),
        ];
    }

    /**
     * Сопоставимые полные сутки UTC в пределах сохраняемой истории публикаций.
     *
     * @return array{peak_day:int,tick_ratio:float,deleted_day:int,batch_p95_ms:int}
     */
    public function capacity(DateTimeImmutable $now, int $hours, int $minutes): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');
        $stats = LedgerRow::one(<<<'SQL'
            WITH bounds AS (
                SELECT date_trunc('day', ?::timestamptz, 'UTC') AS end_at,
                    date_trunc('day', ?::timestamptz - make_interval(hours => ?::int), 'UTC') + interval '24 hours' AS start_at
            ), daily AS (
                SELECT date_trunc('day', published_at, 'UTC'), count(*) n
                FROM prc_process_outbox, bounds
                WHERE published_at >= start_at AND published_at < end_at
                GROUP BY 1
            )
            SELECT coalesce((SELECT max(n) FROM daily), 0) AS peak,
                count(DISTINCT date_trunc('minute', started_at)) AS ticks,
                coalesce(sum(deleted), 0) AS removed,
                coalesce(percentile_disc(0.95) WITHIN GROUP (ORDER BY duration_ms), 0) AS p95
            FROM cleanup_handler_runs
            WHERE handler=? AND status='success'
              AND started_at >= ?::timestamptz - interval '24 hours' AND started_at < ?::timestamptz
            SQL, [$at, $at, min(168, $hours), CleanupHandlerKey::ProcessOutbox->value, $at, $at]) ?? throw new \LogicException('Missing outbox capacity');

        return [
            'peak_day' => $stats->int('peak'),
            'tick_ratio' => min(1.0, $stats->int('ticks') * $minutes / 1440),
            'deleted_day' => $stats->int('removed'),
            'batch_p95_ms' => $stats->int('p95'),
        ];
    }

    /** Последние 24 полных часа у порога TTL. Только по запросу оператора. */
    public function incomingDay(DateTimeImmutable $now, int $hours): int
    {
        $start = $now->modify("-{$hours} hours")->format('Y-m-d H:00:00P');

        return LedgerRow::one(<<<'SQL'
            SELECT coalesce(sum(n), 0)::bigint AS total FROM (
                SELECT date_trunc('hour', published_at), count(*) n FROM prc_process_outbox
                WHERE published_at >= ?::timestamptz AND published_at < ?::timestamptz + interval '24 hours'
                GROUP BY 1
            ) hourly
            SQL, [$start, $start])?->int('total') ?? 0;
    }
}
