<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Throwable;

final readonly class CleanupPipeline
{
    public function __construct(
        private CleanupRegistry $registry,
        private CleanupPolicyRepository $policies,
        private CleanupHistory $history,
        private ProcessClock $clock,
    ) {}

    /**
     * @param  list<string>  $only
     * @return array<string,CleanupResult>
     */
    public function run(array $only = [], bool $dryRun = true, bool $due = false, ?int $limit = null): array
    {
        $keys = array_keys($this->registry->all());
        if (array_diff($only, $keys) !== [] || ($limit !== null && $limit < 1)) {
            throw new InvalidArgumentException('Проверьте обработчик и лимит.');
        }
        $keys = $only === [] ? $keys : array_values(array_unique($only));
        $lock = $dryRun ? null : Cache::lock('cleanup.pipeline', 1800);
        if ($lock !== null && ! $lock->get()) {
            return array_fill_keys($keys, new CleanupResult(reason: 'busy'));
        }

        try {
            return $this->dispatch($keys, $dryRun, $due, $limit);
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array<string,CleanupResult>
     */
    private function dispatch(array $keys, bool $dryRun, bool $due, ?int $limit): array
    {
        $deadline = $this->clock->monotonicNs() + Config::integer('cleanup.budget_seconds') * 1_000_000_000;
        $last = $due ? $this->history->lastAttempts() : [];
        if ($due) {
            usort($keys, static fn (string $a, string $b): int => ($last[$a] ?? 0) <=> ($last[$b] ?? 0));
        }

        $overrides = $this->policies->overrides();
        $results = [];
        $run = null;
        $failed = false;
        foreach ($keys as $key) {
            $started = $this->clock->monotonicNs();
            if ($started >= $deadline) {
                $results[$key] = new CleanupResult(reason: 'time_budget');

                continue;
            }
            $now = $this->clock->dbNow()->value;
            $policy = null;
            try {
                $policy = $this->policies->get($key, $overrides);
                if (! $policy->active()) {
                    $results[$key] = new CleanupResult(reason: 'disabled');

                    continue;
                }
                if (isset($last[$key]) && $now->getTimestamp() < $last[$key] + $policy->interval_minutes * 60) {
                    $results[$key] = new CleanupResult(reason: 'not_due');

                    continue;
                }
                if (! $dryRun) {
                    $run ??= $this->history->start($now);
                }
                $context = new CleanupContext($now, $policy->hours(), min($limit ?? PHP_INT_MAX, $policy->batch_limit), $dryRun);
                $result = $this->registry->resolve($key)->run($context);
            } catch (Throwable $error) {
                // SQL, URL и содержимое файлов не попадают в журнал.
                $result = new CleanupResult(failed: 1, reason: $error::class);
            }
            $results[$key] = $result;
            $failed = $failed || $result->failed > 0;
            if (! $dryRun) {
                $run ??= $this->history->start($now);
                $this->history->record($run, $key, $policy, $now, intdiv($this->clock->monotonicNs() - $started, 1_000_000), $result);
            }
        }
        if ($run !== null) {
            $this->history->finish($run, $failed, $this->clock->dbNow()->value);
        }

        return $results;
    }
}
