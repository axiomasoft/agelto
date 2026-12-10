<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Models\Llm\LlmAccount;
use App\Models\Procurement\Estimate\Estimate;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Read-only telemetry aggregator for the estimate pipeline control center UI.
 * Never mutates Process ledger tables or settings.
 *
 * @phpstan-type ExtractionIssue array{run_id: string, work_id: string, document_id: int, stage: string, reason_code: string, timeout_phase: ?string, complexity_tier: ?string, source_pages: ?int, windows_complete: int, windows_total: int, publication_status: string, updated_at: string}
 */
final readonly class EstimatePipelineTelemetryService
{
    /** @var list<string> */
    private const array LANE_ORDER = [
        'download',
        'prepare',
        'analysis',
        'analysis.screening',
        'analysis.extraction',
        'publication',
    ];

    /** @var list<string> */
    private const array STAGE_ORDER = [
        'download',
        'prepare',
        'screening',
        'extraction',
        'publication',
    ];

    /**
     * @return array{
     *     automation: array{auto_download_enabled: bool, auto_analysis_enabled: bool, download_max_parallel: int, prepare_max_parallel: int, analysis_max_parallel_documents: int, publication_max_parallel: int},
     *     lanes: list<array{lane_key: string, active: int, outstanding: int, max_running: int, max_outstanding: int}>,
     *     queues: list<array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}>,
     *     document_statuses: array<string, int>,
     *     track_distribution: array<string, int>,
     *     dedup_reuse: array{
     *         prepare_reused: int,
     *         analysis_reused: int,
     *         sibling_docs_dedup: int,
     *         sibling_estimates_dedup: int,
     *         estimated_saved_usd: ?string,
     *         estimated_saved_by_currency: array<string, string>,
     *         estimated_saved_by_currency_exact: array<string, string>,
     *         estimated_saved_unknown_calls: int,
     *     },
     *     recent_failures: list<array{id: string, stage: string, state: string, reason_code: string, document_id: ?int, updated_at: string, transition_seq: int}>,
     *     extraction_issues: list<ExtractionIssue>,
     *     discrepancy_flagged_count: int,
     *     recent_discrepancy_estimates: list<array{id: int, estimate_number: ?string, total_amount: ?string, currency: ?string, procurement_id: ?int, document_id: ?int, updated_at: string}>,
     *     workstations: LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}>,
     *     desktop_queue: array{pending: int, leased: int, uploaded: int, completed: int, failed: int, active_total: int},
     *     llm_accounts: LengthAwarePaginator<int, LlmAccount>,
     * }
     */
    public function snapshot(
        int $accountsPage = 1,
        int $accountsPerPage = 12,
        int $workstationsPage = 1,
        int $workstationsPerPage = 15,
    ): array {
        return [
            'automation' => $this->automationSettings(),
            'lanes' => $this->lanes(),
            'queues' => $this->queues(),
            'document_statuses' => $this->documentStatuses(),
            'track_distribution' => $this->trackDistribution(),
            'dedup_reuse' => $this->dedupAndReuse(),
            'recent_failures' => $this->recentFailures(),
            'extraction_issues' => $this->extractionIssues(),
            'discrepancy_flagged_count' => $this->discrepancyFlaggedCount(),
            'recent_discrepancy_estimates' => $this->recentDiscrepancyEstimates(),
            'workstations' => $this->workstations(max(1, $workstationsPage), max(1, $workstationsPerPage)),
            'desktop_queue' => $this->desktopQueue(),
            'llm_accounts' => $this->llmAccounts(max(1, $accountsPage), max(1, $accountsPerPage)),
        ];
    }

    /**
     * @return array{auto_download_enabled: bool, auto_analysis_enabled: bool, download_max_parallel: int, prepare_max_parallel: int, analysis_max_parallel_documents: int, publication_max_parallel: int}
     */
    private function automationSettings(): array
    {
        try {
            $settings = app(PipelineConcurrencySettings::class);

            return [
                'auto_download_enabled' => $settings->auto_download_enabled,
                'auto_analysis_enabled' => $settings->auto_analysis_enabled,
                'download_max_parallel' => $settings->download_max_parallel,
                'prepare_max_parallel' => $settings->prepare_max_parallel,
                'analysis_max_parallel_documents' => $settings->analysis_max_parallel_documents,
                'publication_max_parallel' => $settings->publication_max_parallel,
            ];
        } catch (MissingSettings|QueryException) {
            return [
                'auto_download_enabled' => true,
                'auto_analysis_enabled' => true,
                'download_max_parallel' => 4,
                'prepare_max_parallel' => 4,
                'analysis_max_parallel_documents' => 4,
                'publication_max_parallel' => 2,
            ];
        }
    }

    /** @return list<array{lane_key: string, active: int, outstanding: int, max_running: int, max_outstanding: int}> */
    private function lanes(): array
    {
        $lanes = DB::table('prc_process_lanes')
            ->whereIn('lane_key', self::LANE_ORDER)
            ->get(['id', 'lane_key', 'max_running', 'max_outstanding'])
            ->keyBy('lane_key');

        $countsByLaneId = [];
        $rows = DB::table('prc_process_reservations')
            ->selectRaw("lane_id, count(*) AS outstanding, count(*) FILTER (WHERE state = 'running') AS running")
            ->groupBy('lane_id')
            ->get();

        foreach ($rows as $row) {
            $countsByLaneId[self::str($row->lane_id)] = [
                'active' => self::int($row->running),
                'outstanding' => self::int($row->outstanding),
            ];
        }

        $result = [];
        foreach (self::LANE_ORDER as $laneKey) {
            $lane = $lanes->get($laneKey);
            if ($lane === null) {
                continue;
            }
            $counts = $countsByLaneId[self::str($lane->id)] ?? ['active' => 0, 'outstanding' => 0];
            $result[] = [
                'lane_key' => $laneKey,
                'active' => $counts['active'],
                'outstanding' => $counts['outstanding'],
                'max_running' => self::int($lane->max_running),
                'max_outstanding' => self::int($lane->max_outstanding),
            ];
        }

        return $result;
    }

    /** @return list<array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}> */
    private function queues(): array
    {
        /** @var array<string, array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}> $byStage */
        $byStage = [];
        foreach (self::STAGE_ORDER as $stage) {
            $byStage[$stage] = [
                'stage' => $stage,
                'ready' => 0,
                'admitted' => 0,
                'running' => 0,
                'deferred' => 0,
                'blocked' => 0,
                'failed_item' => 0,
                'total_pending' => 0,
            ];
        }

        $rows = DB::table('prc_process_work as w')
            ->whereIn('w.stage', self::STAGE_ORDER)
            ->whereIn('w.state', ['ready', 'admitted', 'running', 'deferred', 'blocked', 'failed_item'])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', 'failed_item')
                    ->orWhereNotExists(static function (Builder $sub): void {
                        $sub->select(DB::raw('1'))
                            ->from('prc_process_work as s')
                            ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
                    });
            })
            ->selectRaw('w.stage, w.state, count(*) AS total')
            ->groupBy('w.stage', 'w.state')
            ->get();

        foreach ($rows as $row) {
            $stage = self::str($row->stage);
            $state = self::str($row->state);
            if (! isset($byStage[$stage])) {
                continue;
            }
            $count = self::int($row->total);
            match ($state) {
                'ready' => $byStage[$stage]['ready'] = $count,
                'admitted' => $byStage[$stage]['admitted'] = $count,
                'running' => $byStage[$stage]['running'] = $count,
                'deferred' => $byStage[$stage]['deferred'] = $count,
                'blocked' => $byStage[$stage]['blocked'] = $count,
                'failed_item' => $byStage[$stage]['failed_item'] = $count,
                default => null,
            };
            if (in_array($state, ['ready', 'admitted', 'deferred'], true)) {
                $byStage[$stage]['total_pending'] += $count;
            }
        }

        return array_values($byStage);
    }

    /** @return array<string, int> */
    private function documentStatuses(): array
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
            $statuses[self::str($row->status)] = self::int($row->total);
        }

        return $statuses;
    }

    /** @return array<string, int> */
    private function trackDistribution(): array
    {
        $distribution = [
            'track_1_native' => 0,
            'track_2a_hybrid_excel' => 0,
            'track_2a_smeta_ru_structured' => 0,
            'track_2b_excel_llm' => 0,
            'track_3_llm' => 0,
            'non_estimate' => 0,
            'unspecified' => 0,
        ];

        $rows = DB::table('prc_analysis_runs')
            ->selectRaw("COALESCE(analysis_track, 'unspecified') AS track, count(*) AS total")
            ->groupBy('track')
            ->get();

        foreach ($rows as $row) {
            $track = self::str($row->track);
            $distribution[$track] = ($distribution[$track] ?? 0) + self::int($row->total);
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
    private function dedupAndReuse(): array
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
                ->leftJoin('llm_budget_reservations as res', 'res.id', '=', 'call.reservation_id')
                ->leftJoin('llm_budget_periods as period', 'period.id', '=', 'res.period_id')
                ->leftJoin('llm_budget_accounts as acc', 'acc.account_id', '=', 'call.account_id');

            $currencyExpr = "UPPER(COALESCE(NULLIF(BTRIM(period.currency), ''), NULLIF(BTRIM(acc.currency), ''), 'UNKNOWN'))";

            $rows = $query
                ->whereNotNull('reused.reused_from_run_id')
                ->selectRaw("{$currencyExpr} AS currency")
                ->selectRaw('ROUND(COALESCE(SUM(call.cost_actual), 0), 8)::text AS total_cost')
                ->selectRaw('COUNT(*) FILTER (WHERE call.cost_actual IS NOT NULL) AS known_calls')
                ->selectRaw('COUNT(*) FILTER (WHERE call.cost_actual IS NULL) AS unknown_calls')
                ->groupByRaw($currencyExpr)
                ->get();

            foreach ($rows as $row) {
                $unknownCostCalls += self::int($row->unknown_calls);
                if (self::int($row->known_calls) === 0) {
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

    /** @return list<array{id: string, stage: string, state: string, reason_code: string, document_id: ?int, updated_at: string, transition_seq: int}> */
    private function recentFailures(): array
    {
        $rows = DB::table('prc_process_work as w')
            ->whereIn('w.stage', self::STAGE_ORDER)
            ->whereIn('w.state', ['failed_item', 'blocked'])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', 'failed_item')
                    ->orWhereNotExists(static function (Builder $sub): void {
                        $sub->select(DB::raw('1'))
                            ->from('prc_process_work as s')
                            ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
                    });
            })
            ->orderByDesc('w.updated_at')
            ->limit(10)
            ->get(['w.id', 'w.stage', 'w.state', 'w.reason_code', 'w.document_id', 'w.updated_at', 'w.transition_seq']);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => self::str($row->id),
                'stage' => self::str($row->stage),
                'state' => self::str($row->state),
                'reason_code' => is_string($row->reason_code) && $row->reason_code !== '' ? $row->reason_code : 'unknown',
                'document_id' => $row->document_id !== null ? self::int($row->document_id) : null,
                'updated_at' => self::str($row->updated_at),
                'transition_seq' => self::int($row->transition_seq),
            ];
        }

        return $result;
    }

    /** @return list<ExtractionIssue> */
    private function extractionIssues(): array
    {
        $latestPerRun = DB::table('prc_process_work as w')
            ->leftJoin('prc_analysis_windows as aw', 'aw.id', '=', 'w.analysis_window_id')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('coalesce(w.analysis_run_id, aw.run_id)'))
            ->join('prc_document_versions as v', 'v.current_analysis_run_id', '=', 'r.id')
            ->join('prc_documents as d', 'd.current_version_id', '=', 'v.id')
            ->whereNull('d.removed_at')
            ->where('r.publication_status', 'unpublished')
            ->whereIn('w.stage', ['extraction', 'publication'])
            ->whereIn('w.state', ['blocked', 'failed_item'])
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
            ->where('issue.reason_code', 'provider_result_unknown')
            ->where('mapping.recovery_active', true)
            ->where('call.outcome', 'unknown')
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

        return $rows->map(static fn (object $row): array => [
            'run_id' => self::str($row->run_id),
            'work_id' => self::str($row->work_id),
            'document_id' => self::int($row->document_id),
            'stage' => self::str($row->stage),
            'reason_code' => is_string($row->reason_code) && $row->reason_code !== '' ? $row->reason_code : 'unknown',
            'timeout_phase' => is_string($row->timeout_phase) ? $row->timeout_phase : null,
            'complexity_tier' => is_string($row->complexity_tier) ? $row->complexity_tier : null,
            'source_pages' => is_numeric($row->source_pages) ? self::int($row->source_pages) : null,
            'windows_complete' => self::int($row->windows_complete),
            'windows_total' => self::int($row->windows_total),
            'publication_status' => self::str($row->publication_status),
            'updated_at' => self::str($row->updated_at),
        ])->all();
    }

    private function discrepancyFlaggedCount(): int
    {
        return $this->primaryDiscrepancyQuery()->count();
    }

    /** @return list<array{id: int, estimate_number: ?string, total_amount: ?string, currency: ?string, procurement_id: ?int, document_id: ?int, updated_at: string}> */
    private function recentDiscrepancyEstimates(): array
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
                : self::str($rawUpdatedAt);

            $result[] = [
                'id' => (int) $estimate->id,
                'estimate_number' => is_string($estimate->estimate_number) ? $estimate->estimate_number : null,
                'total_amount' => $this->normalizeDecimal($estimate->total_amount),
                'currency' => is_string($estimate->currency) ? $estimate->currency : null,
                'procurement_id' => $estimate->getAttribute('procurement_id') !== null ? self::int($estimate->getAttribute('procurement_id')) : null,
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

    /** @return LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}> */
    private function workstations(int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = DB::table('prc_desktop_workstations')
            ->selectRaw("id, name, route_profile_key, enabled, last_seen_at, (enabled AND last_seen_at IS NOT NULL AND last_seen_at >= clock_timestamp() - interval '5 minutes') AS is_online")
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $perPage, pageName: 'workstationsPage', page: $page);

        $mapped = $paginator->getCollection()->map(static function (mixed $row): array {
            /** @var object{id: mixed, name: mixed, route_profile_key: mixed, enabled: mixed, is_online: mixed, last_seen_at: mixed} $row */
            return [
                'id' => self::str($row->id),
                'name' => self::str($row->name),
                'route_profile_key' => is_string($row->route_profile_key) ? $row->route_profile_key : null,
                'enabled' => (bool) $row->enabled,
                'is_online' => (bool) $row->is_online,
                'last_seen_at' => $row->last_seen_at !== null ? self::str($row->last_seen_at) : null,
            ];
        });

        /** @var LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}> $typedPaginator */
        $typedPaginator = new LengthAwarePaginator(
            $mapped,
            $paginator->total(),
            $paginator->perPage(),
            $paginator->currentPage(),
            ['pageName' => 'workstationsPage'],
        );

        return $typedPaginator;
    }

    /** @return array{pending: int, leased: int, uploaded: int, completed: int, failed: int, active_total: int} */
    private function desktopQueue(): array
    {
        $queue = ['pending' => 0, 'leased' => 0, 'uploaded' => 0, 'completed' => 0, 'failed' => 0, 'active_total' => 0];

        $rows = DB::table('prc_desktop_download_tasks')
            ->selectRaw('status, count(*) AS total')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $status = self::str($row->status);
            $count = self::int($row->total);
            match ($status) {
                'pending' => $queue['pending'] += $count,
                'leased' => $queue['leased'] += $count,
                'uploaded' => $queue['uploaded'] += $count,
                'consumed', 'completed' => $queue['completed'] += $count,
                'failed' => $queue['failed'] += $count,
                default => null,
            };
            if (in_array($status, ['pending', 'leased', 'uploaded'], true)) {
                $queue['active_total'] += $count;
            }
        }

        return $queue;
    }

    /** @return LengthAwarePaginator<int, LlmAccount> */
    private function llmAccounts(int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = LlmAccount::query()
            ->with('provider')
            ->orderBy('label')
            ->orderBy('id')
            ->paginate(perPage: $perPage, pageName: 'accountsPage', page: $page);

        $items = $paginator->getCollection();
        if ($items->isNotEmpty()) {
            (new EloquentCollection($items->all()))->load([
                'quotaSnapshots' => static fn ($query) => $query->orderBy('quota_group'),
            ]);
        }

        return $paginator;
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

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
