<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum DeliveryOutcomeKey: string
{
    case Sent = 'sent';
    case Suppressed = 'suppressed';
    case Failed = 'failed';
    case RetryWait = 'retry_wait';
    case Ambiguous = 'ambiguous';
}
