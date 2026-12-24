<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum IncidentEventType: string
{
    case Pending = 'pending';
    case Opened = 'opened';
    case Escalated = 'escalated';
    case Relapsed = 'relapsed';
    case Interrupted = 'interrupted';
    case Discarded = 'discarded';
    case Resolved = 'resolved';
    case Recovering = 'recovering';
    case Acknowledged = 'acknowledged';
}
