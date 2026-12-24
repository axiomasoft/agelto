<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum AdapterHealthState: string
{
    case Validating = 'validating';
    case Healthy = 'healthy';
    case Suspect = 'suspect';
    case Held = 'held';
}
