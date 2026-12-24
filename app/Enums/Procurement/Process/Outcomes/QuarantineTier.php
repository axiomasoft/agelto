<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum QuarantineTier: string
{
    case Structural = 'structural';
    case AutoRetryExhausted = 'auto_retry_exhausted';
    case ResourceLimit = 'resource_limit';
}
