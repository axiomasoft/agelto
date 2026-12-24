<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Services\Ops\Checks\MeasurementSource;
use App\Services\Ops\Data\CheckCode;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\LeaseBudget;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Slot;
use App\Services\Ops\Data\Status;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Time\Monotonic;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class Supervisor
{
    public function __construct(
        private ProcessClock $clock,
        private CheckSlots $slots,
        private MeasurementSource $measurements,
        private DeadManSwitch $heartbeat,
    ) {}

    /** @return array<string, list<CheckResult>> */
    public function run(string $environment, Policy $policy, bool $dryRun): array
    {
        $started = Monotonic::seconds();
        $at = CarbonImmutable::instance($this->clock->dbNow()->value);
        $report = [];
        $lostLease = false;

        try {
            foreach (Checker::cases() as $checker) {
                $slot = $this->slots->claim($environment, $checker, $at, $policy, $dryRun);
                if ($slot === null) {
                    continue;
                }
                $begin = Monotonic::seconds();
                try {
                    $results = $begin - $started >= LeaseBudget::SUPERVISOR_SECONDS
                        ? $this->unavailable($slot, 'budget_exhausted')
                        : $this->measure($slot);
                } catch (Throwable) {
                    $results = $this->unavailable($slot, 'source_unavailable');
                }

                $duration = (int) ((Monotonic::seconds() - $begin) * 1000);
                if ($dryRun || $this->slots->complete($slot, $results, $duration)) {
                    $report[$checker->value] = $results;
                } else {
                    $lostLease = true;
                }
            }
        } finally {
            DB::purge('ops_observer');
        }

        if (! $dryRun && ! $lostLease && $report !== []) {
            DB::afterCommit(fn () => $this->heartbeat->supervisor($report));
        }

        return $report;
    }

    /** @return list<CheckResult> */
    private function measure(Slot $slot): array
    {
        $collect = fn () => $this->measurements->collect(
            $slot->checker, $slot->asOf, $slot->policy,
            $slot->checker === Checker::Estimates ? $slot->expectedSince() : null,
        );
        if (! in_array($slot->checker, [Checker::Daemons, Checker::Queues, Checker::Holds, Checker::Estimates, Checker::Balance], true)) {
            return $collect();
        }

        // A separate read-only session keeps Horizon/Redis outside the writer transaction.
        if (! isset(DB::getConnections()['ops_observer'])) {
            $config = DB::connection()->getConfig();
            if (! is_array($config)) {
                throw new \LogicException('Database configuration is missing.');
            }
            // Purging the observer must not discard the writer's after-commit callbacks.
            unset($config['read'], $config['write'], $config['name']);
            $connection = DB::connectUsing('ops_observer', $config);
            try {
                $connection->statement('SET default_transaction_read_only = on');
                $connection->statement('SET statement_timeout = '.(LeaseBudget::STATEMENT_SECONDS * 1000));
                $connection->statement("SET lock_timeout = '200ms'");
            } catch (Throwable $failure) {
                DB::purge('ops_observer');
                throw $failure;
            }
        }

        return DB::usingConnection('ops_observer', $collect);
    }

    /** @return list<CheckResult> */
    private function unavailable(Slot $slot, string $code): array
    {
        $results = [];
        foreach ($slot->previous as $previous) {
            if (is_array($previous) && is_string($previous['check_id'] ?? null) && is_string($previous['scope'] ?? null)) {
                $results[] = new CheckResult($previous['check_id'], $previous['scope'], $slot->asOf,
                    Status::Unknown, diagnostic: $code, stage: is_string($previous['stage'] ?? null) ? $previous['stage'] : null);
            }
        }

        return $results ?: [new CheckResult(CheckCode::T02->value, 'source:'.$slot->checker->value, $slot->asOf, Status::Unknown, diagnostic: $code)];
    }
}
