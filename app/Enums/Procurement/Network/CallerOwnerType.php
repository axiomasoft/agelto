<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum CallerOwnerType: string
{
    case ProcessAttempt = 'process_attempt';
    case OutboundOperation = 'outbound_operation';
}
