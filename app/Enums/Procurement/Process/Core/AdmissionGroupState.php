<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

enum AdmissionGroupState: string
{
    case Admitted = 'admitted';
    case Running = 'running';
    case Released = 'released';
}
