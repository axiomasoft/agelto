<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Infrastructure\Eloquent\Task;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Override;

/**
 * Guards BrowseHub task claiming via EXISTS/NOT EXISTS predicates on `prc_browsehub_task_links`,
 * `prc_process_work`, and `prc_control_scopes` (no JOINs so `FOR UPDATE OF t SKIP LOCKED` only locks `bh_tasks`).
 */
final class AgeltoProcessCoreTaskGate implements TaskLeaseGate
{
    public const int PENDING_TIMEOUT_SECONDS = 900;

    #[Override]
    public function applyClaimFilter(Builder $query, string $tasksAlias): void
    {
        $alias = self::trustedAlias($tasksAlias);
        $this->applyOwnerFilter($query, $alias, claiming: true);
        $pressure = app(DocumentBackpressure::class);
        if ($pressure->paused('acquisition')) {
            $query->where(static function (Builder $conditions) use ($alias): void {
                $conditions->where($alias.'.status', '<>', 'pending')
                    ->orWhereNotIn($alias.'.consumer_key', ['agelto:listing_csv', 'agelto:detail_part']);
            });
        }
        if ($pressure->paused('download')) {
            $query->where(static function (Builder $conditions) use ($alias): void {
                $conditions->where($alias.'.status', '<>', 'pending')
                    ->orWhere($alias.'.consumer_key', '<>', 'agelto:document');
            });
        }
        $paused = [];
        foreach (DesktopTaskError::cases() as $error) {
            if ($error->recovery() === FailureRecovery::RetryAfterPause) {
                $paused[] = $error->value;
            }
        }

        // Повторная проверка уже выданной аренды не начинает паузу заново.
        $query->where(static function (Builder $conditions) use ($alias, $paused): void {
            $conditions->where($alias.'.status', '<>', 'pending')
                ->orWhere(static function (Builder $pending) use ($alias, $paused): void {
                    $pending->whereRaw("{$alias}.updated_at > clock_timestamp() - make_interval(secs => ?)", [self::PENDING_TIMEOUT_SECONDS])
                        ->whereRaw("{$alias}.created_at <= clock_timestamp() - make_interval(secs =>
                            CASE WHEN {$alias}.context_payload->>'initial_delay_seconds' ~ '^[0-9]{1,3}$'
                                 THEN LEAST(300, ({$alias}.context_payload->>'initial_delay_seconds')::int)
                                 ELSE 0 END)")
                        ->where(static function (Builder $retry) use ($alias, $paused): void {
                            $retry->whereNull($alias.'.error_code')
                                ->orWhereNotIn($alias.'.error_code', $paused)
                                ->orWhereRaw("{$alias}.updated_at <= clock_timestamp() - make_interval(secs =>
                                    CASE WHEN {$alias}.context_payload->>'retry_pause_seconds' ~ '^[0-9]{1,3}$'
                                         THEN GREATEST(5, LEAST(300, ({$alias}.context_payload->>'retry_pause_seconds')::int))
                                         ELSE 30 END)");
                        });
                });
        });
    }

    public function applyOwnerFilter(Builder $query, string $tasksAlias, bool $claiming = false): void
    {
        $alias = self::trustedAlias($tasksAlias);

        $query->whereExists(static function (Builder $sub) use ($alias, $claiming): void {
            $sub->selectRaw('1')
                ->from('prc_browsehub_task_links as l')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->whereColumn('l.task_id', $alias.'.id')
                ->where('l.is_active', true)
                ->where($alias.'.consumer_ref', new Expression('w.id::text'))
                ->where($alias.'.consumer_key', new Expression("'agelto:' || l.task_kind"))
                ->whereRaw('l.document_id IS NOT DISTINCT FROM w.document_id')
                ->whereRaw("(w.state IN ('ready', 'admitted', 'running')
                    OR (w.state = 'deferred' AND (w.reason_code = 'waiting_remote_job' OR w.due_at <= clock_timestamp())))");
            if ($claiming) {
                // A queued transfer may outlive the switch that allowed its creation.
                // Keep the owner and let already leased transfers finish normally.
                $sub->where(static function (Builder $conditions) use ($alias): void {
                    $conditions->where('l.task_kind', '<>', 'document')
                        ->orWhere($alias.'.status', '<>', 'pending')
                        ->orWhereRaw(DocumentAccessReadRepository::downloadPermissionSql());
                });
            }
        });

        $query->whereNotExists(static function (Builder $sub) use ($alias): void {
            $sub->selectRaw('1')
                ->from('prc_control_scopes as cs')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', $alias.'.id')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->leftJoin('prc_documents as d', 'd.id', '=', 'l.document_id')
                ->leftJoin('prc_platforms as pl', 'pl.id', '=', 'd.platform_id')
                ->leftJoin('prc_platforms as wp', 'wp.id', '=', 'w.platform_id')
                ->where('cs.desired_mode', 'paused')
                ->where('l.is_active', true)
                ->whereRaw("(
                    cs.scope_key = 'system'
                    OR (
                        l.task_kind = 'document'
                        AND cs.scope_key IN (
                            'documents',
                            'documents:stage:download',
                            'documents:platform:' || COALESCE({$alias}.namespace, pl.code, wp.code, '')
                        )
                    )
                    OR (
                        l.task_kind IN ('listing_csv', 'detail_part')
                        AND cs.scope_key IN (
                            'acquisition',
                            'acquisition:platform:' || COALESCE({$alias}.namespace, pl.code, wp.code, ''),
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

    /** @return 't'|'bh_tasks'|'tasks' */
    private static function trustedAlias(string $tasksAlias): string
    {
        return match ($tasksAlias) {
            't' => 't',
            'bh_tasks' => 'bh_tasks',
            'tasks' => 'tasks',
            default => throw new InvalidArgumentException("Invalid tasks alias: {$tasksAlias}"),
        };
    }

    #[Override]
    public function isClaimableLocked(Task $task): bool
    {
        $query = DB::table(SchemaTables::table('tasks').' as t')->where('t.id', $task->id);
        $this->applyClaimFilter($query, 't');
        // The package also calls this hook on upload. A profile stop must only bar new leases.
        // Check the actual assignment while the claim transaction holds the task lock.
        if (request()->routeIs('browsehub.v1.tasks.next', 'desktop.v1.downloads.next',
            'browsehub.v1.centrifugo.rpc', 'desktop.v1.centrifugo.rpc')) {
            $query->whereExists(static function (Builder $binding): void {
                $binding->selectRaw('1')
                    ->from(SchemaTables::table('profile_bindings').' as b')
                    ->join(SchemaTables::table('workstations').' as w', 'w.id', '=', 'b.workstation_id')
                    ->whereColumn('b.workstation_id', 't.assigned_workstation_id')
                    ->whereColumn('b.profile_name', 't.assigned_profile_name')
                    ->whereRaw(BrowseHubTaskReadRepository::AVAILABLE_PROFILE);
            });
        }

        return $query->exists();
    }
}
