<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;

final class ToolContext
{
    /** @param bool|\Closure(): bool $lose lease loss now (true) or from the first heartbeat after the closure returns true */
    public static function make(bool|\Closure $lose = false): ExecutionContext
    {
        $clock = new class implements ProcessClock
        {
            public function dbNow(): DbInstant
            {
                return new DbInstant(new \DateTimeImmutable);
            }

            public function monotonicNs(): int
            {
                return hrtime(true);
            }

            public function sleep(Duration $duration): void
            {
                usleep($duration->milliseconds * 1000);
            }
        };
        $keeper = new class($lose) implements LeaseKeeper
        {
            public function __construct(private bool|\Closure $lose) {}

            public function heartbeat(ExecutionLease $lease): LeaseRenewal
            {
                $lost = $this->lose instanceof \Closure ? ($this->lose)() : $this->lose;

                return $lost ? LeaseRenewal::lost() : LeaseRenewal::renewed(new DbInstant(new \DateTimeImmutable('+360 seconds')));
            }

            public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
            {
                throw new \LogicException('Not used by tool');
            }
        };
        $lease = new ExecutionLease(new WorkId(ContractFixtures::id()), ContractFixtures::id(2), 1, ContractFixtures::id(3), new \DateTimeImmutable('+360 seconds'), 1, ContractFixtures::hash(), 0, null, StageCode::Prepare, 'tool-fixture/1');

        return new ExecutionContext($lease, $keeper, $clock, Duration::seconds(240), Duration::seconds(360), new Duration(100), Duration::seconds(30), Duration::seconds(30));
    }
}
