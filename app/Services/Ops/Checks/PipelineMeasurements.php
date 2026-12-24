<?php

declare(strict_types=1);

namespace App\Services\Ops\Checks;

use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Policy;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Support\Database\SqlRow;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class PipelineMeasurements
{
    public function __construct(
        private StageRegistry $registry,
        private ProcessPolicy $process,
        private ProcessLedgerReadRepository $ledger,
    ) {}

    /** @return list<CheckResult> */
    public function holds(Rules $rules): array
    {
        $held = $this->activeHolds();
        $paused = $this->ledger->pausedKeys();
        $results = [];
        foreach (StageCode::cases() as $stage) {
            foreach ($this->process->stageScopes($stage) as $scope) {
                if ($paused->containsStrict($scope->key)) {
                    continue 2;
                }
            }
            $version = $this->registry->handlerVersion($stage);
            if ($version !== null) {
                $results[] = $rules->hold($stage->value, $version, isset($held[$stage->value]));
            }
        }

        return $results;
    }

    /** @return array<string, true> */
    private function activeHolds(): array
    {
        $held = [];
        foreach ($this->ledger->heldHandlers() as $row) {
            $stage = StageCode::from(is_string($row->stage) ? $row->stage : throw new LogicException('Invalid hold stage'));
            if ($this->registry->handlerVersion($stage) === $row->handler_version) {
                $held[$stage->value] = true;
            }
        }

        return $held;
    }

    public function estimates(Rules $rules, CarbonImmutable $at, Policy $policy, ?int $since): CheckResult
    {
        $output = SqlRow::one(<<<'SQL'
            SELECT count(*) FILTER (WHERE created_at >= ?) AS recent,
                   count(*) AS daily, count(DISTINCT procurement_id) AS procurements
            FROM prc_estimates WHERE created_at >= ? AND created_at < ?
            SQL, [$at->subMinutes($policy->windowMinutes)->toISOString(), $at->subDay()->toISOString(), $at->toISOString()])
            ?? throw new LogicException('Missing output aggregate');

        $workReady = WorkState::Ready->value;
        $stageExtraction = StageCode::Extraction->value;
        $rows = SqlRow::all(<<<SQL
            SELECT w.cohort_key, count(*) AS raw_ready, count(*) FILTER (WHERE i.id IS NULL) AS eligible
            FROM prc_process_work w
            LEFT JOIN prc_operation_intents i ON i.id = w.intent_id AND i.state = 'pending'
            WHERE w.stage = '{$stageExtraction}' AND w.state = '{$workReady}'
            GROUP BY w.cohort_key
            SQL);
        $paused = $this->ledger->pausedKeys();
        $blocked = isset($this->activeHolds()[StageCode::Extraction->value]) || $paused->containsStrict(ControlScopeKey::stage(StageCode::Publication)->value);
        foreach ($this->process->stageScopes(StageCode::Extraction) as $scope) {
            if ($paused->containsStrict($scope->key)) {
                $blocked = true;
            }
        }
        $ready = $raw = 0;
        $pausedReady = 0;
        foreach ($rows as $row) {
            $raw += $row->int('raw_ready');
            if ($blocked) {
                continue;
            }
            foreach ($this->process->workScopes(StageCode::Extraction, $row->string('cohort_key')) as $scope) {
                if ($paused->containsStrict($scope->key)) {
                    $pausedReady += $row->int('eligible');

                    continue 2;
                }
            }
            $ready += $row->int('eligible');
        }

        return $rules->estimates($ready, $raw, $output->int('recent'), $since,
            $output->int('daily'), $output->int('procurements'), $blocked || ($ready === 0 && $pausedReady > 0));
    }
}
