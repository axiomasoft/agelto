<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum ProcessConnection: string
{
    case Short = 'process_short';
    case Long = 'process_long';
    case Download = 'process_download';
    case Ai = 'process_ai';
}
