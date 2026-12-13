<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use Illuminate\Support\Facades\Redis;

final readonly class RedisMemoryInspector
{
    /** @return array<string, string> */
    public function redisMemoryUsage(): array
    {
        $connections = $this->activeConnections();
        if ($connections === []) {
            return [];
        }

        $thresholdConfig = config('process.diagnostic_thresholds.redis_memory_warn_percent', 80.0);
        $thresholdPercent = is_int($thresholdConfig) || is_float($thresholdConfig) || is_string($thresholdConfig)
            ? (float) $thresholdConfig
            : 80.0;

        $findings = [];
        foreach ($connections as $connection) {
            $info = Redis::connection($connection)->info('memory');
            if (! is_array($info)) {
                continue;
            }

            $metrics = isset($info['Memory']) && is_array($info['Memory']) ? $info['Memory'] : $info;
            $usedBytes = $this->numericValue($metrics['used_memory'] ?? null);
            $maxBytes = $this->numericValue($metrics['maxmemory'] ?? null);

            if ($usedBytes === null || $maxBytes === null || $maxBytes <= 0.0) {
                continue;
            }

            $usagePercent = ($usedBytes / $maxBytes) * 100.0;
            if ($usagePercent > $thresholdPercent) {
                $findings["redis_memory_{$connection}"] = sprintf(
                    'Redis (%s): использовано %.1f%% памяти (%s / %s, порог %.0f%%)',
                    $connection,
                    $usagePercent,
                    $this->formatMiB($usedBytes),
                    $this->formatMiB($maxBytes),
                    $thresholdPercent,
                );
            }
        }

        return $findings;
    }

    /** @return list<string> */
    private function activeConnections(): array
    {
        $candidates = [];

        if (config('queue.default') === 'redis') {
            $queueConn = config('queue.connections.redis.connection');
            $candidates[] = is_string($queueConn) && $queueConn !== '' ? $queueConn : 'default';
        }

        $processQueues = config('process.queues');
        if (is_array($processQueues)) {
            foreach ($processQueues as $queueSpec) {
                $queueConnectionName = is_array($queueSpec) ? ($queueSpec['connection'] ?? null) : null;
                if (! is_string($queueConnectionName) || $queueConnectionName === '') {
                    continue;
                }
                if (config("queue.connections.{$queueConnectionName}.driver") === 'redis') {
                    $redisConn = config("queue.connections.{$queueConnectionName}.connection");
                    $candidates[] = is_string($redisConn) && $redisConn !== '' ? $redisConn : 'default';
                }
            }
        }

        if (config('cache.default') === 'redis' || (config('settings.cache.enabled') === true && config('settings.cache.store') === 'redis')) {
            $cacheConn = config('cache.stores.redis.connection');
            $candidates[] = is_string($cacheConn) && $cacheConn !== '' ? $cacheConn : 'cache';
        }

        if (config('session.driver') === 'redis') {
            $sessionConn = config('session.connection');
            $candidates[] = is_string($sessionConn) && $sessionConn !== '' ? $sessionConn : 'session';
        }

        $selected = [];
        $seenEndpoints = [];
        foreach (array_values(array_unique($candidates)) as $connection) {
            $host = config("database.redis.{$connection}.host");
            $port = config("database.redis.{$connection}.port", 6379);
            $hostKey = is_string($host) ? $host : '';
            $portKey = is_scalar($port) ? (string) $port : '6379';
            $endpoint = $hostKey !== '' ? "{$hostKey}:{$portKey}" : $connection;

            if (isset($seenEndpoints[$endpoint])) {
                continue;
            }

            $seenEndpoints[$endpoint] = true;
            $selected[] = $connection;
        }

        return $selected;
    }

    private function numericValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    private function formatMiB(float $bytes): string
    {
        return sprintf('%.1f MiB', $bytes / (1024 * 1024));
    }
}
