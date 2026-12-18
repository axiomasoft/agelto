<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupResult;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CleanupSignals
{
    /** Пропуск без запуска не сдвигает last_attempt и очередь следующего такта. */
    public function deferred(string $key, string $reason): void
    {
        Cache::put('cleanup.deferred.'.$key, $reason, 120);
    }

    /** @return array{state:string,last_attempt:?int,last_success:?int,lag_seconds:int,alarm:bool} */
    public function read(string $key, CleanupPolicy $policy, int $now, ?CleanupResult $current = null): array
    {
        $runs = DB::table('cleanup_handler_runs')->where('handler', $key);
        $recent = (clone $runs)->orderByDesc('started_at')->orderByDesc('id')->limit(3)->get();
        $latest = $recent->first();
        $attempt = $latest !== null && is_string($latest->started_at) ? (new DateTimeImmutable($latest->started_at))->getTimestamp() : null;
        $last = (clone $runs)->where('status', 'success')->max('started_at');
        $success = is_string($last) ? (new DateTimeImmutable($last))->getTimestamp() : null;
        $enabled = filter_var(Cache::get('cleanup.enabled.'.$key), FILTER_VALIDATE_INT);
        $since = is_int($enabled) ? $enabled : ($success ?? $attempt ?? $now);
        if (! is_int($enabled) && $success === null && $attempt !== null) {
            $first = (clone $runs)->min('started_at');
            if (is_string($first)) {
                $since = (new DateTimeImmutable($first))->getTimestamp();
            }
        }
        $interval = $policy->interval_minutes * 60;
        $lag = $policy->active() ? max(0, $now - max($success ?? 0, $since) - $interval) : 0;

        $failures = $full = $ok = 0;
        foreach ($recent as $i => $row) {
            if ($row->status === 'failed' && $failures === $i) {
                $failures++;
            }
            if ($row->status !== 'success') {
                continue;
            }
            if ($ok === $i) {
                $ok++;
            }
            $settings = is_string($row->policy) ? json_decode($row->policy, true) : null;
            if (is_array($settings) && is_int($settings['batch_limit'] ?? null)
                && is_numeric($row->eligible) && $row->eligible >= $settings['batch_limit']) {
                $full++;
            }
        }

        $deferred = Cache::get('cleanup.deferred.'.$key);
        $reason = $current->reason ?? (is_string($deferred) ? $deferred : $latest?->reason);
        $state = match (true) {
            ! $policy->active(), $reason === 'storage_disabled' => 'disabled',
            in_array($reason, ['busy', 'maintenance', 'partial_budget', 'denied'], true) => $reason,
            $failures >= 3 => 'failing',
            $failures > 0 => 'failed',
            $full === 3 => 'saturated',
            $latest === null => 'pending',
            $latest->eligible === 0 => 'idle_no_candidates',
            default => 'ok',
        };
        $alarm = ! in_array($state, ['disabled', 'maintenance'], true)
            && ($lag > 2 * $interval + 60 || $failures >= 3 || $latest?->reason === 'denied');
        $open = Cache::get('cleanup.alarm.'.$key) === true;

        return [
            'state' => $state, 'last_attempt' => $attempt, 'last_success' => $success, 'lag_seconds' => $lag,
            'alarm' => $alarm || ($open && $ok < 2),
        ];
    }

    public function observe(string $key, CleanupPolicy $policy, int $now, CleanupResult $result): void
    {
        Cache::forget('cleanup.deferred.'.$key);
        $enabled = 'cleanup.enabled.'.$key;
        if (! $policy->active()) {
            Cache::forget($enabled);

            return;
        }
        Cache::add($enabled, $now);
        $signal = $this->read($key, $policy, $now, $result);
        $alarm = 'cleanup.alarm.'.$key;
        if ($signal['alarm']) {
            if (Cache::add($alarm, true)) {
                Log::warning('cleanup.alarm', ['handler' => $key] + $signal);
            }
        } elseif (Cache::pull($alarm) === true) {
            Log::info('cleanup.recovered', ['handler' => $key] + $signal);
        }
    }
}
