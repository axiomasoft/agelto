<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Execution\QueueRoute;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\SupervisorRepository;
use LogicException;

/**
 * @phpstan-type StageQueueReport array<string, array{
 *     stage: string,
 *     connection: string,
 *     queue: string,
 *     status: 'no_work'|'paused'|'waiting_remote_job'|'storage_unavailable'|'no_route'|'active_backlog'|'unconsumed_queue'|'stalled_progress',
 *     has_active_consumer: bool,
 *     processes: int,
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
        private ?SupervisorRepository $supervisorRepository = null,
        private ?StageRegistry $stageRegistry = null,
    ) {}

    /**
     * Проверяет покрытие всех 8 стадий активными supervisor-ами Horizon (по паре connection+queue
     * из StageQueueMap) и отсутствие зависания прогресса (stalled_progress) по часам БД.
     *
     * @return array<string, string>
     */
    public function stageQueueCoverage(): array
    {
        $supervisors = $this->activeSupervisors();
        $report = $this->inspectStageQueues();
        $findings = [];

        $unconsumedWithBacklog = [];
        foreach ($report as $stage => $entry) {
            if ($supervisors !== [] && ! $entry['has_active_consumer']) {
                $findings['stage_queue_'.$stage] = "Очередь стадии {$stage} ({$entry['connection']}:{$entry['queue']}) не обслуживается активным supervisor Horizon (eligible backlog={$entry['eligible_backlog']}, oldest={$entry['oldest_eligible_age_seconds']}с)";
            }

            if ($supervisors === [] && $entry['eligible_backlog'] > 0) {
                $unconsumedWithBacklog[] = "{$stage}({$entry['eligible_backlog']})";
            }

            if ($entry['status'] === 'stalled_progress') {
                $findings['stage_stalled_'.$stage] = "Стадия {$stage} ({$entry['connection']}:{$entry['queue']}) не продвигается: eligible backlog={$entry['eligible_backlog']}, oldest={$entry['oldest_eligible_age_seconds']}с";
            }
        }

        if ($unconsumedWithBacklog !== [] && $this->supervisorRepository !== null) {
            $findings['horizon_down'] = 'Horizon не имеет активных supervisor-ов, пока в очередях есть готовые работы: '
                .implode(', ', $unconsumedWithBacklog)
                .'. Проверьте сервис horizon и выполните php artisan app:readiness --only=horizon';
        }

        return $findings;
    }

    /** @return StageQueueReport */
    public function inspectStageQueues(): array
    {
        $routes = $this->queueMap->routes();
        $supervisors = $this->activeSupervisors();
        $pausedScopeSet = $this->pausedControlScopes();
        $heldStageSet = $this->heldHandlerStages();
        [$eligibleByStage, $pausedByStage, $oldestAgeByStage, $waitingRemoteByStage, $storageUnavailableByStage, $noRouteByStage] = $this->fetchStageWorkMetrics($pausedScopeSet, $heldStageSet);

        $report = [];
        foreach ($routes as $route) {
            $stage = $route->stage->value;
            $processes = $this->routeProcessCount($supervisors, $route);
            $hasActiveConsumer = $processes > 0;
            $eligibleBacklog = $eligibleByStage[$stage] ?? 0;
            $pausedCount = $pausedByStage[$stage] ?? 0;
            $waitingRemoteCount = $waitingRemoteByStage[$stage] ?? 0;
            $storageUnavailableCount = $storageUnavailableByStage[$stage] ?? 0;
            $noRouteCount = $noRouteByStage[$stage] ?? 0;
            $oldestEligibleAgeSeconds = $eligibleBacklog > 0 ? ($oldestAgeByStage[$stage] ?? 0) : 0;
            $isStagePaused = $this->areScopesPaused($route->stage, $this->policy->stageScopes($route->stage), $pausedScopeSet, $heldStageSet);
            $stuckMinutes = $this->stageStuckMinutes($route->stage);
            $isStalled = $eligibleBacklog > 0
                && $oldestEligibleAgeSeconds >= $stuckMinutes * 60
                && ! $this->hasRecentStageCompletion($stage, $stuckMinutes);

            $report[$stage] = [
                'stage' => $stage,
                'connection' => $route->connection,
                'queue' => $route->queue,
                'status' => $this->classifyStageStatus(
                    $eligibleBacklog,
                    $pausedCount,
                    $isStagePaused,
                    $hasActiveConsumer,
                    $supervisors !== [],
                    $isStalled,
                    $waitingRemoteCount,
                    $storageUnavailableCount,
                    $noRouteCount,
                ),
                'has_active_consumer' => $hasActiveConsumer,
                'processes' => $processes,
                'eligible_backlog' => $eligibleBacklog,
                'paused_count' => $pausedCount,
                'waiting_remote_job_count' => $waitingRemoteCount,
                'storage_unavailable_count' => $storageUnavailableCount,
                'no_route_count' => $noRouteCount,
                'oldest_eligible_age_seconds' => $oldestEligibleAgeSeconds,
            ];
        }

        return $report;
    }

    /**
     * @param  array<string, true>  $pausedScopeSet
     * @param  array<string, true>  $heldStageSet
     * @return array{0: array<string, int>, 1: array<string, int>, 2: array<string, int>, 3: array<string, int>, 4: array<string, int>, 5: array<string, int>}
     */
    private function fetchStageWorkMetrics(array $pausedScopeSet, array $heldStageSet): array
    {
        /** @var array<string, int> $eligibleByStage */
        $eligibleByStage = [];
        /** @var array<string, int> $pausedByStage */
        $pausedByStage = [];
        /** @var array<string, int> $oldestAgeByStage */
        $oldestAgeByStage = [];
        /** @var array<string, int> $waitingRemoteByStage */
        $waitingRemoteByStage = [];
        /** @var array<string, int> $storageUnavailableByStage */
        $storageUnavailableByStage = [];
        /** @var array<string, int> $noRouteByStage */
        $noRouteByStage = [];

        /** @var list<object{stage: mixed, cohort_key: mixed, due_count: mixed, paused_count: mixed, waiting_remote_count: mixed, storage_unavailable_count: mixed, no_route_count: mixed, oldest_due_age_seconds: mixed}> $workRows */
        $workRows = DB::select("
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

        foreach ($workRows as $row) {
            $stage = DiagnosticValues::stringValue($row->stage, 'work stage');
            $cohort = DiagnosticValues::stringValue($row->cohort_key, 'work cohort_key');
            $dueCount = DiagnosticValues::integerValue($row->due_count, 'due work count');
            $pausedWorkCount = DiagnosticValues::integerValue($row->paused_count, 'paused work count');
            $waitingRemote = DiagnosticValues::integerValue($row->waiting_remote_count, 'waiting remote work count');
            $storageUnavailable = DiagnosticValues::integerValue($row->storage_unavailable_count, 'storage unavailable work count');
            $noRoute = DiagnosticValues::integerValue($row->no_route_count, 'no route work count');
            $oldestDueAge = max(0, $this->signedIntegerValue($row->oldest_due_age_seconds, 'oldest due work age'));

            $stageCode = StageCode::tryFrom($stage);
            $isCohortPaused = $stageCode !== null
                && $this->areScopesPaused($stageCode, $this->policy->workScopes($stageCode, $cohort), $pausedScopeSet, $heldStageSet);

            if ($waitingRemote > 0) {
                $waitingRemoteByStage[$stage] = ($waitingRemoteByStage[$stage] ?? 0) + $waitingRemote;
            }
            if ($storageUnavailable > 0) {
                $storageUnavailableByStage[$stage] = ($storageUnavailableByStage[$stage] ?? 0) + $storageUnavailable;
            }
            if ($noRoute > 0) {
                $noRouteByStage[$stage] = ($noRouteByStage[$stage] ?? 0) + $noRoute;
            }

            if ($isCohortPaused) {
                $pausedByStage[$stage] = ($pausedByStage[$stage] ?? 0) + $dueCount + $pausedWorkCount;

                continue;
            }

            $eligibleByStage[$stage] = ($eligibleByStage[$stage] ?? 0) + $dueCount;
            $pausedByStage[$stage] = ($pausedByStage[$stage] ?? 0) + $pausedWorkCount;
            if ($dueCount > 0) {
                $oldestAgeByStage[$stage] = max($oldestAgeByStage[$stage] ?? 0, $oldestDueAge);
            }
        }

        return [$eligibleByStage, $pausedByStage, $oldestAgeByStage, $waitingRemoteByStage, $storageUnavailableByStage, $noRouteByStage];
    }

    /**
     * @return 'no_work'|'paused'|'waiting_remote_job'|'storage_unavailable'|'no_route'|'active_backlog'|'unconsumed_queue'|'stalled_progress'
     */
    private function classifyStageStatus(
        int $eligibleBacklog,
        int $pausedCount,
        bool $isStagePaused,
        bool $hasActiveConsumer,
        bool $hasSupervisors,
        bool $isStalled,
        int $waitingRemoteCount = 0,
        int $storageUnavailableCount = 0,
        int $noRouteCount = 0,
    ): string {
        if ($eligibleBacklog === 0) {
            if ($pausedCount > 0 || $isStagePaused) {
                return 'paused';
            }
            if ($storageUnavailableCount > 0) {
                return 'storage_unavailable';
            }
            if ($noRouteCount > 0) {
                return 'no_route';
            }
            if ($waitingRemoteCount > 0) {
                return 'waiting_remote_job';
            }

            return 'no_work';
        }

        if (! $hasActiveConsumer && ($hasSupervisors || ! $isStalled)) {
            return 'unconsumed_queue';
        }

        return $isStalled ? 'stalled_progress' : 'active_backlog';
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
    private function routeProcessCount(array $supervisors, QueueRoute $route): int
    {
        $compoundKey = "{$route->connection}:{$route->queue}";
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
            if (array_key_exists($compoundKey, $processes) && is_numeric($processes[$compoundKey])) {
                $total += max(0, (int) $processes[$compoundKey]);

                continue;
            }

            if ($connection === $route->connection && array_key_exists($route->queue, $processes) && is_numeric($processes[$route->queue])) {
                $total += max(0, (int) $processes[$route->queue]);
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
        foreach (DB::table('prc_control_scopes')->where('desired_mode', 'paused')->pluck('scope_key') as $key) {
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
        foreach (DB::table('prc_process_handler_holds')->where('state', 'held')->get(['stage', 'handler_version']) as $row) {
            $stageKey = is_string($row->stage ?? null) ? $row->stage : '';
            $version = is_string($row->handler_version ?? null) ? $row->handler_version : '';
            if ($stageKey === '') {
                continue;
            }
            $stageCode = StageCode::tryFrom($stageKey);
            $activeVersion = $stageCode !== null ? $this->stageRegistry?->handlerVersion($stageCode) : null;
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
            'screening' => DiagnosticValues::intConfig('process.diagnostic_thresholds.analysis_stuck_minutes', 30),
            'extraction' => DiagnosticValues::intConfig('process.diagnostic_thresholds.checkpoint_stuck_minutes', $defaultMinutes),
        ];

        return $thresholds[$stageEnum->value] ?? $defaultMinutes;
    }

    private function hasRecentStageCompletion(string $stage, int $minutes): bool
    {
        return DB::table('prc_process_transitions as t')
            ->join('prc_process_work as w', 'w.id', '=', 't.work_id')
            ->where('t.entity_kind', 'work')
            ->where('w.stage', $stage)
            ->where('t.new_state', 'succeeded')
            ->whereRaw("t.occurred_at >= clock_timestamp() - (? * interval '1 minute')", [$minutes])
            ->exists();
    }

    private function signedIntegerValue(mixed $value, string $context): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new LogicException("{$context} должен быть целым числом.");
    }
}
