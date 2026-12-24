<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

enum IncidentState: string
{
    case Open = 'open';
    case Acknowledged = 'acknowledged';
    case Resolved = 'resolved';
}
