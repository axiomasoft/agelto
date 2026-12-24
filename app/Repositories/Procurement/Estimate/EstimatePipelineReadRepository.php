<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Enums\Llm\BillingMode;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Process\Support\TelemetryValue;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type ExtractionIssue array{run_id: string, work_id: string, document_id: int, stage: string, reason_code: string, timeout_phase: ?string, complexity_tier: ?string, source_pages: ?int, windows_complete: int, windows_total: int, publication_status: string, updated_at: string}
 */
final readonly class EstimatePipelineReadRepository
{
    /** @return array<string, int> */
    public function documentStatuses(): array
    {
        $statuses = [];
        foreach (DocumentStatus::cases() as $case) {
            $statuses[$case->value] = 0;
        }

        $rows = DB::table('prc_documents')
            ->whereNull('removed_at')
            ->selectRaw('status, count(*) AS total')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $statuses[TelemetryValue::text($row->status)] = TelemetryValue::count($row->total);
        }

        return $statuses;
    }

    /** @return array<string, int> */
    public function trackDistribution(): array
    {
        $distribution = [
            AnalysisTrack::Track1Native->value => 0,
            AnalysisTrack::Track2aHybridExcel->value => 0,
            AnalysisTrack::Track2aSmetaRuStructured->value => 0,
            AnalysisTrack::Track2bExcelLlm->value => 0,
            AnalysisTrack::Track3Llm->value => 0,
            AnalysisTrack::NonEstimate->value => 0,
            'unspecified' => 0,
        ];

        $rows = DB::table('prc_analysis_runs')
            ->selectRaw("COALESCE(analysis_track, 'unspecified') AS track, count(*) AS total")
            ->groupBy('track')
            ->get();

        foreach ($rows as $row) {
            $track = TelemetryValue::text($row->track);
            $distribution[$track] = ($distribution[$track] ?? 0) + TelemetryValue::count($row->total);
        }

        return $distribution;
    }

    /**
     * @return array{
     *     prepare_reused: int,
     *     analysis_reused: int,
     *     sibling_docs_dedup: int,
     *     sibling_estimates_dedup: int,
     *     estimated_saved_usd: ?string,
     *     estimated_saved_by_currency: array<string, string>,
     *     estimated_saved_by_currency_exact: array<string, string>,
     *     estimated_saved_unknown_calls: int,
     * }
     */
    public function dedupAndReuse(): array
    {
        $prepareReused = (int) DB::table('prc_document_representations')->whereRaw("meta->>'reused_from_representation_id' IS NOT NULL")->count();

        $analysisReused = (int) DB::table('prc_analysis_runs')->whereNotNull('reused_from_run_id')->count();

        $siblingDocsDedup = (int) DB::table('prc_documents')
            ->where(function (Builder $query): void {
                $query->whereNotNull('deduplicated_by_document_id')
                    ->orWhere('status', DocumentStatus::DeduplicatedSibling->value);
            })
            ->count();

        $siblingEstimatesDedup = (int) DB::table('prc_estimates')->whereNotNull('duplicate_of_estimate_id')->count();

        /** @var array<string, numeric-string> $exactByCurrency */
        $exactByCurrency = [];
        $unknownCostCalls = 0;

        if ($analysisReused > 0) {
            $query = DB::table('prc_analysis_runs as reused')
                ->join('prc_analysis_llm_requests as req', 'req.analysis_run_id', '=', 'reused.reused_from_run_id')
                ->join('llm_provider_calls as call', 'call.physical_call_id', '=', 'req.physical_call_id')
                ->join('llm_provider_requests as lreq', 'lreq.logical_request_id', '=', 'call.logical_request_id')
                ->leftJoin('llm_budget_reservations as res', 'res.id', '=', 'call.reservation_id')
                ->leftJoin('llm_budget_periods as period', 'period.id', '=', 'res.period_id')
                ->leftJoin('llm_budget_accounts as acc', static function (JoinClause $join): void {
                    $join->on('acc.account_id', '=', 'call.account_id')
                        ->whereRaw('(period.currency IS NULL OR acc.currency = period.currency)');
                });

            $currencyExpr = "UPPER(COALESCE(NULLIF(BTRIM(period.currency), ''), NULLIF(BTRIM(acc.currency), ''), 'UNKNOWN'))";

            $rows = $query
                ->whereNotNull('reused.reused_from_run_id')
                ->whereRaw("COALESCE(lreq.context_json->>'billing_mode', lreq.context_json->'options'->>'billing_mode', '') <> '".BillingMode::SubscriptionQuota->value."'")
                ->selectRaw("{$currencyExpr} AS currency")
                ->selectRaw('ROUND(COALESCE(SUM(call.cost_actual), 0), 8)::text AS total_cost')
                ->selectRaw('COUNT(*) FILTER (WHERE call.cost_actual IS NOT NULL) AS known_calls')
                ->selectRaw('COUNT(*) FILTER (WHERE call.cost_actual IS NULL) AS unknown_calls')
                ->groupByRaw($currencyExpr)
                ->get();

            foreach ($rows as $row) {
                $unknownCostCalls += TelemetryValue::count($row->unknown_calls);
                if (TelemetryValue::count($row->known_calls) === 0) {
                    continue;
                }
                $amount = $this->normalizeDecimal($row->total_cost);
                if ($amount === null) {
                    continue;
                }
                $currency = is_string($row->currency) && trim($row->currency) !== ''
                    ? strtoupper(trim($row->currency))
                    : 'UNKNOWN';
                $exactByCurrency[$currency] = bcadd($exactByCurrency[$currency] ?? '0.00000000', $amount, 8);
            }
        }

        ksort($exactByCurrency);
        /** @var array<string, string> $displayByCurrency */
        $displayByCurrency = [];
        foreach ($exactByCurrency as $currency => $exactAmount) {
            $displayByCurrency[$currency] = bcround($exactAmount, 2, \RoundingMode::HalfAwayFromZero);
        }

        $savedUsd = $displayByCurrency['USD'] ?? ($displayByCurrency === [] && $unknownCostCalls === 0 ? '0.00' : null);

        return [
            'prepare_reused' => $prepareReused,
            'analysis_reused' => $analysisReused,
            'sibling_docs_dedup' => $siblingDocsDedup,
            'sibling_estimates_dedup' => $siblingEstimatesDedup,
            'estimated_saved_usd' => $savedUsd,
            'estimated_saved_by_currency' => $displayByCurrency,
            'estimated_saved_by_currency_exact' => $exactByCurrency,
            'estimated_saved_unknown_calls' => $unknownCostCalls,
        ];
    }

    /** @return list<ExtractionIssue> */
    public function extractionIssues(): array
    {
        $latestPerRun = DB::table('prc_process_work as w')
            ->leftJoin('prc_analysis_windows as aw', 'aw.id', '=', 'w.analysis_window_id')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('coalesce(w.analysis_run_id, aw.run_id)'))
            ->join('prc_document_versions as v', 'v.current_analysis_run_id', '=', 'r.id')
            ->join('prc_documents as d', 'd.current_version_id', '=', 'v.id')
            ->whereNull('d.removed_at')
            ->where('r.publication_status', PublicationStatus::Unpublished->value)
            ->whereIn('w.stage', [StageCode::Extraction->value, StageCode::Publication->value])
            ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value])
            ->distinct('r.id')
            ->orderBy('r.id')
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->select(['r.id as run_id', 'w.id as work_id', 'd.id as document_id', 'r.complexity_tier', 'r.publication_status', 'w.stage', 'w.reason_code', 'w.updated_at'])
            ->selectRaw("case when jsonb_typeof(r.declared_coverage->'source'->'page_count') = 'number'
                then (r.declared_coverage->'source'->>'page_count')::numeric end as source_pages");

        $issues = DB::query()->fromSub($latestPerRun, 'current_issues')
            ->orderByRaw("case when complexity_tier = 'high' then 0 else 1 end")
            ->orderByRaw('source_pages desc nulls last')
            ->orderByDesc('updated_at')
            ->orderBy('run_id')
            ->limit(10);

        $coverage = DB::table('prc_analysis_windows as aw_progress')
            ->whereColumn('aw_progress.run_id', 'issue.run_id')
            ->selectRaw("count(*) as windows_total, count(*) filter (where aw_progress.state = 'complete') as windows_complete");

        $timeout = DB::table('prc_analysis_llm_requests as mapping')
            ->join('llm_provider_calls as call', 'call.physical_call_id', '=', 'mapping.physical_call_id')
            ->join('pxm_attempts as attempt', 'attempt.physical_attempt_id', '=', 'mapping.physical_call_id')
            ->join('pxm_observations as observation', 'observation.attempt_id', '=', 'attempt.id')
            ->whereColumn('mapping.work_id', 'issue.work_id')
            ->where('issue.reason_code', BlockedReason::ProviderResultUnknown->value)
            ->where('mapping.recovery_active', true)
            ->where('call.outcome', ReceiptOutcome::Unknown->value)
            ->where('observation.classification', 'transport_failure')
            ->whereRaw("observation.evidence->'result'->>'failure' = 'timeout'")
            ->orderByDesc('observation.observed_at')
            ->orderByDesc('observation.id')
            ->limit(1)
            ->selectRaw("case when jsonb_path_exists(observation.evidence, '$.result.llm_timeout_tls_handshake_ms ? (@ > 0)')
                then 'response' else 'unknown' end as timeout_phase");

        $rows = DB::query()->fromSub($issues, 'issue')
            ->leftJoinLateral($coverage, 'coverage')
            ->leftJoinLateral($timeout, 'transport')
            ->orderByRaw("case when issue.complexity_tier = 'high' then 0 else 1 end")
            ->orderByRaw('issue.source_pages desc nulls last')
            ->orderByDesc('issue.updated_at')
            ->orderBy('issue.run_id')
            ->get(['issue.*', 'coverage.windows_total', 'coverage.windows_complete', 'transport.timeout_phase']);

        return array_values($rows->map(static fn (object $row): array => [
            'run_id' => TelemetryValue::text($row->run_id),
            'work_id' => TelemetryValue::text($row->work_id),
            'document_id' => TelemetryValue::count($row->document_id),
            'stage' => TelemetryValue::text($row->stage),
            'reason_code' => is_string($row->reason_code) && $row->reason_code !== '' ? $row->reason_code : 'unknown',
            'timeout_phase' => is_string($row->timeout_phase) ? $row->timeout_phase : null,
            'complexity_tier' => is_string($row->complexity_tier) ? $row->complexity_tier : null,
            'source_pages' => is_numeric($row->source_pages) ? TelemetryValue::count($row->source_pages) : null,
            'windows_complete' => TelemetryValue::count($row->windows_complete),
            'windows_total' => TelemetryValue::count($row->windows_total),
            'publication_status' => TelemetryValue::text($row->publication_status),
            'updated_at' => TelemetryValue::text($row->updated_at),
        ])->all());
    }

    public function discrepancyFlaggedCount(): int
    {
        return $this->primaryDiscrepancyQuery()->count();
    }

    /** @return list<array{id: int, estimate_number: ?string, total_amount: ?string, currency: ?string, procurement_id: ?int, document_id: ?int, updated_at: string}> */
    public function recentDiscrepancyEstimates(): array
    {
        $rows = $this->primaryDiscrepancyQuery()
            ->with('documentVersion:id,document_id')
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get([
                'id',
                'document_version_id',
                'estimate_number',
                'total_amount',
                'currency',
                'procurement_id',
                'updated_at',
            ]);

        $result = [];
        foreach ($rows as $estimate) {
            $updatedAt = $estimate->getAttribute('updated_at');
            $rawUpdatedAt = $estimate->getRawOriginal('updated_at');
            $formattedUpdatedAt = $updatedAt instanceof \DateTimeInterface
                ? $updatedAt->format('Y-m-d H:i:s')
                : TelemetryValue::text($rawUpdatedAt);

            $result[] = [
                'id' => (int) $estimate->id,
                'estimate_number' => is_string($estimate->estimate_number) ? $estimate->estimate_number : null,
                'total_amount' => $this->normalizeDecimal($estimate->total_amount),
                'currency' => is_string($estimate->currency) ? $estimate->currency : null,
                'procurement_id' => $estimate->getAttribute('procurement_id') !== null ? TelemetryValue::count($estimate->getAttribute('procurement_id')) : null,
                'document_id' => $estimate->documentVersion?->document_id,
                'updated_at' => $formattedUpdatedAt,
            ];
        }

        return $result;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Estimate>
     */
    private function primaryDiscrepancyQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Estimate::query()
            ->publicPlatform()
            ->primary()
            ->where('validation_status', EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value)
            ->whereHas('documentVersion.document', static function ($documents): void {
                $documents->whereNull('removed_at')
                    ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id');
            });
    }

    /** @return numeric-string|null */
    private function normalizeDecimal(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $str = trim((string) $value);

        return preg_match('/^-?\d+(?:\.\d+)?$/', $str) === 1 && is_numeric($str) ? $str : null;
    }
}
