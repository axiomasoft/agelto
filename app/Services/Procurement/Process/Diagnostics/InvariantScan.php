<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Authority\InvariantRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;

/** first tick and then once per 60 monotonic seconds, independent of delivery. */
final class InvariantScan implements ReconcileCategory
{
    public const int INTERVAL_SECONDS = 60;

    private ?int $nextScanNs = null;

    public function __construct(
        private readonly InvariantRepository $invariants,
        private readonly ProcessTransaction $transaction,
        private readonly ProcessClock $clock,
    ) {}

    public function name(): string
    {
        return 'invariant';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $now = $this->clock->monotonicNs();
        if ($this->nextScanNs !== null && $now < $this->nextScanNs) {
            return 0;
        }
        if (DB::connection()->transactionLevel() !== 0) {
            // A nested commit cannot release row locks or switch isolation level. Leave cadence
            // due for the next standalone tick.
            return 0;
        }
        $violations = $this->transaction->runReadOnlyRepeatableRead(
            fn (): array => $this->invariants->readBatch(RecoveryReconciler::BATCH),
        );
        $changed = 0;
        foreach ($violations as $violation) {
            DaemonStopRequested::checkpoint($heartbeat);
            // Stable IDs outside retry. No read transaction remains when control is mutated.
            $ids = [ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random()];
            if ($this->transaction->run(fn (): bool => $this->invariants->recordAndHold($violation, ...$ids))) {
                $changed++;
            }
        }
        $this->nextScanNs = $now + self::INTERVAL_SECONDS * 1_000_000_000;

        return $changed;
    }
}
