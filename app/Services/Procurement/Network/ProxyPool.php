<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use BrowseHub\Infrastructure\Eloquent\Task;
use Closure;

final readonly class ProxyPool
{
    public function __construct(private ProxySlotLedger $pool, private ProcessTransaction $transaction) {}

    public function acquire(ExecutionLease $lease): void
    {
        if (! $this->transaction->run(fn () => $this->reserve($lease))) {
            throw new ProxySlotUnavailable;
        }
    }

    /**
     * Только локальная постановка. Вложенный acquire адаптера увидит владельца этого поколения.
     * При отказе фиксируем первый proxy_wait до выхода исключением из обработчика.
     *
     * @param  Closure(): Task  $enqueue
     */
    public function enqueueBrowser(ExecutionLease $lease, BrowserProfileCapacity $profiles, Closure $enqueue): void
    {
        $queued = $this->transaction->run(function () use ($lease, $profiles, $enqueue): bool {
            if (! $this->reserve($lease, $profiles)) {
                return false;
            }
            $task = $enqueue();
            $this->pool->handOff($lease, $task->id);

            return true;
        });
        if (! $queued) {
            throw new ProxySlotUnavailable;
        }
    }

    private function reserve(ExecutionLease $lease, ?BrowserProfileCapacity $profiles = null): bool
    {
        if ($this->pool->lock($lease)) {
            return true;
        }
        $capacity = max(1, config()->integer('process.proxy_pool.slots'));
        $aging = min(3600, max(1, config()->integer('process.proxy_pool.aging_seconds')));
        $weights = [];
        foreach (StageCode::cases() as $stage) {
            $weights[$stage->value] = self::weight($stage->value);
        }
        $budget = new ProxySlotBudget($capacity, $profiles);
        foreach ($this->pool->ranked($weights, $aging) as $row) {
            if ($budget->full()) {
                break;
            }
            if ($row->nullableString('holder') !== null) {
                $budget->held($row->nullableString('route_pool_key'));

                continue;
            }

            $current = $row->string('id') === $lease->workId->value->value;
            $browser = $current ? $profiles !== null : self::usesBrowser($row);
            if ($budget->take($browser) && $current) {
                $this->pool->grant($lease);

                return true;
            }
            if ($current) {
                break;
            }
        }
        $this->pool->assertLive($lease);

        return false;
    }

    private static function usesBrowser(LedgerRow $row): bool
    {
        $transport = match ($row->string('stage')) {
            StageCode::Listing->value => 'listing_transport',
            StageCode::Detail->value, StageCode::StatusRefresh->value => 'detail_transport',
            default => null,
        };

        return $transport !== null && config('platforms.'.$row->string('platform').'.'.$transport) === SourceTransport::DesktopBrowser->value;
    }

    /** @return list<LedgerRow> */
    public function status(): array
    {
        return $this->pool->status();
    }

    public static function weight(string $stage): int
    {
        return min(100, max(0, config()->integer('process.proxy_pool.weights.'.$stage, 0)));
    }
}
