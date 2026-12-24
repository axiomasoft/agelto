<?php

declare(strict_types=1);

namespace App\Enums\Cleanup;

enum CleanupSignalState: string
{
    case Disabled = 'disabled';
    case Busy = 'busy';
    case Maintenance = 'maintenance';
    case PartialBudget = 'partial_budget';
    case Denied = 'denied';
    case Failing = 'failing';
    case Failed = 'failed';
    case Saturated = 'saturated';
    case Pending = 'pending';
    case IdleNoCandidates = 'idle_no_candidates';
    case Ok = 'ok';
}
