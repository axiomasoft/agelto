<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Parsing;

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Enums\Procurement\Parsing\DriftSeverity;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Сохраняет и читает агрегированные сигналы дрейфа вёрстки (`prc_parsing_drift_signals`)
 * для панели оператора. Дедупликация выполняется по ключу `(signal_code, stage, field_or_selector, bucket_date)`.
 */
final readonly class ParsingDriftSignalRepository
{
    public const int DEFAULT_TTL_DAYS = 30;

    public function record(DriftSignal $signal, ?CarbonInterface $at = null, int $ttlDays = self::DEFAULT_TTL_DAYS): void
    {
        $now = ($at ?? now())->copy()->utc();
        $bucketDate = $now->toDateString();
        $expiresAt = $now->copy()->addDays(max(1, $ttlDays));
        $dedupKey = hash('sha256', implode("\0", [
            $signal->signalCode,
            $signal->stage->value,
            $signal->fieldOrSelector,
            $bucketDate,
        ]));

        DB::statement(
            "INSERT INTO prc_parsing_drift_signals (
                 dedup_key, bucket_date, signal_code, stage, field_or_selector,
                 severity, expected, actual, occurrences, first_seen_at, last_seen_at, expires_at
             )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
             ON CONFLICT (dedup_key) DO UPDATE SET
                 occurrences = prc_parsing_drift_signals.occurrences + 1,
                 last_seen_at = EXCLUDED.last_seen_at,
                 actual = COALESCE(EXCLUDED.actual, prc_parsing_drift_signals.actual),
                 expected = COALESCE(EXCLUDED.expected, prc_parsing_drift_signals.expected),
                 severity = CASE
                     WHEN prc_parsing_drift_signals.severity = 'critical' OR EXCLUDED.severity = 'critical' THEN 'critical'
                     ELSE 'warning'
                 END,
                 expires_at = GREATEST(prc_parsing_drift_signals.expires_at, EXCLUDED.expires_at)",
            [
                $dedupKey,
                $bucketDate,
                $signal->signalCode,
                $signal->stage->value,
                $signal->fieldOrSelector,
                $signal->severity->value,
                $signal->expected,
                $signal->actual,
                $now,
                $now,
                $expiresAt,
            ],
        );
    }

    /**
     * @return list<array{
     *     id: int,
     *     bucket_date: string,
     *     signal_code: string,
     *     stage: string,
     *     field_or_selector: string,
     *     severity: string,
     *     expected: ?string,
     *     actual: ?string,
     *     occurrences: int,
     *     first_seen_at: string,
     *     last_seen_at: string
     * }>
     */
    public function recent(int $limit = 50, ?DriftSeverity $severity = null): array
    {
        $query = DB::table('prc_parsing_drift_signals')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->limit(max(1, min(500, $limit)));

        if ($severity !== null) {
            $query->where('severity', $severity->value);
        }

        $rows = $query->get([
            'id',
            'bucket_date',
            'signal_code',
            'stage',
            'field_or_selector',
            'severity',
            'expected',
            'actual',
            'occurrences',
            'first_seen_at',
            'last_seen_at',
        ]);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => is_numeric($row->id ?? null) ? (int) $row->id : 0,
                'bucket_date' => is_string($row->bucket_date ?? null) ? $row->bucket_date : '',
                'signal_code' => is_string($row->signal_code ?? null) ? $row->signal_code : '',
                'stage' => is_string($row->stage ?? null) ? $row->stage : '',
                'field_or_selector' => is_string($row->field_or_selector ?? null) ? $row->field_or_selector : '',
                'severity' => is_string($row->severity ?? null) ? $row->severity : 'warning',
                'expected' => is_string($row->expected ?? null) ? $row->expected : null,
                'actual' => is_string($row->actual ?? null) ? $row->actual : null,
                'occurrences' => is_numeric($row->occurrences ?? null) ? (int) $row->occurrences : 0,
                'first_seen_at' => is_string($row->first_seen_at ?? null) ? $row->first_seen_at : '',
                'last_seen_at' => is_string($row->last_seen_at ?? null) ? $row->last_seen_at : '',
            ];
        }

        return $result;
    }

    public function pruneExpired(?CarbonInterface $now = null, int $hours = 0, int $limit = 500, bool $dryRun = false): int
    {
        $at = $now ?? now();
        $candidates = DB::table('prc_parsing_drift_signals')->select('id')
            ->where('expires_at', '<=', $at)
            ->where('last_seen_at', '<=', $at->copy()->subHours($hours))
            ->orderBy('expires_at')->orderBy('id')->limit($limit);
        if ($dryRun) {
            return DB::query()->fromSub($candidates, 'candidates')->count();
        }

        return DB::table('prc_parsing_drift_signals')
            ->whereIn('id', $candidates->lock('FOR UPDATE SKIP LOCKED'))->delete();
    }
}
