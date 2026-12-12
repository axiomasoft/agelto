<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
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

        $query->whereExists(static function (Builder $sub) use ($tasksAlias): void {
            $sub->selectRaw('1')
                ->from('prc_browsehub_task_links as l')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->whereColumn('l.task_id', $tasksAlias.'.id')
                ->where('l.is_active', true)
                ->whereNotIn('w.state', ['succeeded', 'failed_item', 'cancelled', 'superseded']);
        });

        $query->whereNotExists(static function (Builder $sub) use ($tasksAlias): void {
            $sub->selectRaw('1')
                ->from('prc_control_scopes as cs')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', $tasksAlias.'.id')
                ->join(SchemaTables::table('tasks').' as bt', 'bt.id', '=', 'l.task_id')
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
        $query = DB::table(SchemaTables::table('tasks').' as t')->where('t.id', $task->id);
        $this->applyClaimFilter($query, 't');

        return $query->exists();
    }
}
