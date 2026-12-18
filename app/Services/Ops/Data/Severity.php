<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum Severity: string
{
    case Warning = 'warning';
    case Critical = 'critical';
}
