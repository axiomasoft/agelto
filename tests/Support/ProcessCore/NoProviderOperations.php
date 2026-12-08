<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Services\Procurement\Process\Contracts\ProviderRecoveryResolver;

/** Test double: a resolver for work without provider operations; inspect finds nothing and settlement is forbidden. */
final readonly class NoProviderOperations implements ProviderRecoveryResolver
{
    public function inspect(WorkId $workId, ?ProviderRecoveryPlan $pinned): ?ProviderRecoveryPlan
    {
        return null;
    }

    public function settleLocked(ProviderRecoveryPlan $plan): void
    {
        throw new \LogicException('No provider operation exists to settle.');
    }

    public function revokeUnclaimedLocked(WorkId $workId, ?ProviderRecoveryPlan $finding = null): void {}
}
