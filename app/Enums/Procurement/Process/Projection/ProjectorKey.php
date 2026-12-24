<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Projection;

enum ProjectorKey: string
{
    case WorkTransitions = 'work_transitions';
    case RunTransitions = 'run_transitions';
    case GovernanceTransitions = 'governance_transitions';
}
