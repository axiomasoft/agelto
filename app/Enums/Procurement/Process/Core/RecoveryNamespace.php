<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

enum RecoveryNamespace: string
{
    case ProviderRecovery = 'provider_recovery';
    case ProviderRecoveryPlan = 'provider_recovery_plan';
}
