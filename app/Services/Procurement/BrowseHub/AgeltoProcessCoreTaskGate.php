<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Override;

/**
 * Guards BrowseHub task claiming via EXISTS/NOT EXISTS predicates on `prc_browsehub_task_links`,
 * `prc_process_work`, and `prc_control_scopes` (no JOINs so `FOR UPDATE OF t SKIP LOCKED` only locks `bh_tasks`).
 */
final class AgeltoProcessCoreTaskGate implements TaskLeaseGate
{
    #[Override]
    public function applyClaimFilter(Builder $query, string $tasksAlias): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $tasksAlias) !== 1) {
            throw new InvalidArgumentException("Invalid tasks alias: {$tasksAlias}");
        }

        $fastSql = match ($tasksAlias) {
            't' => [
                "EXISTS (
                    SELECT 1
                    FROM prc_browsehub_task_links l
                    JOIN prc_process_work w ON w.id = l.work_id
                    WHERE l.task_id = t.id
                      AND l.is_active = true
                      AND w.state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                )",
                "NOT EXISTS (
                    SELECT 1
                    FROM prc_control_scopes cs
                    JOIN prc_browsehub_task_links l ON l.task_id = t.id
                    JOIN prc_process_work w ON w.id = l.work_id
                    LEFT JOIN prc_documents d ON d.id = l.document_id
                    LEFT JOIN prc_platforms pl ON pl.id = d.platform_id
                    WHERE cs.desired_mode = 'paused'
                      AND l.is_active = true
                      AND (
                          cs.scope_key = 'system'
                          OR (
                              l.task_kind = 'document'
                              AND cs.scope_key IN (
                                  'documents',
                                  'documents:stage:download',
                                  'documents:platform:' || COALESCE(t.namespace, pl.code, '')
                              )
                          )
                          OR (
                              l.task_kind IN ('listing_csv', 'detail_part')
                              AND cs.scope_key IN (
                                  'acquisition',
                                  'acquisition:platform:' || COALESCE(t.namespace, pl.code, ''),
                                  CASE
                                      WHEN l.task_kind = 'listing_csv' THEN 'acquisition:stage:listing'
                                      WHEN w.stage = 'status_refresh' THEN 'acquisition:stage:status_refresh'
                                      ELSE 'acquisition:stage:detail'
                                  END
                              )
                          )
                      )
                )",
            ],
            'bh_tasks' => [
                "EXISTS (
                    SELECT 1
                    FROM prc_browsehub_task_links l
                    JOIN prc_process_work w ON w.id = l.work_id
                    WHERE l.task_id = bh_tasks.id
                      AND l.is_active = true
                      AND w.state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                )",
                "NOT EXISTS (
                    SELECT 1
                    FROM prc_control_scopes cs
                    JOIN prc_browsehub_task_links l ON l.task_id = bh_tasks.id
                    JOIN prc_process_work w ON w.id = l.work_id
                    LEFT JOIN prc_documents d ON d.id = l.document_id
                    LEFT JOIN prc_platforms pl ON pl.id = d.platform_id
                    WHERE cs.desired_mode = 'paused'
                      AND l.is_active = true
                      AND (
                          cs.scope_key = 'system'
                          OR (
                              l.task_kind = 'document'
                              AND cs.scope_key IN (
                                  'documents',
                                  'documents:stage:download',
                                  'documents:platform:' || COALESCE(bh_tasks.namespace, pl.code, '')
                              )
                          )
                          OR (
                              l.task_kind IN ('listing_csv', 'detail_part')
                              AND cs.scope_key IN (
                                  'acquisition',
                                  'acquisition:platform:' || COALESCE(bh_tasks.namespace, pl.code, ''),
                                  CASE
                                      WHEN l.task_kind = 'listing_csv' THEN 'acquisition:stage:listing'
                                      WHEN w.stage = 'status_refresh' THEN 'acquisition:stage:status_refresh'
                                      ELSE 'acquisition:stage:detail'
                                  END
                              )
                          )
                      )
                )",
            ],
            default => null,
        };

        if ($fastSql !== null) {
            $query->whereRaw($fastSql[0])->whereRaw($fastSql[1]);

            return;
        }

        $tasksTable = SchemaTables::table('tasks');

        $query->whereExists(static function (Builder $sub) use ($tasksAlias): void {
            $sub->selectRaw('1')
                ->from('prc_browsehub_task_links as l')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->whereColumn('l.task_id', $tasksAlias.'.id')
                ->where('l.is_active', true)
                ->whereNotIn('w.state', ['succeeded', 'failed_item', 'cancelled', 'superseded']);
        });

        $query->whereNotExists(static function (Builder $sub) use ($tasksAlias, $tasksTable): void {
            $sub->selectRaw('1')
                ->from('prc_control_scopes as cs')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', $tasksAlias.'.id')
                ->join($tasksTable.' as bt', 'bt.id', '=', 'l.task_id')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->leftJoin('prc_documents as d', 'd.id', '=', 'l.document_id')
                ->leftJoin('prc_platforms as pl', 'pl.id', '=', 'd.platform_id')
                ->where('cs.desired_mode', 'paused')
                ->where('l.is_active', true)
                ->whereRaw("(
                    cs.scope_key = 'system'
                    OR (
                        l.task_kind = 'document'
                        AND cs.scope_key IN (
                            'documents',
                            'documents:stage:download',
                            'documents:platform:' || COALESCE(bt.namespace, pl.code, '')
                        )
                    )
                    OR (
                        l.task_kind IN ('listing_csv', 'detail_part')
                        AND cs.scope_key IN (
                            'acquisition',
                            'acquisition:platform:' || COALESCE(bt.namespace, pl.code, ''),
                            CASE
                                WHEN l.task_kind = 'listing_csv' THEN 'acquisition:stage:listing'
                                WHEN w.stage = 'status_refresh' THEN 'acquisition:stage:status_refresh'
                                ELSE 'acquisition:stage:detail'
                            END
                        )
                    )
                )");
        });
    }

    #[Override]
    public function isClaimableLocked(Task $task): bool
    {
        $row = LedgerRow::one(
            "SELECT EXISTS (
                SELECT 1
                FROM prc_browsehub_task_links l
                JOIN prc_process_work w ON w.id = l.work_id
                WHERE l.task_id = ?
                  AND l.is_active = true
                  AND w.state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
            ) AS owner_active,
            NOT EXISTS (
                SELECT 1
                FROM prc_control_scopes cs
                JOIN prc_browsehub_task_links l ON l.task_id = ?
                JOIN prc_process_work w ON w.id = l.work_id
                LEFT JOIN prc_documents d ON d.id = l.document_id
                LEFT JOIN prc_platforms pl ON pl.id = d.platform_id
                WHERE cs.desired_mode = 'paused'
                  AND l.is_active = true
                  AND (
                      cs.scope_key = 'system'
                      OR (
                          l.task_kind = 'document'
                          AND cs.scope_key IN (
                              'documents',
                              'documents:stage:download',
                              'documents:platform:' || COALESCE(?, pl.code, '')
                          )
                      )
                      OR (
                          l.task_kind IN ('listing_csv', 'detail_part')
                          AND cs.scope_key IN (
                              'acquisition',
                              'acquisition:platform:' || COALESCE(?, pl.code, ''),
                              CASE
                                  WHEN l.task_kind = 'listing_csv' THEN 'acquisition:stage:listing'
                                  WHEN w.stage = 'status_refresh' THEN 'acquisition:stage:status_refresh'
                                  ELSE 'acquisition:stage:detail'
                              END
                          )
                      )
                  )
            ) AS scope_open",
            [$task->id, $task->id, $task->namespace, $task->namespace],
        );

        return $row !== null && $row->bool('owner_active') && $row->bool('scope_open');
    }
}
