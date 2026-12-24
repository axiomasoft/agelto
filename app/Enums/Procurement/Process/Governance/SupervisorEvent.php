<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

enum SupervisorEvent: string
{
    case Ready = 'ready';
    case Heartbeat = 'heartbeat';
    case TickStart = 'tick_start';
    case TickDone = 'tick_done';
    case Stopping = 'stopping';
}
