<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Discovery;

enum RunStatus: string
{
    case Planned = 'planned';
    case Running = 'running';
    case Paused = 'paused';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
