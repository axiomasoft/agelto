<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate;

use App\Repositories\Llm\LlmAccountReadRepository;
use App\Repositories\Procurement\BrowseHub\BrowseHubWorkstationReadRepository;
use App\Repositories\Procurement\Estimate\EstimatePipelineReadRepository;
use App\Repositories\Procurement\Estimate\PipelineQueueReadRepository;
use App\Services\Procurement\Process\Diagnostics\DesktopQueueInspector;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Read-only telemetry aggregator for the estimate pipeline control center UI.
 * Never mutates Process ledger tables or settings.
 *
 * @phpstan-import-type DesktopQueueReport from DesktopQueueInspector
 *
 * @phpstan-type ExtractionIssue array{run_id: string, work_id: string, document_id: int, stage: string, reason_code: string, timeout_phase: ?string, complexity_tier: ?string, source_pages: ?int, windows_complete: int, windows_total: int, publication_status: string, updated_at: string}
 */
final readonly class EstimatePipelineTelemetryService
{
    public function __construct(
        private PipelineQueueReadRepository $process,
        private EstimatePipelineReadRepository $estimates,
        private BrowseHubWorkstationReadRepository $workstations,
        private LlmAccountReadRepository $accounts,
        private DesktopQueueInspector $desktop,
    ) {}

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
     *     desktop_queue: DesktopQueueReport,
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
            'lanes' => $this->process->lanes(),
            'queues' => $this->process->queues(),
            'document_statuses' => $this->estimates->documentStatuses(),
            'track_distribution' => $this->estimates->trackDistribution(),
            'dedup_reuse' => $this->estimates->dedupAndReuse(),
            'recent_failures' => $this->process->recentFailures(),
            'extraction_issues' => $this->estimates->extractionIssues(),
            'discrepancy_flagged_count' => $this->estimates->discrepancyFlaggedCount(),
            'recent_discrepancy_estimates' => $this->estimates->recentDiscrepancyEstimates(),
            'workstations' => $this->workstations->workstations(max(1, $workstationsPage), max(1, $workstationsPerPage)),
            'desktop_queue' => $this->desktop->inspect(),
            'llm_accounts' => $this->accounts->llmAccounts(max(1, $accountsPage), max(1, $accountsPerPage)),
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
}
