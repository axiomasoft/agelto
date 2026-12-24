<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Projection;

enum TransitionEntityKind: string
{
    case Work = 'work';
    case Run = 'run';
    case Control = 'control';
    case Incident = 'incident';
}
