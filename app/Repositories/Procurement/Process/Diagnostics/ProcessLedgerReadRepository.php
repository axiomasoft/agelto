<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Governance\IncidentState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ProcessLedgerReadRepository
{
    public function openIncidents(): int
    {
        return DB::table('prc_process_incidents')->where('state', IncidentState::Open->value)->count();
    }

    /** @return Collection<int, \stdClass> */
    public function topIncidents(): Collection
    {
        return DB::table('prc_process_incidents')
            ->where('state', IncidentState::Open->value)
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
            ->where('state', WorkState::Blocked->value)
            ->whereRaw("reason_code IS DISTINCT FROM '".BlockedReason::Paused->value."'")
            ->count();
    }

    /** @return Collection<int, \stdClass> */
    public function topBlocked(): Collection
    {
        return DB::table('prc_process_work')
            ->where('state', WorkState::Blocked->value)
            ->whereRaw("reason_code IS DISTINCT FROM '".BlockedReason::Paused->value."'")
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

    /** @return Collection<int, \stdClass> */
    public function orderedHolds(): Collection
    {
        return DB::table('prc_process_handler_holds')->where('state', HandlerEligibility::Held->value)->orderBy('stage')->get(['stage', 'handler_version']);
    }

    /** @return list<string> */
    public function pausedDocumentScopes(PlatformCode $platform): array
    {
        return array_values(DB::table('prc_control_scopes')
            ->where('desired_mode', ControlMode::Paused->value)
            ->where(static function (Builder $query) use ($platform): void {
                $query->where('scope_key', ScopeKind::System->value)
                    ->orWhere('scope_key', ScopeKind::Documents->value)
                    ->orWhere('scope_key', 'like', 'documents:stage:%')
                    ->orWhere('scope_key', ControlScopeKey::platform(ScopeKind::Documents, $platform->value)->value);
            })
            ->orderBy('scope_key')
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->all());
    }

    /** @return list<LedgerRow> */
    public function workByStage(): array
    {
        $blockedPaused = BlockedReason::Paused->value;
        $workBlocked = WorkState::Blocked->value;
        $workDeferred = WorkState::Deferred->value;
        $workAdmitted = WorkState::Admitted->value;
        $workReady = WorkState::Ready->value;
        $deferNoRoute = DeferralReason::NoRoute->value;
        $deferStorageUnavailable = DeferralReason::StorageUnavailable->value;
        $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;
        $intentPending = IntentState::Pending->value;

        return LedgerRow::all("
            WITH observation AS MATERIALIZED (SELECT clock_timestamp() AS measured_at),
            work_flags AS (
                SELECT
                    w.stage,
                    w.cohort_key,
                    (
                        (
                            w.state IN ('{$workReady}', '{$workAdmitted}')
                            OR (w.state = '{$workDeferred}' AND w.due_at <= observation.measured_at)
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM prc_operation_intents i
                            WHERE i.id = w.intent_id AND i.state = '{$intentPending}'
                        )
                    ) AS is_due,
                    (w.state = '{$workBlocked}' AND w.reason_code = '{$blockedPaused}') AS is_paused,
                    (w.state = '{$workDeferred}' AND w.reason_code = '{$deferWaitingRemoteJob}' AND w.due_at > observation.measured_at) AS is_waiting_remote,
                    (w.state = '{$workDeferred}' AND w.reason_code = '{$deferStorageUnavailable}' AND w.due_at > observation.measured_at) AS is_storage_unavailable,
                    (w.state = '{$workDeferred}' AND w.reason_code = '{$deferNoRoute}' AND w.due_at > observation.measured_at) AS is_no_route,
                    GREATEST(0, EXTRACT(EPOCH FROM (observation.measured_at - CASE
                        WHEN w.state = '{$workDeferred}' THEN w.due_at
                        WHEN w.state = '{$workAdmitted}' THEN w.updated_at
                        ELSE LEAST(w.created_at, w.updated_at) END))) AS age_seconds
                FROM prc_process_work w CROSS JOIN observation
                WHERE w.state IN ('{$workReady}', '{$workAdmitted}', '{$workDeferred}')
                    OR (w.state = '{$workBlocked}' AND w.reason_code = '{$blockedPaused}')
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
    }

    /** @return Collection<int, mixed> */
    public function pausedKeys(): Collection
    {
        return DB::table('prc_control_scopes')->where('desired_mode', ControlMode::Paused->value)->pluck('scope_key');
    }

    /** @return Collection<int, \stdClass> */
    public function heldHandlers(): Collection
    {
        return DB::table('prc_process_handler_holds')->where('state', HandlerEligibility::Held->value)->get(['stage', 'handler_version']);
    }

    /**
     * @param  array<string, int>  $minutesByStage
     * @return array<string, true>
     */
    public function recentlyCompletedStages(array $minutesByStage): array
    {
        if ($minutesByStage === []) {
            return [];
        }

        $rows = LedgerRow::all("
            WITH observation AS MATERIALIZED (SELECT clock_timestamp() AS measured_at)
            SELECT limits.key AS stage
            FROM jsonb_each_text(?::jsonb) limits CROSS JOIN observation
            WHERE EXISTS (
                SELECT 1 FROM prc_process_transitions t
                JOIN prc_process_work w ON w.id = t.work_id
                WHERE t.entity_kind = '".TransitionEntityKind::Work->value."' AND t.new_state = '".WorkState::Succeeded->value."' AND w.stage = limits.key
                    AND t.occurred_at >= observation.measured_at - make_interval(mins => limits.value::int)
            )
        ", [json_encode($minutesByStage, JSON_THROW_ON_ERROR)]);

        $completed = [];
        foreach ($rows as $row) {
            $completed[$row->string('stage')] = true;
        }

        return $completed;
    }

    public function transitionSequence(ProcessUuid $id): mixed
    {
        return DB::table('prc_process_runs')->where('id', $id->value)->value('transition_seq');
    }

    /** @return list<mixed> */
    public function orderedPausedKeys(): array
    {
        return array_values(DB::table('prc_control_scopes')->where('desired_mode', ControlMode::Paused->value)->orderBy('scope_key')->pluck('scope_key')->all());
    }

    /** @template T of Model
     * @param EloquentBuilder<T> $query */
    public function visibleOpenIncidents(EloquentBuilder $query): int
    {
        return $query->where('state', IncidentState::Open->value)->count();
    }
}
