<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Throwable;

final class LegacyDesktopMetrics
{
    private const string PREFIX = 'browsehub_legacy_v1_requests_total:';

    // RedisStore::add использует атомарный SET NX только с положительным TTL.
    private const int COUNTER_TTL = 31536000;

    private const string WINDOW = 'browsehub.legacy-v1.window';

    private const string INCIDENT = 'browsehub.legacy-v1.incident';

    private const array RPC = ['desktop:config', 'desktop:next', 'desktop:other'];

    private const array ROUTES = [
        'config', 'ack', 'downloads.next', 'downloads.heartbeat', 'downloads.fail',
        'downloads.upload', 'downloads.multipart.start', 'downloads.multipart.complete',
        ...self::RPC, LegacyDesktopWindow::TRAFFIC,
    ];

    public function record(string $route): void
    {
        try {
            $cache = $this->counters();
            $key = self::PREFIX.$route;
            if ($cache->add($key, 1, self::COUNTER_TTL)) {
                // Восстановленный ключ может догнать прежнее значение между замерами.
                $this->interrupt('reset');
            } elseif (! is_int($cache->increment($key))) {
                $this->interrupt('unavailable');
            }
        } catch (Throwable) {
            $this->interrupt('unavailable');
        }
    }

    public function count(string $route): ?int
    {
        try {
            $sum = null;
            foreach ($route === 'centrifugo.rpc' ? self::RPC : [$route] as $name) {
                $value = $this->counters()->get(self::PREFIX.$name);
                if ($value === null) {
                    continue;
                }
                $sum = ($sum ?? 0) + $this->counter($value);
            }

            return $sum;
        } catch (Throwable) {
            $this->interrupt('unavailable');

            return null;
        }
    }

    /** @return array<string, mixed> */
    public function observe(bool $persist): array
    {
        try {
            $cache = $this->counters();
            $store = $cache->getStore();
            if (! $store instanceof RedisStore) {
                throw new RuntimeException('Shared Redis counters required');
            }
            $info = $store->connection()->command('info', ['server']);
            if (! is_array($info)) {
                throw new RuntimeException('Invalid Redis process identity');
            }
            $server = $info['Server'] ?? null;
            $run = $info['run_id'] ?? (is_array($server) ? ($server['run_id'] ?? null) : null);
            if (! is_string($run) || $run === '') {
                throw new RuntimeException('Missing Redis process identity');
            }
            $journal = Cache::store('file');
            /** @var array{samples: array<int, array<string, int>>, reason: string, run: ?string, incident: ?string}|null $state */
            $state = $journal->get(self::WINDOW);
            if ($state === null && ! $persist) {
                return ['status' => 'not_observed', 'legacy_delta' => null];
            }
            $window = $state === null ? new LegacyDesktopWindow : LegacyDesktopWindow::restore($state);
            $incident = $journal->get(self::INCIDENT);
            $keys = array_map(static fn (string $route): string => self::PREFIX.$route, self::ROUTES);
            $values = $cache->many($keys);
            $totals = [];
            $reset = false;
            foreach (self::ROUTES as $route) {
                $key = self::PREFIX.$route;
                $value = $values[$key] ?? null;
                if ($value === null) {
                    $reset = true;
                    if ($persist) {
                        $cache->add($key, 0, self::COUNTER_TTL);
                        $value = $cache->get($key);
                    } else {
                        $value = 0;
                    }
                }
                $totals[$route] = $this->counter($value);
            }
            $result = $window->sample(time(), $totals, $run, is_string($incident) ? $incident : null, $reset);
            if ($persist && ! $journal->forever(self::WINDOW, $window->state())) {
                throw new RuntimeException('Cannot persist snapshot');
            }

            return $result;
        } catch (Throwable) {
            $this->interrupt('unavailable');

            return ['status' => 'unavailable', 'legacy_delta' => null];
        }
    }

    private function counters(): Repository
    {
        return Cache::store(Config::string('cache.limiter'));
    }

    private function counter(mixed $value): int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            throw new RuntimeException('Invalid counter');
        }

        return (int) $value;
    }

    private function interrupt(string $reason): void
    {
        try {
            Cache::store('file')->forever(self::INCIDENT, $reason.':'.bin2hex(random_bytes(12)));
        } catch (Throwable) {
            // Отказ телеметрии не должен прерывать запрос.
        }
    }
}
