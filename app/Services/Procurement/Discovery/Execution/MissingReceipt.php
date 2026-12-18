<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

enum MissingReceipt
{
    case Unavailable;
    case NotFound;

}
