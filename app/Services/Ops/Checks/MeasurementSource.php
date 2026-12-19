<?php

declare(strict_types=1);

namespace App\Services\Ops\Checks;

use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Policy;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Bind;

#[Bind(Measurements::class)]
interface MeasurementSource
{
    /** @return list<CheckResult> */
    public function collect(Checker $checker, CarbonImmutable $at, Policy $policy, ?int $expectedSince): array;
}
