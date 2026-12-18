<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum Status: string
{
    case Ok = 'ok';
    case Breach = 'breach';
    case Unknown = 'unknown';
    case Suppressed = 'suppressed';
}
