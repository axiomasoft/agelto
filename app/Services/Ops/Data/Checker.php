<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum Checker: string
{
    case Disk = 'disk';
    case Daemons = 'daemons';
    case Horizon = 'horizon';
    case Scheduler = 'scheduler';
    case Holds = 'holds';
    case Queues = 'queues';
    case Estimates = 'estimates';
    case Balance = 'balance';
}
