<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use Illuminate\Support\Facades\Redis;
use LogicException;
use Tests\Support\TestIdentity;

final class RedisFixtures
{
    private const int SCAN_COUNT = 500;

    /**
     * Deletes the keys of this worker's namespace (queues, Horizon, locks) and nothing else.
     *
     * FLUSHDB would also wipe every other runner that shares the Redis database. The patterns come from
     * TestIdentity, whose prefixes never match another worker; raw commands are used because the client
     * prefix would be added to a pattern a second time.
     */
    public static function reset(): void
    {
        $client = Redis::connection()->client();
        if (! $client instanceof \Redis) {
            throw new LogicException('Redis fixtures require the phpredis client.');
        }

        $pattern = TestIdentity::fromEnvironment()->redisPrefix().'*';
        $cursor = '0';
        do {
            $reply = $client->rawCommand('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', (string) self::SCAN_COUNT);
            if (! is_array($reply) || ! is_string($reply[0] ?? null) || ! is_array($reply[1] ?? null)) {
                throw new LogicException('Unexpected Redis SCAN reply.');
            }
            $cursor = $reply[0];
            $keys = array_values(array_filter($reply[1], is_string(...)));
            if ($keys !== []) {
                $client->rawCommand('UNLINK', ...$keys);
            }
        } while ($cursor !== '0');
    }
}
