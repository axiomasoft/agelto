<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum State: string
{
    case Pending = 'pending';
    case Open = 'open';
    case Recovering = 'recovering';
    case Resolved = 'resolved';
}
