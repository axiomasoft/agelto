<?php

declare(strict_types=1);

namespace App\Services\Ops\Checks;

use App\Enums\Procurement\Process\Delivery\HorizonRole;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Services\Health\ApplicationReadiness;
use App\Services\Health\HorizonRoleStatus;
use App\Services\Ops\Data\CheckCode;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\Status;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Diagnostics\StageQueueInspector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

final class Measurements implements MeasurementSource
{
    /** @return list<CheckResult> */
    public function collect(Checker $checker, CarbonImmutable $at, Policy $policy, ?int $expectedSince): array
    {
        $rules = new Rules($at, $policy);

        return match ($checker) {
            Checker::Disk => [$rules->disk(disk_total_space(storage_path()), disk_free_space(storage_path()))],
            Checker::Scheduler => [$this->scheduler($at)],
            Checker::Horizon => $this->horizon($at),
            Checker::Daemons => $this->daemons($rules),
            Checker::Balance => app(PipelineBalance::class)->collect($at),
            Checker::Queues => $this->queues($rules),
            Checker::Holds => app(PipelineMeasurements::class)->holds($rules),
            Checker::Estimates => [app(PipelineMeasurements::class)->estimates($rules, $at, $policy, $expectedSince)],
        };
    }

    private function scheduler(CarbonImmutable $at): CheckResult
    {
        $store = config('readiness.scheduler.store');
        $heartbeat = Cache::store(is_string($store) ? $store : null)->get(ApplicationReadiness::SchedulerHeartbeatKey);
        $age = is_string($heartbeat) && $heartbeat !== '' ? $at->getTimestamp() - CarbonImmutable::parse($heartbeat)->getTimestamp() : null;
        $stale = $age === null || $age > Config::integer('readiness.scheduler.max_age_minutes') * 60;

        return new CheckResult(CheckCode::T02->value, 'scheduler', $at, $stale ? Status::Breach : Status::Ok,
            $stale ? Severity::Critical : null, sourceAge: $age);
    }

    /** @return list<CheckResult> */
    private function horizon(CarbonImmutable $at): array
    {
        $repository = app(MasterSupervisorRepository::class);
        if (in_array(config('horizon.env'), ['production', 'staging', 'local'], true)) {
            $running = HorizonRoleStatus::mastersAreReady($repository);

            return [new CheckResult(CheckCode::T02->value, 'horizon', $at, $running ? Status::Ok : Status::Breach,
                $running ? null : Severity::Critical)];
        }

        $masters = $repository->all();
        $results = [];
        foreach (HorizonRole::cases() as $role) {
            $status = match (HorizonRoleStatus::evaluateRole($masters, $role->value)) {
                HorizonRoleStatus::STATUS_RUNNING => Status::Ok,
                HorizonRoleStatus::STATUS_PAUSED => Status::Suppressed,
                default => Status::Breach,
            };
            $results[] = new CheckResult(CheckCode::T02->value, 'horizon:'.$role->value, $at, $status,
                $status === Status::Breach ? Severity::Critical : null);
        }

        return $results;
    }

    /** @return list<CheckResult> */
    private function daemons(Rules $rules): array
    {
        $health = app(DaemonReadiness::class)->all();

        return array_map(static fn (DaemonKind $kind) => $rules->daemon($kind->value, $health[$kind->value]), DaemonKind::activeKinds());
    }

    /** @return list<CheckResult> */
    private function queues(Rules $rules): array
    {
        $results = [];
        foreach (app(StageQueueInspector::class)->inspectStageQueues() as $row) {
            array_push($results, ...$rules->queue($row['stage'], $row['connection'].':'.$row['queue'],
                $row['status'], $row['eligible_backlog'], $row['has_active_consumer'], $row['oldest_eligible_age_seconds']));
        }

        return $results;
    }
}
