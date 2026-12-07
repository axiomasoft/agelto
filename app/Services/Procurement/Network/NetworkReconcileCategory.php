<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Repositories\Procurement\Network\AdapterHealthRepository;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

/** Crash cleanup belongs to the existing reconcile daemon, never a business retry scheduler. */
final readonly class NetworkReconcileCategory implements ReconcileCategory
{
    public function __construct(private StandaloneOutboundRunner $runner,
        private AdapterHealthRepository $adapters,
        private ProcessTransaction $transaction) {}

    public function name(): string
    {
        return 'outbound_expired_owners';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $heartbeat?->__invoke();

        return $this->runner->expireStale(100)
            + $this->transaction->run(fn (): int => $this->adapters->reap(100));
    }
}
