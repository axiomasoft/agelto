<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Proxy\ProxyPoolRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

final readonly class ProxyPool
{
    public function __construct(private ProxyPoolRepository $pool, private ProcessTransaction $transaction) {}

    public function acquire(ExecutionLease $lease): void
    {
        $capacity = max(1, config()->integer('process.proxy_pool.slots'));
        $aging = min(3600, max(1, config()->integer('process.proxy_pool.aging_seconds')));
        $weights = [];
        foreach (StageCode::cases() as $stage) {
            $weights[$stage->value] = self::weight($stage->value);
        }
        if (! $this->transaction->run(fn () => $this->pool->acquire($lease, $capacity, $weights, $aging))) {
            throw new ProxySlotUnavailable;
        }
    }

    public static function weight(string $stage): int
    {
        return min(100, max(0, config()->integer('process.proxy_pool.weights.'.$stage, 0)));
    }
}
