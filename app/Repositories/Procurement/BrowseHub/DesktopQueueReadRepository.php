<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

final readonly class DesktopQueueReadRepository
{
    /** @return list<object> */
    public function taskMetrics(): array
    {
        $tasksTable = SchemaTables::table('tasks');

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
        $metrics = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                throw new \LogicException('Invalid desktop queue metric row.');
            }
            $metrics[] = $row;
        }

        return $metrics;
    }

    /** @return array{observed_unverified_blocks: int, partial_detail_works: int} */
    public function coverageSignals(): array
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
}
