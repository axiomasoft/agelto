<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum ProviderRecoveryState: string
{
    case Active = 'active';
    case Cold = 'cold';
    case Lost = 'lost';
}
