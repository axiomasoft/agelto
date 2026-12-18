<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum Mode: string
{
    case Off = 'off';
    case Shadow = 'shadow';
    case Live = 'live';
}
