<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

interface SchedulesProviderRecovery
{
    public function schedule(): ProviderRecoverySchedule;
}
