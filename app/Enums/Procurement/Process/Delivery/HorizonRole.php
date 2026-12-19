<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum HorizonRole: string
{
    case Core = 'core';
    case Prepare = 'prepare';
}
