<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum OutboundOperationState: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Expired = 'expired';
}
