<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Process\Core\LaneKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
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
        if ($pressure->paused(LaneKey::Acquisition->value)) {
            $query->where(static function (Builder $conditions) use ($alias): void {
                $conditions->where($alias.'.status', '<>', TaskStatus::Pending->value)
                    ->orWhereNotIn($alias.'.consumer_key', [TaskKind::ListingCsv->consumerKey(), TaskKind::DetailPart->consumerKey()]);
            });
        }
        if ($pressure->paused(LaneKey::Download->value)) {
            $query->where(static function (Builder $conditions) use ($alias): void {
                $conditions->where($alias.'.status', '<>', TaskStatus::Pending->value)
                    ->orWhere($alias.'.consumer_key', '<>', TaskKind::Document->consumerKey());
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
            $conditions->where($alias.'.status', '<>', TaskStatus::Pending->value)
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
            $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;
            $workDeferred = WorkState::Deferred->value;
            $workRunning = WorkState::Running->value;
            $workAdmitted = WorkState::Admitted->value;
            $workReady = WorkState::Ready->value;
            $sub->selectRaw('1')
                ->from('prc_browsehub_task_links as l')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->whereColumn('l.task_id', $alias.'.id')
                ->where('l.is_active', true)
                ->where($alias.'.consumer_ref', new Expression('w.id::text'))
                ->where($alias.'.consumer_key', new Expression("'".TaskKind::CONSUMER_PREFIX."' || l.task_kind"))
                ->whereRaw('l.document_id IS NOT DISTINCT FROM w.document_id')
                ->whereRaw("(w.state IN ('{$workReady}', '{$workAdmitted}', '{$workRunning}')
                    OR (w.state = '{$workDeferred}' AND (w.reason_code = '{$deferWaitingRemoteJob}' OR w.due_at <= clock_timestamp())))");
            if ($claiming) {
                // A queued transfer may outlive the switch that allowed its creation.
                // Keep the owner and let already leased transfers finish normally.
                $sub->where(static function (Builder $conditions) use ($alias): void {
                    $conditions->where('l.task_kind', '<>', TaskKind::Document->value)
                        ->orWhere($alias.'.status', '<>', TaskStatus::Pending->value)
                        ->orWhereRaw(DocumentAccessReadRepository::downloadPermissionSql());
                });
            }
        });

        $query->whereNotExists(static function (Builder $sub) use ($alias): void {
            $stageStatusRefresh = StageCode::StatusRefresh->value;
            $taskKindListingCsv = TaskKind::ListingCsv->value;
            $scopeAcquisition = ScopeKind::Acquisition->value;
            $taskKindDetailPart = TaskKind::DetailPart->value;
            $scopeDocuments = ScopeKind::Documents->value;
            $taskKindDocument = TaskKind::Document->value;
            $scopeSystem = ScopeKind::System->value;
            $sub->selectRaw('1')
                ->from('prc_control_scopes as cs')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', $alias.'.id')
                ->join('prc_process_work as w', 'w.id', '=', 'l.work_id')
                ->leftJoin('prc_documents as d', 'd.id', '=', 'l.document_id')
                ->leftJoin('prc_platforms as pl', 'pl.id', '=', 'd.platform_id')
                ->leftJoin('prc_platforms as wp', 'wp.id', '=', 'w.platform_id')
                ->where('cs.desired_mode', ControlMode::Paused->value)
                ->where('l.is_active', true)
                ->whereRaw("(
                    cs.scope_key = '{$scopeSystem}'
                    OR (
                        l.task_kind = '{$taskKindDocument}'
                        AND cs.scope_key IN (
                            '{$scopeDocuments}',
                            'documents:stage:download',
                            'documents:platform:' || COALESCE({$alias}.namespace, pl.code, wp.code, '')
                        )
                    )
                    OR (
                        l.task_kind IN ('{$taskKindListingCsv}', '{$taskKindDetailPart}')
                        AND cs.scope_key IN (
                            '{$scopeAcquisition}',
                            'acquisition:platform:' || COALESCE({$alias}.namespace, pl.code, wp.code, ''),
                            CASE
                                WHEN l.task_kind = '{$taskKindListingCsv}' THEN 'acquisition:stage:listing'
                                WHEN w.stage = '{$stageStatusRefresh}' THEN 'acquisition:stage:status_refresh'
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
