<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum ProbeState: string
{
    case Due = 'due';
    case Closed = 'closed';
    case Unknown = 'unknown';
    case Blocked = 'blocked';
}
