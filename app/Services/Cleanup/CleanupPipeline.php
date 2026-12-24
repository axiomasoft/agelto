<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupReason;
use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Cleanup\CleanupSignals;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Throwable;

final readonly class CleanupPipeline
{
    public function __construct(
        private CleanupRegistry $registry,
        private CleanupPolicyRepository $policies,
        private CleanupHistory $history,
        private ProcessClock $clock,
        private OutboxCatchUp $catchUp,
        private CleanupSignals $signals,
    ) {}

    /**
     * @param  list<CleanupHandlerKey|string>  $only
     * @return array<string,CleanupResult>
     */
    public function run(array $only = [], bool $dryRun = true, bool $due = false, ?int $limit = null): array
    {
        $keys = $this->registry->keys($only);
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Проверьте обработчик и лимит.');
        }
        $groups = [];
        foreach ($keys as $key) {
            $groups[$key === CleanupHandlerKey::ProcessOutbox->value ? 'cleanup.pipeline.'.$key : 'cleanup.pipeline'][] = $key;
        }

        $results = [];
        foreach ($groups as $name => $group) {
            $lock = $dryRun ? null : Cache::lock($name, 180);
            if ($lock !== null && ! $lock->get()) {
                Log::notice('cleanup.busy', ['handlers' => $group]);
                foreach ($group as $key) {
                    $this->signals->deferred($key, CleanupReason::Busy->value);
                }
                $results += array_fill_keys($group, CleanupResult::skippedFor(CleanupReason::Busy));

                continue;
            }

            try {
                $budget = new CleanupBudget($this->clock, Config::integer('cleanup.budget_seconds'), $lock);
                $results += $this->dispatch($group, $dryRun, $due, $limit, $budget);
            } finally {
                $lock?->release();
            }
        }

        return $results;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string,CleanupResult>
     */
    private function dispatch(array $keys, bool $dryRun, bool $due, ?int $limit, CleanupBudget $budget): array
    {
        $last = $due ? $this->history->lastAttempts($keys) : [];
        if ($due) {
            usort($keys, static fn (string $a, string $b): int => ($last[$a] ?? 0) <=> ($last[$b] ?? 0));
        }

        $overrides = $this->policies->overrides();
        $results = [];
        $run = null;
        $failed = false;
        foreach ($keys as $key) {
            $started = $this->clock->monotonicNs();
            if (($stop = $budget->stopReason()) !== null) {
                $results[$key] = new CleanupResult(reason: $stop);
                if (! $dryRun) {
                    $this->signals->deferred($key, $stop);
                }

                continue;
            }
            $now = $this->clock->dbNow()->value;
            $policy = null;
            try {
                $policy = $this->policies->get($key, $overrides);
                if (! $policy->active()) {
                    $results[$key] = CleanupResult::skippedFor(CleanupReason::Disabled);
                    if (! $dryRun) {
                        $this->signals->observe($key, $policy, $now->getTimestamp(), $results[$key]);
                    }

                    continue;
                }
                // Расписание привязано к минутам. Дрейф секунд старта не должен пропускать каждый второй такт.
                if (isset($last[$key]) && intdiv($now->getTimestamp(), 60) < intdiv($last[$key], 60) + $policy->interval_minutes) {
                    $results[$key] = CleanupResult::skippedFor(CleanupReason::NotDue);

                    continue;
                }
                if (! $dryRun) {
                    $run ??= $this->history->start($now);
                }
                if ($key === CleanupHandlerKey::ProcessOutbox->value) {
                    $policy = $this->catchUp->effective($policy, $now, $dryRun);
                }
                $context = new CleanupContext($now, $policy->hours(), min($limit ?? PHP_INT_MAX, $policy->batch_limit), $dryRun, $budget, $policy->interval_minutes);
                $handler = $this->registry->resolve($key);
                $result = ($stop = $budget->stopReason()) === null ? $handler->run($context) : new CleanupResult(reason: $stop);
            } catch (Throwable $error) {
                CleanupFailureReport::record($key, $error);
                $result = new CleanupResult(failed: 1, reason: $error instanceof AuthorizationDenied ? CleanupReason::Denied->value : $error::class);
            }
            $results[$key] = $result;
            $failed = $failed || $result->failed > 0;
            if (! $dryRun) {
                $run ??= $this->history->start($now);
                $this->history->record($run, $key, $policy, $now, intdiv($this->clock->monotonicNs() - $started, 1_000_000), $result);
                if ($policy !== null) {
                    $this->signals->observe($key, $policy, $now->getTimestamp(), $result);
                }
            }
        }
        if ($run !== null) {
            $this->history->finish($run, $failed, $this->clock->dbNow()->value);
        }

        return $results;
    }
}
