<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Diagnostics\WorkChainReadRepository;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use App\Support\Process\FailureClassifier;
use App\Support\Telemetry\TelemetrySanitizer;
use App\Support\Telemetry\TraceId;

/**
 * Графовая диагностика цепочки обработки (prc_process_work) и выделение первопричины отказа по ветвям.
 *
 * @phpstan-import-type WorkChainRow from WorkChainReadRepository
 * @phpstan-import-type AttemptChainRow from WorkChainReadRepository
 * @phpstan-import-type BrowseHubTaskChainRow from WorkChainReadRepository
 * @phpstan-import-type LlmCallChainRow from WorkChainReadRepository
 *
 * @phpstan-type ChainAttempt array{
 *     id: string,
 *     work_id: string,
 *     generation: int,
 *     terminal_kind: ?string,
 *     failure_class: ?string,
 *     error_code: ?string,
 *     error_summary: ?string,
 *     failure_context: ?array<string, mixed>,
 *     started_at: string,
 *     finished_at: ?string,
 * }
 * @phpstan-type ChainBrowseHubTask array{
 *     task_id: string,
 *     task_kind: string,
 *     is_active: bool,
 *     status: string,
 *     transport_tier: ?string,
 *     attempts: int,
 *     error_code: ?string,
 *     error_detail: ?string,
 *     trace_id: ?string,
 *     failure_code: ?string,
 *     failure_node: ?string,
 *     failure_recovery: ?string,
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type ChainLlmCall array{
 *     physical_call_id: string,
 *     owner_attempt_id: string,
 *     model: string,
 *     api_surface: string,
 *     http_status: ?int,
 *     finish_reason: ?string,
 *     outcome: ?string,
 *     failure_code: ?string,
 *     timeout_phase: ?string,
 *     charge_evidence: ?string,
 *     classified_failure_code: ?string,
 *     failure_node: ?string,
 *     failure_recovery: ?string,
 *     sent_at: ?string,
 *     response_at: ?string,
 * }
 * @phpstan-type ChainNode array{
 *     work_id: string,
 *     stage: string,
 *     parent_work_id: ?string,
 *     children_ids: list<string>,
 *     trace_id: string,
 *     source_trace_id: ?string,
 *     origin_run_id: ?string,
 *     procurement_id: ?int,
 *     document_id: ?int,
 *     document_version_id: ?int,
 *     analysis_run_id: ?string,
 *     analysis_window_id: ?string,
 *     analysis_run_role: ?string,
 *     analysis_publication_status: ?string,
 *     diagnostics_rel_path: ?string,
 *     window_key: ?string,
 *     state: string,
 *     reason_code: ?string,
 *     error_code: ?string,
 *     failure_code: ?string,
 *     failure_node: ?string,
 *     failure_recovery: ?string,
 *     next_action: ?string,
 *     quarantine_tier: ?string,
 *     is_operational_wait: bool,
 *     execution_attempts: int,
 *     item_failures: int,
 *     consecutive_deferrals: int,
 *     created_at: string,
 *     updated_at: string,
 *     failure_context: ?array<string, mixed>,
 *     latest_attempt: ?ChainAttempt,
 *     last_failure_attempt: ?ChainAttempt,
 *     browsehub_tasks: list<ChainBrowseHubTask>,
 * }
 * @phpstan-type ChainRootCause array{
 *     work_id: string,
 *     stage: string,
 *     state: string,
 *     error_code: ?string,
 *     failure_code: ?string,
 *     failure_node: ?string,
 *     failure_recovery: ?string,
 *     next_action: ?string,
 *     summary: string,
 *     browsehub_error_code: ?string,
 *     llm_failure_code: ?string,
 * }
 * @phpstan-type ChainReport array{
 *     selector: array<string, mixed>,
 *     trace_ids: list<string>,
 *     primary_trace_id: string,
 *     works_count: int,
 *     nodes: list<ChainNode>,
 *     root_causes: list<ChainRootCause>,
 * }
 */
final readonly class WorkChainDiagnostics
{
    public const string LLM_CALLS_KEY = 'llm'.'_calls';

    /** @var array<string, int> */
    private const array STAGE_ORDER = [
        StageCode::Listing->value => 10,
        StageCode::Detail->value => 20,
        StageCode::StatusRefresh->value => 25,
        StageCode::Download->value => 30,
        StageCode::Prepare->value => 40,
        StageCode::Screening->value => 50,
        StageCode::Extraction->value => 60,
        StageCode::Publication->value => 70,
    ];

    /** @var array<string, list<string>> */
    private const array STRUCTURAL_PARENT_STAGES = [
        StageCode::Listing->value => [],
        StageCode::Detail->value => [StageCode::Listing->value],
        StageCode::StatusRefresh->value => [StageCode::Detail->value, StageCode::Listing->value],
        StageCode::Download->value => [StageCode::Detail->value, StageCode::Listing->value],
        StageCode::Prepare->value => [StageCode::Download->value, StageCode::Detail->value],
        StageCode::Screening->value => [StageCode::Prepare->value, StageCode::Download->value],
        StageCode::Extraction->value => [StageCode::Screening->value, StageCode::Prepare->value, StageCode::Download->value],
        StageCode::Publication->value => [StageCode::Extraction->value, StageCode::Screening->value, StageCode::Prepare->value],
    ];

    /** @var list<string> */
    private const array OPERATIONAL_WAIT_DEFERRAL_REASONS = [
        DeferralReason::WaitingRemoteJob->value,
        DeferralReason::WaitingReference->value,
        DeferralReason::ProxyWait->value,
        DeferralReason::CapacityWait->value,
        DeferralReason::StatusRefreshBudget->value,
    ];

    /** @var list<string> */
    private const array FAILURE_CONTEXT_ALLOWLIST = [
        'attempt_id',
        'failure_class',
        'error_code',
        'next_action',
        'failure_code',
        'failure_node',
        'failure_recovery',
        'quarantine_tier',
        'trace_id',
        'split_count',
        'window_span',
        'page_count',
        'resource_failures',
        'document_id',
        'document_version_id',
        'analysis_run_id',
        'diagnostics_rel_path',
        'file_size_bytes',
        'minimum_chunk_reached',
        'provider',
    ];

    /** @var list<string> */
    private const array PROVIDER_CONTEXT_ALLOWLIST = [
        'physical_call_id',
        'http_status',
        'finish_reason',
        'failure_code',
        'timeout_phase',
        'provider_code',
        'provider_type',
    ];

    public function __construct(
        private WorkChainReadRepository $repository = new WorkChainReadRepository,
        private TelemetrySanitizer $sanitizer = new TelemetrySanitizer,
        private AnalysisDiagnosticsSandbox $sandbox = new AnalysisDiagnosticsSandbox,
    ) {}

    /** @return ChainReport|null */
    public function diagnoseWork(string $workId): ?array
    {
        $works = $this->repository->findWorksByWorkId($workId);
        $normalizedWorkId = strtolower($workId);

        return $this->buildReport(
            $works,
            ['type' => 'work_id', 'work_id' => $normalizedWorkId],
            null,
            $normalizedWorkId,
        );
    }

    /** @return ChainReport|null */
    public function diagnoseTrace(string $traceId): ?array
    {
        $normalized = TraceId::normalize($traceId);
        if ($normalized === null) {
            return null;
        }

        $works = $this->repository->findWorksByTraceId($normalized);

        return $this->buildReport(
            $works,
            ['type' => 'trace_id', 'trace_id' => $normalized],
            $normalized,
            null,
        );
    }

    /** @return ChainReport|null */
    public function diagnoseProcurement(int $procurementId, ?string $platformCode = null): ?array
    {
        $normalizedPlatform = $platformCode !== null && trim($platformCode) !== '' ? trim($platformCode) : null;
        $works = $this->repository->findWorksByProcurementId($procurementId, $normalizedPlatform);

        return $this->buildReport(
            $works,
            [
                'type' => 'procurement_id',
                'procurement_id' => $procurementId,
                'platform' => $normalizedPlatform,
            ],
            null,
            null,
        );
    }

    /**
     * @param  list<WorkChainRow>  $works
     * @param  array<string, mixed>  $selector
     * @return ChainReport|null
     */
    private function buildReport(array $works, array $selector, ?string $preferredTraceId, ?string $preferredWorkId): ?array
    {
        if ($works === []) {
            return null;
        }

        usort($works, static function (array $a, array $b): int {
            $orderA = self::STAGE_ORDER[$a['stage']] ?? 99;
            $orderB = self::STAGE_ORDER[$b['stage']] ?? 99;

            return $orderA <=> $orderB
                ?: $a['created_at'] <=> $b['created_at']
                ?: $a['id'] <=> $b['id'];
        });

        $workIds = [];
        $lastFailureAttemptIds = [];
        $worksById = [];
        $worksByStage = [];
        $workTraceIds = [];

        foreach ($works as $work) {
            $id = $work['id'];
            $workIds[] = $id;
            $worksById[$id] = $work;
            $worksByStage[$work['stage']][] = $work;
            $workTraceIds[$id] = $this->resolveWorkTraceId($work);
            if ($work['last_failure_attempt_id'] !== null) {
                $lastFailureAttemptIds[] = $work['last_failure_attempt_id'];
            }
        }

        $attemptRows = $this->repository->attemptsForWorks($workIds, $lastFailureAttemptIds);
        $attemptIds = [];
        $attemptsById = [];
        $latestAttemptByWork = [];

        foreach ($attemptRows as $row) {
            $attemptIds[] = $row['id'];
            $formatted = $this->formatAttempt($row);
            $attemptsById[$row['id']] = $formatted;
            $workId = $row['work_id'];
            if (! isset($latestAttemptByWork[$workId])) {
                $latestAttemptByWork[$workId] = $formatted;
            }
        }

        $taskRows = $this->repository->browseHubTasksForWorks($workIds);
        $tasksByWork = [];
        foreach ($taskRows as $taskRow) {
            $tasksByWork[$taskRow['work_id']][] = $this->formatBrowseHubTask($taskRow);
        }

        $callRows = $this->repository->llmCallsForAttempts($attemptIds);
        $callsByAttempt = [];
        foreach ($callRows as $callRow) {
            $callsByAttempt[$callRow['owner_attempt_id']][] = $this->formatLlmCall($callRow);
        }

        $parentByWork = [];
        $childrenByWork = [];
        foreach ($works as $work) {
            $parentId = $this->resolveParentWorkId($work, $worksById, $worksByStage, $workTraceIds);
            $parentByWork[$work['id']] = $parentId;
            if ($parentId !== null) {
                $childrenByWork[$parentId][] = $work['id'];
            }
        }

        $nodes = [];
        $traceIdsSet = [];
        $callsByWork = [];
        /** @var array<string, ?string> $diagnosticsPathsByRun */
        $diagnosticsPathsByRun = [];
        foreach ($works as $work) {
            $id = $work['id'];
            $traceId = $workTraceIds[$id] ?? TraceId::fromUuid($id);
            $traceIdsSet[$traceId] = true;

            $latestAttempt = $latestAttemptByWork[$id] ?? null;
            $failureAttemptId = $work['last_failure_attempt_id'];
            $lastFailureAttempt = $failureAttemptId !== null ? ($attemptsById[$failureAttemptId] ?? null) : null;

            $workCalls = $this->collectWorkLlmCalls($latestAttempt, $lastFailureAttempt, $callsByAttempt);
            $callsByWork[$id] = $workCalls;
            $workTasks = $tasksByWork[$id] ?? [];
            $failureContext = $lastFailureAttempt['failure_context'] ?? $latestAttempt['failure_context'] ?? null;

            $effectiveRunId = $work['analysis_run_id'] ?? $work['resolved_analysis_run_id'];
            $diagnosticsRelPath = is_string($failureContext['diagnostics_rel_path'] ?? null)
                ? $failureContext['diagnostics_rel_path']
                : ($effectiveRunId !== null
                    ? ($diagnosticsPathsByRun[$effectiveRunId] ??= $this->resolveRunDiagnosticsPath($effectiveRunId))
                    : null);

            $state = $work['state'];
            $reasonCode = $work['reason_code'];
            $isOperationalWait = $this->isOperationalWait($state, $reasonCode);

            $errorCode = $work['last_error_code']
                ?? $lastFailureAttempt['error_code']
                ?? $latestAttempt['error_code']
                ?? null;

            $classification = null;
            $nextAction = null;

            if (! $isOperationalWait && in_array($state, [WorkState::Blocked->value, WorkState::FailedItem->value, WorkState::Deferred->value], true)) {
                $classification = $this->classifyNodeFailure(
                    $failureContext,
                    $errorCode ?? $reasonCode,
                    $workTasks,
                    $workCalls,
                );
                $nextAction = $this->resolveNextAction(
                    $failureContext,
                    $errorCode ?? $reasonCode,
                    $work['quarantine_tier'],
                );
            }

            $nodes[] = [
                'work_id' => $id,
                'stage' => $work['stage'],
                'parent_work_id' => $parentByWork[$id] ?? null,
                'children_ids' => $childrenByWork[$id] ?? [],
                'trace_id' => $traceId,
                'source_trace_id' => TraceId::normalize($work['source_trace_id']) ?? $work['source_trace_id'],
                'origin_run_id' => $work['origin_run_id'],
                'procurement_id' => $work['procurement_id'],
                'document_id' => $work['document_id'],
                'document_version_id' => $work['document_version_id'],
                'analysis_run_id' => $work['analysis_run_id'],
                'analysis_window_id' => $work['analysis_window_id'],
                'analysis_run_role' => $work['analysis_run_role'],
                'analysis_publication_status' => $work['analysis_publication_status'],
                'diagnostics_rel_path' => $diagnosticsRelPath,
                'window_key' => $work['window_key'],
                'state' => $state,
                'reason_code' => $reasonCode,
                'error_code' => $errorCode,
                'failure_code' => $classification['failure_code'] ?? null,
                'failure_node' => $classification['failure_node'] ?? null,
                'failure_recovery' => $classification['failure_recovery'] ?? null,
                'next_action' => $nextAction,
                'quarantine_tier' => $work['quarantine_tier'],
                'is_operational_wait' => $isOperationalWait,
                'execution_attempts' => $work['execution_attempts'],
                'item_failures' => $work['item_failures'],
                'consecutive_deferrals' => $work['consecutive_deferrals'],
                'created_at' => $work['created_at'],
                'updated_at' => $work['updated_at'],
                'failure_context' => $failureContext,
                'latest_attempt' => $latestAttempt,
                'last_failure_attempt' => $lastFailureAttempt,
                'browsehub_tasks' => $workTasks,
                self::LLM_CALLS_KEY => $workCalls,
            ];
        }

        $traceIds = array_keys($traceIdsSet);
        $primaryTraceId = $traceIds[0];
        if ($preferredTraceId !== null && isset($traceIdsSet[$preferredTraceId])) {
            $primaryTraceId = $preferredTraceId;
        } elseif ($preferredWorkId !== null && isset($workTraceIds[$preferredWorkId])) {
            $primaryTraceId = $workTraceIds[$preferredWorkId];
        }

        return [
            'selector' => $selector,
            'trace_ids' => $traceIds,
            'primary_trace_id' => $primaryTraceId,
            'works_count' => count($nodes),
            'nodes' => $nodes,
            'root_causes' => $this->extractRootCauses($nodes, $callsByWork),
        ];
    }

    /** @param WorkChainRow $work */
    private function resolveWorkTraceId(array $work): string
    {
        return TraceId::normalize($work['run_trace_id'])
            ?? ($work['origin_run_id'] !== null
                ? TraceId::fromUuid($work['origin_run_id'])
                : TraceId::fromUuid($work['id']));
    }

    /**
     * @param  WorkChainRow  $work
     * @param  array<string, WorkChainRow>  $worksById
     * @param  array<string, list<WorkChainRow>>  $worksByStage
     * @param  array<string, string>  $workTraceIds
     */
    private function resolveParentWorkId(array $work, array $worksById, array $worksByStage, array $workTraceIds): ?string
    {
        $explicitId = null;
        $explicit = $work['parent_work_id'];
        if (is_string($explicit)) {
            $normalizedExplicit = strtolower($explicit);
            if ($normalizedExplicit !== $work['id'] && isset($worksById[$normalizedExplicit])) {
                $explicitId = $normalizedExplicit;
            }
        }

        $structuralId = null;
        $candidateStages = self::STRUCTURAL_PARENT_STAGES[$work['stage']] ?? [];
        $childTraceId = $workTraceIds[$work['id']] ?? null;

        foreach ($candidateStages as $parentStageName) {
            $candidates = $worksByStage[$parentStageName] ?? [];
            $bestId = null;
            $bestScore = -1;

            foreach ($candidates as $candidate) {
                if ($candidate['id'] === $work['id']) {
                    continue;
                }
                if (! $this->matchesStructuralParent($work, $candidate, $childTraceId, $workTraceIds[$candidate['id']] ?? null)) {
                    continue;
                }

                $score = 0;
                if ($work['origin_run_id'] !== null && $work['origin_run_id'] === $candidate['origin_run_id']) {
                    $score += 8;
                }
                if ($childTraceId !== null && $childTraceId === ($workTraceIds[$candidate['id']] ?? null)) {
                    $score += 4;
                }
                if (! in_array($candidate['state'], [WorkState::Cancelled->value, WorkState::Superseded->value], true)) {
                    $score += 2;
                }
                if ($candidate['created_at'] <= $work['created_at']) {
                    $score += 1;
                }

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestId = $candidate['id'];
                }
            }

            if ($bestId !== null) {
                $structuralId = $bestId;
                break;
            }
        }

        if ($explicitId === null) {
            return $structuralId;
        }
        if ($structuralId === null) {
            return $explicitId;
        }

        $explicitStage = $worksById[$explicitId]['stage'] ?? '';
        $structuralStage = $worksById[$structuralId]['stage'] ?? '';
        $explicitOrder = self::STAGE_ORDER[$explicitStage] ?? 99;
        $structuralOrder = self::STAGE_ORDER[$structuralStage] ?? 99;

        return $explicitOrder >= $structuralOrder ? $explicitId : $structuralId;
    }

    /**
     * @param  WorkChainRow  $child
     * @param  WorkChainRow  $candidate
     */
    private function matchesStructuralParent(array $child, array $candidate, ?string $childTraceId, ?string $candidateTraceId): bool
    {
        if ($child['resolved_analysis_run_id'] !== null && $candidate['resolved_analysis_run_id'] !== null) {
            return $child['resolved_analysis_run_id'] === $candidate['resolved_analysis_run_id'];
        }
        if ($child['resolved_document_version_id'] !== null && $candidate['resolved_document_version_id'] !== null) {
            return $child['resolved_document_version_id'] === $candidate['resolved_document_version_id'];
        }
        if ($child['resolved_document_id'] !== null && $candidate['resolved_document_id'] !== null) {
            return $child['resolved_document_id'] === $candidate['resolved_document_id'];
        }
        if ($child['resolved_procurement_id'] !== null && $candidate['resolved_procurement_id'] !== null) {
            return $child['resolved_procurement_id'] === $candidate['resolved_procurement_id'];
        }
        if ($child['origin_run_id'] !== null && $candidate['origin_run_id'] !== null) {
            return $child['origin_run_id'] === $candidate['origin_run_id'];
        }

        return $childTraceId !== null && $childTraceId === $candidateTraceId;
    }

    private function isOperationalWait(string $state, ?string $reasonCode): bool
    {
        if ($state === WorkState::Deferred->value && $reasonCode !== null) {
            return in_array($reasonCode, self::OPERATIONAL_WAIT_DEFERRAL_REASONS, true);
        }

        return $state === WorkState::Blocked->value && $reasonCode === BlockedReason::Paused->value;
    }

    /**
     * @param  AttemptChainRow  $row
     * @return ChainAttempt
     */
    private function formatAttempt(array $row): array
    {
        return [
            'id' => $row['id'],
            'work_id' => $row['work_id'],
            'generation' => $row['generation'],
            'terminal_kind' => $row['terminal_kind'],
            'failure_class' => $row['failure_class'],
            'error_code' => $row['error_code'],
            'error_summary' => $row['error_summary'] !== null ? $this->sanitizer->text($row['error_summary']) : null,
            'failure_context' => $this->sanitizeFailureContext($row['failure_context']),
            'started_at' => $row['started_at'],
            'finished_at' => $row['finished_at'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function sanitizeFailureContext(?string $rawJson): ?array
    {
        if ($rawJson === null || trim($rawJson) === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $filtered = [];
        foreach (self::FAILURE_CONTEXT_ALLOWLIST as $key) {
            if (! array_key_exists($key, $decoded)) {
                continue;
            }

            if ($key === 'provider' && is_array($decoded[$key])) {
                $providerData = $decoded[$key];
                $providerFiltered = [];
                foreach (self::PROVIDER_CONTEXT_ALLOWLIST as $providerKey) {
                    if (array_key_exists($providerKey, $providerData)) {
                        $providerFiltered[$providerKey] = $providerData[$providerKey];
                    }
                }
                $filtered['provider'] = $providerFiltered;

                continue;
            }

            if (is_array($decoded[$key])) {
                continue;
            }

            $filtered[$key] = $decoded[$key];
        }

        return $this->sanitizer->stringContext($filtered);
    }

    /**
     * @param  BrowseHubTaskChainRow  $row
     * @return ChainBrowseHubTask
     */
    private function formatBrowseHubTask(array $row): array
    {
        $classification = null;
        if ($row['error_code'] !== null && $row['error_code'] !== '') {
            $desktopError = DesktopTaskError::tryFrom($row['error_code']);
            if ($desktopError !== null) {
                $classification = FailureClassifier::describe($desktopError);
            }
        }

        return [
            'task_id' => $row['task_id'],
            'task_kind' => $row['task_kind'],
            'is_active' => $row['is_active'],
            'status' => $row['status'],
            'transport_tier' => $row['transport_tier'],
            'attempts' => $row['attempts'],
            'error_code' => $row['error_code'],
            'error_detail' => $row['error_detail'] !== null ? $this->sanitizer->text($row['error_detail']) : null,
            'trace_id' => $row['trace_id'],
            'failure_code' => $classification['failure_code'] ?? null,
            'failure_node' => $classification['failure_node'] ?? null,
            'failure_recovery' => $classification['failure_recovery'] ?? null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @param  LlmCallChainRow  $row
     * @return ChainLlmCall
     */
    private function formatLlmCall(array $row): array
    {
        $classification = null;
        if ($row['failure_code'] !== null && $row['failure_code'] !== '') {
            $llmFailure = LlmFailure::fromOperationDeniedCode($row['failure_code'])
                ?? LlmFailure::fromProcessReason($row['failure_code']);
            if ($llmFailure !== null) {
                $classification = FailureClassifier::describe($llmFailure);
            }
        }

        return [
            'physical_call_id' => $row['physical_call_id'],
            'owner_attempt_id' => $row['owner_attempt_id'],
            'model' => $row['model'],
            'api_surface' => $row['api_surface'],
            'http_status' => $row['http_status'],
            'finish_reason' => $row['finish_reason'],
            'outcome' => $row['outcome'],
            'failure_code' => $row['failure_code'],
            'timeout_phase' => $row['timeout_phase'],
            'charge_evidence' => $row['charge_evidence'],
            'classified_failure_code' => $classification['failure_code'] ?? null,
            'failure_node' => $classification['failure_node'] ?? null,
            'failure_recovery' => $classification['failure_recovery'] ?? null,
            'sent_at' => $row['sent_at'],
            'response_at' => $row['response_at'],
        ];
    }

    /**
     * @param  ChainAttempt|null  $latestAttempt
     * @param  ChainAttempt|null  $lastFailureAttempt
     * @param  array<string, list<ChainLlmCall>>  $callsByAttempt
     * @return list<ChainLlmCall>
     */
    private function collectWorkLlmCalls(?array $latestAttempt, ?array $lastFailureAttempt, array $callsByAttempt): array
    {
        $attemptIds = [];
        if ($lastFailureAttempt !== null) {
            $attemptIds[] = $lastFailureAttempt['id'];
        }
        if ($latestAttempt !== null && ! in_array($latestAttempt['id'], $attemptIds, true)) {
            $attemptIds[] = $latestAttempt['id'];
        }

        $calls = [];
        $seen = [];
        foreach ($attemptIds as $attemptId) {
            foreach ($callsByAttempt[$attemptId] ?? [] as $call) {
                if (isset($seen[$call['physical_call_id']])) {
                    continue;
                }
                $seen[$call['physical_call_id']] = true;
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * @param  array<string, mixed>|null  $failureContext
     * @param  list<ChainBrowseHubTask>  $browseHubTasks
     * @param  list<ChainLlmCall>  $llmCalls
     * @return array{failure_code: string, failure_node: string, failure_recovery: string}|null
     */
    private function classifyNodeFailure(
        ?array $failureContext,
        ?string $attemptCode,
        array $browseHubTasks,
        array $llmCalls,
    ): ?array {
        $fromContext = $this->classifyFromContext($failureContext);
        if ($fromContext !== null) {
            return $fromContext;
        }

        if ($attemptCode !== null && $attemptCode !== '') {
            $resolved = FailureClassifier::resolveForAttempt($attemptCode);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        foreach (array_reverse($browseHubTasks) as $task) {
            if ($task['failure_code'] !== null && $task['failure_node'] !== null && $task['failure_recovery'] !== null) {
                return [
                    'failure_code' => $task['failure_code'],
                    'failure_node' => $task['failure_node'],
                    'failure_recovery' => $task['failure_recovery'],
                ];
            }
        }

        foreach (array_reverse($llmCalls) as $call) {
            if ($call['classified_failure_code'] !== null && $call['failure_node'] !== null && $call['failure_recovery'] !== null) {
                return [
                    'failure_code' => $call['classified_failure_code'],
                    'failure_node' => $call['failure_node'],
                    'failure_recovery' => $call['failure_recovery'],
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $failureContext
     * @return array{failure_code: string, failure_node: string, failure_recovery: string}|null
     */
    private function classifyFromContext(?array $failureContext): ?array
    {
        if ($failureContext === null) {
            return null;
        }

        $code = is_string($failureContext['failure_code'] ?? null) ? $failureContext['failure_code'] : null;
        $node = is_string($failureContext['failure_node'] ?? null) ? $failureContext['failure_node'] : null;
        $recovery = is_string($failureContext['failure_recovery'] ?? null) ? $failureContext['failure_recovery'] : null;

        if ($code !== null && $code !== '') {
            $fromCode = FailureClassifier::fromCode($code);
            if ($fromCode !== null) {
                return [
                    'failure_code' => $code,
                    'failure_node' => $node !== null && FailureNode::tryFrom($node) !== null ? $node : $fromCode->node()->value,
                    'failure_recovery' => $recovery !== null && FailureRecovery::tryFrom($recovery) !== null ? $recovery : $fromCode->recovery()->value,
                ];
            }

            if ($node !== null && FailureNode::tryFrom($node) !== null && $recovery !== null && FailureRecovery::tryFrom($recovery) !== null) {
                return [
                    'failure_code' => $code,
                    'failure_node' => $node,
                    'failure_recovery' => $recovery,
                ];
            }
        }

        $providerCode = is_array($failureContext['provider'] ?? null) && is_string($failureContext['provider']['failure_code'] ?? null)
            ? $failureContext['provider']['failure_code']
            : null;
        if ($providerCode !== null && $providerCode !== '') {
            $llmFailure = LlmFailure::fromOperationDeniedCode($providerCode) ?? LlmFailure::fromProcessReason($providerCode);
            if ($llmFailure !== null) {
                return FailureClassifier::describe($llmFailure);
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $failureContext */
    private function resolveNextAction(?array $failureContext, ?string $code, ?string $quarantineTier): ?string
    {
        $fromContext = is_string($failureContext['next_action'] ?? null) ? trim($failureContext['next_action']) : '';
        if ($fromContext !== '') {
            return $fromContext;
        }

        if ($code === null || $code === '') {
            return null;
        }

        return FailurePolicy::action($code, $quarantineTier);
    }

    /**
     * @param  list<ChainNode>  $nodes
     * @param  array<string, list<ChainLlmCall>>  $callsByWork
     * @return list<ChainRootCause>
     */
    private function extractRootCauses(array $nodes, array $callsByWork): array
    {
        $nodesById = [];
        $activeFailureIds = [];
        $cancelledIds = [];
        $hasHealthyOrWaiting = false;

        foreach ($nodes as $node) {
            $id = $node['work_id'];
            $nodesById[$id] = $node;
            $state = $node['state'];

            if ($node['is_operational_wait'] || in_array($state, [WorkState::Succeeded->value, WorkState::Ready->value, WorkState::Admitted->value, WorkState::Running->value], true)) {
                $hasHealthyOrWaiting = true;

                continue;
            }

            if (in_array($state, [WorkState::Blocked->value, WorkState::FailedItem->value, WorkState::Deferred->value], true)) {
                $activeFailureIds[$id] = true;

                continue;
            }

            if ($state === WorkState::Cancelled->value) {
                $cancelledIds[$id] = true;
            }
        }

        $candidateIds = $activeFailureIds !== [] ? $activeFailureIds : (! $hasHealthyOrWaiting ? $cancelledIds : []);
        if ($candidateIds === []) {
            return [];
        }

        $rootCauses = [];
        foreach ($nodes as $node) {
            $id = $node['work_id'];
            if (! isset($candidateIds[$id])) {
                continue;
            }

            if ($this->hasAncestorInSet($node, $nodesById, $candidateIds)) {
                continue;
            }

            $browsehubErrorCode = $this->latestBrowseHubErrorCode($node['browsehub_tasks']);
            $llmFailureCode = $this->latestLlmFailureCode($callsByWork[$id] ?? []);

            $rootCauses[] = [
                'work_id' => $id,
                'stage' => $node['stage'],
                'state' => $node['state'],
                'error_code' => $node['error_code'],
                'failure_code' => $node['failure_code'],
                'failure_node' => $node['failure_node'],
                'failure_recovery' => $node['failure_recovery'],
                'next_action' => $node['next_action'],
                'summary' => $this->buildRootCauseSummary($node, $browsehubErrorCode, $llmFailureCode),
                'browsehub_error_code' => $browsehubErrorCode,
                'llm_failure_code' => $llmFailureCode,
            ];
        }

        return $rootCauses;
    }

    /**
     * @param  ChainNode  $node
     * @param  array<string, ChainNode>  $nodesById
     * @param  array<string, true>  $candidateIds
     */
    private function hasAncestorInSet(array $node, array $nodesById, array $candidateIds): bool
    {
        $visited = [$node['work_id'] => true];
        $parentId = $node['parent_work_id'];

        while ($parentId !== null && ! isset($visited[$parentId])) {
            $visited[$parentId] = true;
            if (isset($candidateIds[$parentId])) {
                return true;
            }
            $parentId = $nodesById[$parentId]['parent_work_id'] ?? null;
        }

        return false;
    }

    /** @param list<ChainBrowseHubTask> $tasks */
    private function latestBrowseHubErrorCode(array $tasks): ?string
    {
        foreach (array_reverse($tasks) as $task) {
            if ($task['error_code'] !== null && $task['error_code'] !== '') {
                return $task['error_code'];
            }
        }

        return null;
    }

    /** @param list<ChainLlmCall> $calls */
    private function latestLlmFailureCode(array $calls): ?string
    {
        foreach (array_reverse($calls) as $call) {
            if ($call['failure_code'] !== null && $call['failure_code'] !== '') {
                return $call['failure_code'];
            }
        }

        return null;
    }

    /** @param ChainNode $node */
    private function buildRootCauseSummary(array $node, ?string $browsehubErrorCode, ?string $llmFailureCode): string
    {
        $attemptSummary = $node['last_failure_attempt']['error_summary']
            ?? $node['latest_attempt']['error_summary']
            ?? null;

        if (is_string($attemptSummary) && trim($attemptSummary) !== '') {
            return trim($attemptSummary);
        }

        $parts = [$node['stage'].': '.$node['state']];
        if ($node['failure_code'] !== null) {
            $parts[] = $node['failure_code'];
        } elseif ($node['error_code'] !== null) {
            $parts[] = $node['error_code'];
        } elseif ($node['reason_code'] !== null) {
            $parts[] = $node['reason_code'];
        }

        if ($browsehubErrorCode !== null) {
            $parts[] = 'browsehub='.$browsehubErrorCode;
        }
        if ($llmFailureCode !== null) {
            $parts[] = 'llm='.$llmFailureCode;
        }
        if ($node['next_action'] !== null) {
            $parts[] = $node['next_action'];
        }

        return implode(' | ', $parts);
    }

    private function resolveRunDiagnosticsPath(string $analysisRunId): ?string
    {
        try {
            return $this->sandbox->persistedRelativePath($analysisRunId);
        } catch (\Throwable) {
            return null;
        }
    }
}
