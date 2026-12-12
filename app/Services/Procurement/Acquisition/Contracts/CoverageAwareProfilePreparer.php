<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Contracts;

/** Observation-only feeds cannot settle outstanding coverage assignments. */
interface CoverageAwareProfilePreparer extends AcquisitionProfilePreparer
{
    public function canVerifyCoverage(): bool;
}
