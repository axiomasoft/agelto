<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use Carbon\CarbonImmutable;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class PipelineDiagnosticsRepository
{
    public function stuckWork(AnalysisStep $step, int $minutes): int
    {
        return DB::table('prc_process_work')->where('stage', $step->value)->where('state', WorkState::Running->value)
            ->whereRaw('lease_until<clock_timestamp()')->whereRaw("updated_at<clock_timestamp()-(? * interval '1 minute')", [$minutes])->count();
    }

    /** @return Collection<int, \stdClass> */
    public function stuckDocuments(int $minutes): Collection
    {
        return Document::query()
            ->whereIn('status', [DocumentStatus::Discovered->value, DocumentStatus::Downloaded->value, DocumentStatus::Prepared->value])
            ->where('failed_permanently', false)
            ->whereRaw(sql: "updated_at <= clock_timestamp() - (? * interval '1 minute')", bindings: [$minutes])
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->get();
    }

    public function unknownScreenings(int $windowHours): int
    {
        return Analysis::query()
            ->where('step', AnalysisStep::Screening->value)
            ->whereRaw(sql: "updated_at >= clock_timestamp() - (? * interval '1 hour')", bindings: [$windowHours])
            ->whereRaw("result->'decision'->>'reason' = ?", [ScreeningDecisionReason::UnknownType->value])
            ->count();
    }

    public function unprocessable(int $windowHours): int
    {
        return Document::query()
            ->where('status', DocumentStatus::Unprocessable->value)
            ->whereRaw(sql: "updated_at >= clock_timestamp() - (? * interval '1 hour')", bindings: [$windowHours])
            ->count();
    }

    public function mismatches(int $windowHours): int
    {
        return Estimate::query()
            ->whereIn('validation_status', [EstimateValidationStatus::Suspicious->value, EstimateValidationStatus::Invalid->value])
            ->whereRaw(sql: "updated_at >= clock_timestamp() - (? * interval '1 hour')", bindings: [$windowHours])
            ->count();
    }

    /** @return Collection<int, LlmModel> */
    public function routedModelsWithEndDate(): Collection
    {
        return LlmModel::query()
            ->where('is_active', true)
            ->whereNotNull('eol_date')
            ->whereHas('routingPolicies', static function ($query): void {
                $query->where('is_active', true);
            })
            ->orderBy('sort_order')
            ->get();
    }

    public function backlog(): int
    {
        return Document::query()
            ->whereIn('status', [DocumentStatus::Downloaded->value, DocumentStatus::Prepared->value])
            ->where('failed_permanently', false)
            ->count();
    }

    public function outcomes(int $windowHours): ?\stdClass
    {
        return DB::table('prc_process_transitions as t')->join('prc_process_work as w', 'w.id', '=', 't.work_id')
            ->where('t.entity_kind', TransitionEntityKind::Work->value)->whereIn('w.stage', [StageCode::Screening->value, StageCode::Extraction->value])
            ->whereRaw(sql: "t.occurred_at >= clock_timestamp() - (? * interval '1 hour')", bindings: [$windowHours])
            ->whereIn('t.new_state', [WorkState::Succeeded->value, WorkState::FailedItem->value])
            ->selectRaw("COUNT(*) AS total, COUNT(*) FILTER (WHERE t.new_state = '".WorkState::FailedItem->value."') AS failed")
            ->first();
    }

    public function hasBacklog(): bool
    {
        return Document::query()
            ->whereIn('status', [DocumentStatus::Downloaded->value, DocumentStatus::Prepared->value])
            ->where('failed_permanently', false)
            ->exists();
    }

    public function recentCompletions(int $minutes): bool
    {
        return DB::table('prc_process_transitions as t')->join('prc_process_work as w', 'w.id', '=', 't.work_id')
            ->where('t.entity_kind', TransitionEntityKind::Work->value)->whereIn('w.stage', [StageCode::Screening->value, StageCode::Extraction->value])
            ->where('t.new_state', WorkState::Succeeded->value)
            ->whereRaw(sql: "t.occurred_at >= clock_timestamp() - (? * interval '1 minute')", bindings: [$minutes])
            ->exists();
    }

    /** @return Collection<int|string, \stdClass> */
    public function documentTotals(): Collection
    {
        return Document::query()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->get()
            ->keyBy('status');
    }

    /** @return Collection<int, \stdClass> */
    public function stageTotals(): Collection
    {
        return DB::table('prc_process_work')->whereIn('stage', [StageCode::Download->value, StageCode::Prepare->value, StageCode::Screening->value, StageCode::Extraction->value, StageCode::Publication->value])
            ->selectRaw('stage, state, count(*) as total')
            ->groupBy('stage', 'state')
            ->get();
    }

    /** @return Collection<int, \stdClass> */
    public function unprocessableByReason(): Collection
    {
        return Document::query()
            ->where('status', DocumentStatus::Unprocessable->value)
            ->toBase()
            ->selectRaw("split_part(last_error, ':', 2) as reason, count(*) as total")
            ->groupBy('reason')
            ->get();
    }

    public function borderline(): int
    {
        return Analysis::query()
            ->where('step', AnalysisStep::Screening->value)
            ->whereRaw("result->'decision'->>'reason' = ?", [ScreeningDecisionReason::BorderlineConfidence->value])
            ->count();
    }

    /** @return Collection<int, \stdClass> */
    public function blockedAndDeferred(): Collection
    {
        return DB::table('prc_process_work')
            ->whereIn('stage', [StageCode::Download->value, StageCode::Prepare->value, StageCode::Screening->value, StageCode::Extraction->value, StageCode::Publication->value])
            ->whereIn('state', [WorkState::Blocked->value, WorkState::Deferred->value])
            ->selectRaw("stage, state, COALESCE(reason_code, 'none') as reason_code, count(*) as total")
            ->groupBy('stage', 'state', 'reason_code')
            ->orderByDesc('total')
            ->limit(15)
            ->get();
    }

    /** @return list<string> */
    public function pausedScopes(): array
    {
        return array_values(DB::table('prc_control_scopes')
            ->where('desired_mode', ControlMode::Paused->value)
            ->where(static function (Builder $query): void {
                $query->where('scope_key', ScopeKind::System->value)
                    ->orWhere('scope_key', ScopeKind::Documents->value)
                    ->orWhere('scope_key', 'like', 'documents:%');
            })
            ->orderBy('scope_key')
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->all());
    }

    public function openPeriods(): int
    {
        return DB::table('llm_budget_periods')
            ->whereRaw('period_start <= clock_timestamp() AND period_end > clock_timestamp()')
            ->count();
    }

    public function availablePeriods(): int
    {
        return DB::table('llm_budget_periods')
            ->whereRaw('period_start <= clock_timestamp() AND period_end > clock_timestamp() AND (spent + reserved) < cap')
            ->count();
    }

    public function preparedSince(CarbonImmutable $since): int
    {
        return Document::query()
            ->whereNotIn('status', [DocumentStatus::Discovered->value, DocumentStatus::Downloaded->value])
            ->where('updated_at', '>=', $since)
            ->count();
    }

    public function failedSince(CarbonImmutable $since): int
    {
        return Document::query()
            ->where('failed_permanently', true)
            ->where('updated_at', '>=', $since)
            ->count();
    }

    /** @return Collection<string,int> */
    public function analysisSince(AnalysisStep $step, CarbonImmutable $since): Collection
    {
        /** @var Collection<string,int> $totals */
        $totals = DB::table('prc_process_transitions as t')
            ->join('prc_process_work as w', 'w.id', '=', 't.work_id')
            ->where('t.entity_kind', TransitionEntityKind::Work->value)->where('w.stage', $step->value)
            ->where('t.occurred_at', '>=', $since)
            ->whereIn('t.new_state', [WorkState::Succeeded->value, WorkState::FailedItem->value])
            ->selectRaw('t.new_state, count(*) as total')->groupBy('t.new_state')
            ->pluck('total', 'new_state');

        return $totals;
    }
}
