<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

final class GarbageCollectionDisk
{
    private const int MAX_RECONCILE_S3_TIMEOUT_SECONDS = 10;

    /** Bounds uninterrupted S3 GC HTTP calls strictly below daemon liveness TTL with zero SDK retries. */
    public static function for(string $diskName): Filesystem
    {
        $disk = Storage::disk($diskName);
        if (! $disk instanceof AwsS3V3Adapter) {
            return $disk;
        }
        $config = $disk->getConfig();
        $rawLive = config('process.daemons.live_seconds', 30);
        $liveSeconds = is_numeric($rawLive) ? max(1, (int) $rawLive) : 30;
        $rawHeartbeat = config('process.daemons.heartbeat_seconds', 10);
        $heartbeatSeconds = is_numeric($rawHeartbeat) ? max(1, (int) $rawHeartbeat) : 10;
        $remainingBudget = max(1, $liveSeconds - $heartbeatSeconds - 1);
        $halfBudget = max(2, intdiv(max(2, $liveSeconds - $heartbeatSeconds), 2));
        $maxTimeout = max(1, min(self::MAX_RECONCILE_S3_TIMEOUT_SECONDS, $remainingBudget, $halfBudget));
        $http = is_array($config['http'] ?? null) ? $config['http'] : [];
        $currentTimeout = $http['timeout'] ?? null;
        $timeout = is_numeric($currentTimeout) && (float) $currentTimeout > 0
            ? min((float) $currentTimeout, (float) $maxTimeout)
            : (float) $maxTimeout;
        $connectTimeout = is_numeric($http['connect_timeout'] ?? null) && (float) $http['connect_timeout'] > 0
            ? min((float) $http['connect_timeout'], $timeout)
            : min(5.0, $timeout);

        return Storage::build([
            ...$config,
            'http' => [...$http, 'connect_timeout' => $connectTimeout, 'timeout' => $timeout],
            'retries' => 0,
        ]);
    }
}
