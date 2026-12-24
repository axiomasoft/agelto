<?php

declare(strict_types=1);

namespace App\Enums\Cleanup;

enum CleanupRetentionMode: string
{
    case Immediate = 'immediate';
    case Ttl = 'ttl';
    case Disabled = 'disabled';
}
