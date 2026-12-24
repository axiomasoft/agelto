<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Execution\QueueRoute;
use App\Dto\Procurement\Process\Governance\StageWorkload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Delivery\StageQueueStatus;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Laravel\Horizon\Contracts\SupervisorRepository;

/**
 * @phpstan-type StageQueueReport array<string, array{
 *     stage: string,
 *     connection: string,
 *     queue: string,
 *     status: 'no_work'|'paused'|'waiting_remote_job'|'storage_unavailable'|'no_route'|'active_backlog'|'unconsumed_queue'|'stalled_progress',
 *     has_active_consumer: bool,
 *     processes: int,
 *     unconsumed_queues: list<string>,
 *     eligible_backlog: int,
 *     paused_count: int,
 *     waiting_remote_job_count: int,
 *     storage_unavailable_count: int,
 *     no_route_count: int,
 *     oldest_eligible_age_seconds: int,
 * }>
 */
final readonly class StageQueueInspector
{
    public function __construct(
        private StageQueueMap $queueMap,
        private ProcessPolicy $policy,
        private StageRegistry $stageRegistry,
        private ?SupervisorRepository $supervisorRepository = null,
        private ProcessLedgerReadRepository $diagnostics = new ProcessLedgerReadRepository,
    ) {}

    /**
     * Проверяет покрытие всех 8 стадий активными supervisor-ами Horizon (по паре connection+queue
     * из StageQueueMap) и отсутствие зависания прогресса (stalled_progress) по часам БД.
     *
     * @return array<string, string>
     */
    public function stageQueueCoverage(): array
    {
        return $this->snapshot()['findings'];
    }

    /** @return array{queues: StageQueueReport, findings: array<string, string>} */
    public function snapshot(): array
    {
        $supervisors = $this->activeSupervisors();
        $report = $this->report($supervisors);
        $findings = [];

        $unconsumedWithBacklog = [];
        foreach ($report as $stage => $entry) {
            if ($supervisors !== [] && ! $entry['has_active_consumer']) {
                $missing = implode(', ', $entry['unconsumed_queues']);
                $findings['stage_queue_'.$stage] = "Очередь стадии {$stage} ({$missing}) не обслуживается активным supervisor Horizon (eligible backlog={$entry['eligible_backlog']}, oldest={$entry['oldest_eligible_age_seconds']}с)";
            }

            if ($supervisors === [] && $entry['eligible_backlog'] > 0) {
                $unconsumedWithBacklog[] = "{$stage}({$entry['eligible_backlog']})";
            }

            if ($entry['status'] === StageQueueStatus::StalledProgress->value) {
                $findings['stage_stalled_'.$stage] = "Стадия {$stage} ({$entry['connection']}:{$entry['queue']}) не продвигается: eligible backlog={$entry['eligible_backlog']}, oldest={$entry['oldest_eligible_age_seconds']}с";
            }
        }

        if ($unconsumedWithBacklog !== [] && $this->supervisorRepository !== null) {
            $findings['horizon_down'] = 'Horizon не имеет активных supervisor-ов, пока в очередях есть готовые работы: '
                .implode(', ', $unconsumedWithBacklog)
                .'. Проверьте сервис horizon и выполните php artisan app:readiness --only=horizon';
        }

        return ['queues' => $report, 'findings' => $findings];
    }

    /** Check actual worker pools without querying the entire work ledger. */
    public function documentConsumersReady(): bool
    {
        try {
            $supervisors = $this->activeSupervisors();
        } catch (\Exception) {
            // No evidence of capacity during a Redis outage.
            return false;
        }
        foreach ([StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
            $route = $this->queueMap->forStage($stage);
            if ($this->routeProcessCount($supervisors, $route, $route->queue) === 0) {
                return false;
            }
            foreach ($this->queueMap->groupQueues($stage) as $queue) {
                if ($this->routeProcessCount($supervisors, $route, $queue) === 0) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return StageQueueReport */
    public function inspectStageQueues(): array
    {
        return $this->report($this->activeSupervisors());
    }

    /**
     * @param  list<object>  $supervisors
     * @return StageQueueReport
     */
    private function report(array $supervisors): array
    {
        $routes = $this->queueMap->routes();
        $pausedScopeSet = $this->pausedControlScopes();
        $heldStageSet = $this->heldHandlerStages();
        $workloads = $this->fetchStageWorkMetrics($pausedScopeSet, $heldStageSet);
        $overdue = [];
        foreach ($routes as $route) {
            $stage = $route->stage->value;
            $workload = $workloads[$stage] ?? null;
            if ($workload === null || $workload->eligible === 0) {
                continue;
            }

            $minutes = $this->stageStuckMinutes($route->stage);
            if ($workload->oldestEligibleSeconds >= $minutes * 60) {
                $overdue[$stage] = $minutes;
            }
        }
        $completed = $this->diagnostics->recentlyCompletedStages($overdue);

        $report = [];
        foreach ($routes as $route) {
            $stage = $route->stage->value;
            $processes = $this->routeProcessCount($supervisors, $route);
            $missing = [];
            foreach ([$route->queue, ...$this->queueMap->groupQueues($route->stage)] as $queue) {
                $active = $this->routeProcessCount($supervisors, $route, $queue);
                if ($active === 0) {
                    $missing[] = $route->connection.':'.$queue;
                }
            }
            $hasActiveConsumer = $missing === [];
            $workload = $workloads[$stage] ?? new StageWorkload;
            $isStagePaused = $this->areScopesPaused($route->stage, $this->policy->stageScopes($route->stage), $pausedScopeSet, $heldStageSet);

            $report[$stage] = [
                'stage' => $stage,
                'connection' => $route->connection,
                'queue' => $route->queue,
                'status' => $this->classifyStageStatus(
                    $workload,
                    $isStagePaused,
                    $hasActiveConsumer,
                    $supervisors !== [],
                    isset($overdue[$stage]) && ! isset($completed[$stage]),
                )->value,
                'has_active_consumer' => $hasActiveConsumer,
                'processes' => $processes,
                'unconsumed_queues' => $missing,
                'eligible_backlog' => $workload->eligible,
                'paused_count' => $workload->paused,
                'waiting_remote_job_count' => $workload->waitingRemote,
                'storage_unavailable_count' => $workload->storageUnavailable,
                'no_route_count' => $workload->noRoute,
                'oldest_eligible_age_seconds' => $workload->oldestEligibleSeconds,
            ];
        }

        return $report;
    }

    /**
     * @param  array<string, true>  $pausedScopeSet
     * @param  array<string, true>  $heldStageSet
     * @return array<string, StageWorkload>
     */
    private function fetchStageWorkMetrics(array $pausedScopeSet, array $heldStageSet): array
    {
        $totals = [];
        foreach ($this->diagnostics->workByStage() as $row) {
            $stage = $row->string('stage');
            $cohort = $row->string('cohort_key');
            $stageCode = StageCode::tryFrom($stage);
            $paused = $stageCode !== null
                && $this->areScopesPaused($stageCode, $this->policy->workScopes($stageCode, $cohort), $pausedScopeSet, $heldStageSet);
            $due = $row->int('due_count');
            $previous = $totals[$stage] ?? new StageWorkload;
            $totals[$stage] = new StageWorkload(
                eligible: $previous->eligible + ($paused ? 0 : $due),
                paused: $previous->paused + $row->int('paused_count') + ($paused ? $due : 0),
                waitingRemote: $previous->waitingRemote + $row->int('waiting_remote_count'),
                storageUnavailable: $previous->storageUnavailable + $row->int('storage_unavailable_count'),
                noRoute: $previous->noRoute + $row->int('no_route_count'),
                oldestEligibleSeconds: max($previous->oldestEligibleSeconds, $paused ? 0 : $row->int('oldest_due_age_seconds')),
            );
        }

        return $totals;
    }

    private function classifyStageStatus(
        StageWorkload $workload,
        bool $isStagePaused,
        bool $hasActiveConsumer,
        bool $hasSupervisors,
        bool $isStalled,
    ): StageQueueStatus {
        if ($workload->eligible === 0) {
            if ($workload->paused > 0 || $isStagePaused) {
                return StageQueueStatus::Paused;
            }
            if ($workload->storageUnavailable > 0) {
                return StageQueueStatus::StorageUnavailable;
            }
            if ($workload->noRoute > 0) {
                return StageQueueStatus::NoRoute;
            }
            if ($workload->waitingRemote > 0) {
                return StageQueueStatus::WaitingRemoteJob;
            }

            return StageQueueStatus::NoWork;
        }

        if (! $hasActiveConsumer && ($hasSupervisors || ! $isStalled)) {
            return StageQueueStatus::UnconsumedQueue;
        }

        return $isStalled ? StageQueueStatus::StalledProgress : StageQueueStatus::ActiveBacklog;
    }

    /**
     * @return list<object>
     */
    private function activeSupervisors(): array
    {
        if ($this->supervisorRepository === null) {
            return [];
        }

        $supervisors = [];
        foreach ($this->supervisorRepository->all() as $item) {
            if (is_object($item)) {
                $supervisors[] = $item;
            }
        }

        return $supervisors;
    }

    /**
     * @param  list<object>  $supervisors
     */
    private function routeProcessCount(array $supervisors, QueueRoute $route, ?string $queue = null): int
    {
        $targets = $queue === null ? [$route->queue, ...$this->queueMap->groupQueues($route->stage)] : [$queue];
        $total = 0;

        foreach ($supervisors as $supervisor) {
            $vars = get_object_vars($supervisor);
            if (($vars['status'] ?? null) !== 'running') {
                continue;
            }

            $options = is_array($vars['options'] ?? null) ? $vars['options'] : [];
            $connection = $options['connection'] ?? null;
            if (is_string($connection) && $connection !== '' && $connection !== $route->connection) {
                continue;
            }

            $processes = is_array($vars['processes'] ?? null) ? $vars['processes'] : [];
            // With balance=off Horizon reports one pool as connection:q1,q2,... .
            // Count that pool once for the whole stage, even when it covers every group.
            foreach ($processes as $key => $count) {
                if (! is_string($key) || ! is_numeric($count)) {
                    continue;
                }
                $separator = strpos($key, ':');
                $poolConnection = $separator === false ? $connection : substr($key, 0, $separator);
                $names = $separator === false ? $key : substr($key, $separator + 1);
                if ($poolConnection === $route->connection && array_intersect($targets, explode(',', $names)) !== []) {
                    $total += max(0, (int) $count);
                }
            }
        }

        return $total;
    }

    /**
     * @return array<string, true>
     */
    private function pausedControlScopes(): array
    {
        $scopes = [];
        foreach ($this->diagnostics->pausedKeys() as $key) {
            if (is_string($key) && $key !== '') {
                $scopes[$key] = true;
            }
        }

        return $scopes;
    }

    /**
     * @return array<string, true>
     */
    private function heldHandlerStages(): array
    {
        $held = [];
        foreach ($this->diagnostics->heldHandlers() as $row) {
            $stageKey = is_string($row->stage ?? null) ? $row->stage : '';
            $version = is_string($row->handler_version ?? null) ? $row->handler_version : '';
            if ($stageKey === '') {
                continue;
            }
            $stageCode = StageCode::tryFrom($stageKey);
            $activeVersion = $stageCode !== null ? $this->stageRegistry->handlerVersion($stageCode) : null;
            if ($activeVersion !== null && $activeVersion !== $version) {
                continue;
            }
            $held[$stageKey] = true;
        }

        return $held;
    }

    /**
     * @param  list<ScopeDefinition>  $scopes
     * @param  array<string, true>  $pausedScopes
     * @param  array<string, true>  $heldStages
     */
    private function areScopesPaused(StageCode $stageEnum, array $scopes, array $pausedScopes, array $heldStages): bool
    {
        if (isset($heldStages[$stageEnum->value])) {
            return true;
        }

        foreach ($scopes as $scope) {
            if (isset($pausedScopes[$scope->key])) {
                return true;
            }
        }

        return false;
    }

    private function stageStuckMinutes(StageCode $stageEnum): int
    {
        $defaultMinutes = DiagnosticValues::intConfig('process.diagnostic_thresholds.document_stuck_minutes', 60);
        $thresholds = [
            StageCode::Screening->value => DiagnosticValues::intConfig('process.diagnostic_thresholds.analysis_stuck_minutes', 30),
            StageCode::Extraction->value => DiagnosticValues::intConfig('process.diagnostic_thresholds.checkpoint_stuck_minutes', $defaultMinutes),
        ];

        return $thresholds[$stageEnum->value] ?? $defaultMinutes;
    }
}
