<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ProcessLedgerReadRepository
{
    public function openIncidents(): int
    {
        return DB::table('prc_process_incidents')->where('state', 'open')->count();
    }

    /** @return Collection<int, \stdClass> */
    public function topIncidents(): Collection
    {
        return DB::table('prc_process_incidents')
            ->where('state', 'open')
            ->selectRaw('kind, scope_key, count(*) as total')
            ->groupBy('kind', 'scope_key')
            ->orderByDesc('total')
            ->orderBy('kind')
            ->limit(5)
            ->get();
    }

    public function blocked(): int
    {
        return DB::table('prc_process_work')
            ->where('state', 'blocked')
            ->whereRaw("reason_code IS DISTINCT FROM 'paused'")
            ->count();
    }

    /** @return Collection<int, \stdClass> */
    public function topBlocked(): Collection
    {
        return DB::table('prc_process_work')
            ->where('state', 'blocked')
            ->whereRaw("reason_code IS DISTINCT FROM 'paused'")
            ->selectRaw("stage, COALESCE(reason_code, 'unknown') AS reason_code, count(*) AS total")
            ->groupBy('stage', 'reason_code')
            ->orderByDesc('total')
            ->orderBy('stage')
            ->limit(5)
            ->get();
    }

    public function staleOutbox(): int
    {
        return DB::table('prc_process_outbox')
            ->whereNull('published_at')
            ->whereRaw("available_at < clock_timestamp() - interval '15 minutes'")
            ->count();
    }

    public function latestHeartbeat(DaemonKind $kind): ?object
    {
        return DB::table('prc_process_daemon_heartbeats')
            ->where('daemon', $kind->value)
            ->orderByDesc('last_tick_at')
            ->first(['last_tick_at', 'last_error_code']);
    }

    /** @return Collection<int, \stdClass> */
    public function orderedHolds(): Collection
    {
        return DB::table('prc_process_handler_holds')->where('state', 'held')->orderBy('stage')->get(['stage', 'handler_version']);
    }

    public function hasHeartbeats(): bool
    {
        return DB::table('prc_process_daemon_heartbeats')->exists();
    }

    /** @return list<string> */
    public function pausedDocumentScopes(PlatformCode $platform): array
    {
        return array_values(DB::table('prc_control_scopes')
            ->where('desired_mode', 'paused')
            ->where(static function (Builder $query) use ($platform): void {
                $query->where('scope_key', 'system')
                    ->orWhere('scope_key', 'documents')
                    ->orWhere('scope_key', 'like', 'documents:stage:%')
                    ->orWhere('scope_key', 'documents:platform:'.$platform->value);
            })
            ->orderBy('scope_key')
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->all());
    }

    public function lastError(DaemonKind $kind): mixed
    {
        return DB::table('prc_process_daemon_heartbeats')
            ->where('daemon', $kind->value)
            ->orderByDesc('last_tick_at')
            ->value('last_error_code');
    }

    /** @return list<object> */
    public function workByStage(): array
    {
        /** @var list<\stdClass> $rows */
        $rows = DB::select("
            WITH work_flags AS (
                SELECT
                    w.stage,
                    w.cohort_key,
                    (
                        (
                            w.state IN ('ready', 'admitted')
                            OR (w.state = 'deferred' AND w.due_at <= clock_timestamp())
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM prc_operation_intents i
                            WHERE i.id = w.intent_id AND i.state = 'pending'
                        )
                    ) AS is_due,
                    (w.state = 'blocked' AND w.reason_code = 'paused') AS is_paused,
                    (w.state = 'deferred' AND w.reason_code = 'waiting_remote_job' AND w.due_at > clock_timestamp()) AS is_waiting_remote,
                    (w.state = 'deferred' AND w.reason_code = 'storage_unavailable' AND w.due_at > clock_timestamp()) AS is_storage_unavailable,
                    (w.state = 'deferred' AND w.reason_code = 'no_route' AND w.due_at > clock_timestamp()) AS is_no_route,
                    EXTRACT(EPOCH FROM (clock_timestamp() - LEAST(w.created_at, w.updated_at))) AS age_seconds
                FROM prc_process_work w
            )
            SELECT
                stage,
                cohort_key,
                COUNT(*) FILTER (WHERE is_due) AS due_count,
                COUNT(*) FILTER (WHERE is_paused) AS paused_count,
                COUNT(*) FILTER (WHERE is_waiting_remote) AS waiting_remote_count,
                COUNT(*) FILTER (WHERE is_storage_unavailable) AS storage_unavailable_count,
                COUNT(*) FILTER (WHERE is_no_route) AS no_route_count,
                COALESCE(MAX(age_seconds) FILTER (WHERE is_due)::int, 0) AS oldest_due_age_seconds
            FROM work_flags
            GROUP BY stage, cohort_key
        ");

        return $rows;
    }

    /** @return Collection<int, mixed> */
    public function pausedKeys(): Collection
    {
        return DB::table('prc_control_scopes')->where('desired_mode', 'paused')->pluck('scope_key');
    }

    /** @return Collection<int, \stdClass> */
    public function heldHandlers(): Collection
    {
        return DB::table('prc_process_handler_holds')->where('state', 'held')->get(['stage', 'handler_version']);
    }

    public function hasRecentStageCompletion(string $stage, int $minutes): bool
    {
        return DB::table('prc_process_transitions as t')
            ->join('prc_process_work as w', 'w.id', '=', 't.work_id')
            ->where('t.entity_kind', 'work')
            ->where('w.stage', $stage)
            ->where('t.new_state', 'succeeded')
            ->whereRaw("t.occurred_at >= clock_timestamp() - (? * interval '1 minute')", [$minutes])
            ->exists();
    }

    public function latestDaemonInstance(DaemonKind $kind): ?object
    {
        return DB::table('prc_process_daemon_heartbeats')
            ->where('daemon', $kind->value)
            ->orderByDesc('last_tick_at')
            ->first(['instance_id', 'host', 'pid', 'last_tick_at', 'last_error_code']);
    }

    public function transitionSequence(ProcessUuid $id): mixed
    {
        return DB::table('prc_process_runs')->where('id', $id->value)->value('transition_seq');
    }

    /** @return list<mixed> */
    public function orderedPausedKeys(): array
    {
        return array_values(DB::table('prc_control_scopes')->where('desired_mode', 'paused')->orderBy('scope_key')->pluck('scope_key')->all());
    }

    /** @template T of Model
     * @param EloquentBuilder<T> $query */
    public function visibleOpenIncidents(EloquentBuilder $query): int
    {
        return $query->where('state', 'open')->count();
    }
}
