<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

/**
 * Read-only диагностика очереди BrowseHub-задач (`bh_tasks` + `prc_browsehub_task_links`) в разрезе `task_kind`,
 * возраста ожидающих/загруженных задач, истёкших аренд и задач терминальных владельцев.
 *
 * @phpstan-type DesktopKindMetrics array{
 *     pending: int,
 *     leased: int,
 *     uploaded: int,
 *     consumed: int,
 *     failed: int,
 *     active_total: int,
 *     oldest_pending_age_seconds: int,
 *     expired_leases: int,
 *     oldest_uploaded_age_seconds: int,
 *     terminal_owner_active: int,
 *     avg_claims_completed: float,
 * }
 * @phpstan-type DesktopQueueReport array{
 *     pending: int,
 *     leased: int,
 *     uploaded: int,
 *     completed: int,
 *     failed: int,
 *     active_total: int,
 *     expired_leases: int,
 *     terminal_owner_active: int,
 *     by_kind: array<string, DesktopKindMetrics>,
 *     coverage_signals: array{observed_unverified_blocks: int, partial_detail_works: int},
 * }
 */
final readonly class DesktopQueueInspector
{
    /** @var list<string> */
    private const array KNOWN_KINDS = ['document', 'listing_csv', 'detail_part'];

    /** @return DesktopQueueReport */
    public function inspect(): array
    {
        $byKind = [];
        foreach (self::KNOWN_KINDS as $kind) {
            $byKind[$kind] = self::emptyKindMetrics();
        }

        $tasksTable = SchemaTables::table('tasks');

        /** @var list<object{
         *     task_kind: mixed,
         *     pending: mixed,
         *     leased: mixed,
         *     uploaded: mixed,
         *     consumed: mixed,
         *     failed: mixed,
         *     oldest_pending_age_seconds: mixed,
         *     expired_leases: mixed,
         *     oldest_uploaded_age_seconds: mixed,
         *     terminal_owner_active: mixed,
         *     avg_claims_completed: mixed
         * }> $rows */
        $rows = DB::select("
            SELECT
                l.task_kind,
                COUNT(*) FILTER (WHERE t.status = 'pending') AS pending,
                COUNT(*) FILTER (WHERE t.status = 'leased') AS leased,
                COUNT(*) FILTER (WHERE t.status = 'uploaded') AS uploaded,
                COUNT(*) FILTER (WHERE t.status IN ('consumed', 'completed')) AS consumed,
                COUNT(*) FILTER (WHERE t.status = 'failed') AS failed,
                COALESCE(MAX(EXTRACT(EPOCH FROM (clock_timestamp() - t.created_at))) FILTER (WHERE t.status = 'pending')::int, 0) AS oldest_pending_age_seconds,
                COUNT(*) FILTER (WHERE t.status = 'leased' AND t.lease_until <= clock_timestamp()) AS expired_leases,
                COALESCE(MAX(EXTRACT(EPOCH FROM (clock_timestamp() - t.updated_at))) FILTER (WHERE t.status = 'uploaded')::int, 0) AS oldest_uploaded_age_seconds,
                COUNT(*) FILTER (
                    WHERE t.status IN ('pending', 'leased', 'uploaded')
                      AND w.state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                ) AS terminal_owner_active,
                COALESCE(AVG(t.attempts) FILTER (WHERE t.status IN ('consumed', 'completed')), 0) AS avg_claims_completed
            FROM {$tasksTable} t
            JOIN prc_browsehub_task_links l ON l.task_id = t.id
            LEFT JOIN prc_process_work w ON w.id = l.work_id
            GROUP BY l.task_kind
        ");

        $totals = [
            'pending' => 0,
            'leased' => 0,
            'uploaded' => 0,
            'completed' => 0,
            'failed' => 0,
            'active_total' => 0,
            'expired_leases' => 0,
            'terminal_owner_active' => 0,
        ];

        foreach ($rows as $row) {
            $kind = DiagnosticValues::stringValue($row->task_kind, 'desktop task_kind');
            $pending = DiagnosticValues::integerValue($row->pending, 'desktop pending');
            $leased = DiagnosticValues::integerValue($row->leased, 'desktop leased');
            $uploaded = DiagnosticValues::integerValue($row->uploaded, 'desktop uploaded');
            $consumed = DiagnosticValues::integerValue($row->consumed, 'desktop consumed');
            $failed = DiagnosticValues::integerValue($row->failed, 'desktop failed');
            $expiredLeases = DiagnosticValues::integerValue($row->expired_leases, 'desktop expired_leases');
            $terminalActive = DiagnosticValues::integerValue($row->terminal_owner_active, 'desktop terminal_owner_active');
            $oldestPending = max(0, (int) (is_numeric($row->oldest_pending_age_seconds) ? $row->oldest_pending_age_seconds : 0));
            $oldestUploaded = max(0, (int) (is_numeric($row->oldest_uploaded_age_seconds) ? $row->oldest_uploaded_age_seconds : 0));
            $avgClaims = round((float) (is_numeric($row->avg_claims_completed) ? $row->avg_claims_completed : 0.0), 2);
            $active = $pending + $leased + $uploaded;

            $byKind[$kind] = [
                'pending' => $pending,
                'leased' => $leased,
                'uploaded' => $uploaded,
                'consumed' => $consumed,
                'failed' => $failed,
                'active_total' => $active,
                'oldest_pending_age_seconds' => $oldestPending,
                'expired_leases' => $expiredLeases,
                'oldest_uploaded_age_seconds' => $oldestUploaded,
                'terminal_owner_active' => $terminalActive,
                'avg_claims_completed' => $avgClaims,
            ];

            $totals['pending'] += $pending;
            $totals['leased'] += $leased;
            $totals['uploaded'] += $uploaded;
            $totals['completed'] += $consumed;
            $totals['failed'] += $failed;
            $totals['active_total'] += $active;
            $totals['expired_leases'] += $expiredLeases;
            $totals['terminal_owner_active'] += $terminalActive;
        }

        return [
            ...$totals,
            'by_kind' => $byKind,
            'coverage_signals' => $this->coverageSignals(),
        ];
    }

    /** @return array<string, string> */
    public function findings(): array
    {
        $report = $this->inspect();
        $findings = [];

        if ($report['terminal_owner_active'] > 0) {
            $findings['desktop_terminal_owner_tasks'] = sprintf(
                'В очереди BrowseHub есть %d активных задач с терминальным владельцем prc_process_work (проверьте ReconcileDaemon)',
                $report['terminal_owner_active'],
            );
        }

        foreach ($report['by_kind'] as $kind => $metrics) {
            if ($metrics['oldest_uploaded_age_seconds'] >= 900 && $metrics['uploaded'] > 0) {
                $findings['desktop_stale_uploaded_'.$kind] = sprintf(
                    'Desktop-задачи kind=%s ожидают подтверждения (uploaded=%d, старейшая=%dс)',
                    $kind,
                    $metrics['uploaded'],
                    $metrics['oldest_uploaded_age_seconds'],
                );
            }
        }

        return $findings;
    }

    /** @return array{observed_unverified_blocks: int, partial_detail_works: int} */
    private function coverageSignals(): array
    {
        $blocksRow = DB::selectOne("
            SELECT COUNT(*)::bigint AS total
            FROM prc_crawl_blocks
            WHERE terminal_proof IS NOT NULL
              AND terminal_proof->>'outcome' = 'observed'
              AND (partition_payload->>'closesAt') IS NOT NULL
              AND (partition_payload->>'closesAt')::timestamptz <= clock_timestamp()
        ");
        $detailRow = DB::selectOne("
            SELECT COUNT(*)::bigint AS total
            FROM prc_process_work
            WHERE stage = 'detail'
              AND state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
              AND COALESCE((checkpoint->'stage_progress'->'payload'->'value'->>'failures')::int, 0) > 0
        ");

        return [
            'observed_unverified_blocks' => is_object($blocksRow) && isset($blocksRow->total) && is_numeric($blocksRow->total) ? (int) $blocksRow->total : 0,
            'partial_detail_works' => is_object($detailRow) && isset($detailRow->total) && is_numeric($detailRow->total) ? (int) $detailRow->total : 0,
        ];
    }

    /** @return DesktopKindMetrics */
    private static function emptyKindMetrics(): array
    {
        return [
            'pending' => 0,
            'leased' => 0,
            'uploaded' => 0,
            'consumed' => 0,
            'failed' => 0,
            'active_total' => 0,
            'oldest_pending_age_seconds' => 0,
            'expired_leases' => 0,
            'oldest_uploaded_age_seconds' => 0,
            'terminal_owner_active' => 0,
            'avg_claims_completed' => 0.0,
        ];
    }
}
