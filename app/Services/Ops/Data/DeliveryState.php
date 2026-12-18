<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum DeliveryState: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Accepted = 'accepted';
    case RetryWait = 'retry_wait';
    case Ambiguous = 'ambiguous';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
