<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * Внешний монитор публикует атомарной заменой storage/app/private/outbox-pressure.json.
 * at — Unix seconds, relay_ratio/project_ratio — p95 к базе, pressure_ratio — максимум
 * WAL/реплика/архив к лимитам, vacuum_ok учитывает xmin и два замера роста долга.
 * backlog, peak_day, tick_ratio, batch_p95_ms — измерения стенда за контрольное окно.
 */
final class OutboxCatchUp
{
    public function effective(CleanupPolicy $policy, DateTimeImmutable $now, bool $dryRun): CleanupPolicy
    {
        $until = Config::integer('cleanup.outbox_catch_up_until');
        $timestamp = $now->getTimestamp();
        if ($until <= $timestamp || $until > $timestamp + 7 * 86400 || $policy->interval_minutes !== 1
            || $policy->hours() !== 168 || $policy->batch_limit !== 500) {
            return $policy;
        }

        $file = Config::string('cleanup.outbox_pressure_file');
        $json = @file_get_contents($file, false, null, 0, 4096);
        $sample = is_string($json) ? json_decode($json, true) : null;
        $key = 'cleanup.outbox.batch.'.$until;
        $last = filter_var(Cache::get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 500, 'max_range' => 2000]]);
        $batch = is_array($sample) ? self::batch($sample, $timestamp, is_int($last) ? $last : null) : 500;
        if (! $dryRun) {
            Cache::put($key, $batch, $until - $timestamp);
        }

        return CleanupPolicy::from(['batch_limit' => $batch] + $policy->toArray());
    }

    /** @param array<array-key,mixed> $sample */
    public static function batch(array $sample, int $now, ?int $last): int
    {
        $values = [];
        foreach (['at', 'relay_ratio', 'project_ratio', 'pressure_ratio', 'batch_p95_ms', 'backlog', 'peak_day', 'tick_ratio', 'lag_seconds'] as $name) {
            $value = $sample[$name] ?? null;
            if (! is_numeric($value) || ! is_finite((float) $value) || $value < 0) {
                return 500;
            }
            $values[$name] = (float) $value;
        }
        $latency = max($values['relay_ratio'], $values['project_ratio']);
        $ticks = $values['tick_ratio'];
        if (($sample['vacuum_ok'] ?? null) !== true || $now - $values['at'] > 90 || $values['at'] > $now
            || $ticks <= 0 || $ticks > 1 || $values['lag_seconds'] < 120 || $latency > 1.10
            || $values['batch_p95_ms'] > min(2000, Config::integer('cleanup.budget_seconds') * 200)) {
            return 500;
        }
        $target = (int) ceil(1.5 * ($values['backlog'] / 7 + $values['peak_day']) / (1440 * $ticks));
        if ($values['pressure_ratio'] > 1) {
            return max(500, intdiv($last ?? 500, 2));
        }
        if ($last !== null && ($latency >= 1.07 || $values['pressure_ratio'] >= 0.7)) {
            return min($last, max(1000, min(2000, $target)));
        }

        return max(1000, min(2000, $target));
    }
}
