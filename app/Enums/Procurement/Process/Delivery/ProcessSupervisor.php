<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum ProcessSupervisor: string
{
    case Listing = 'supervisor-process-listing';
    case Acquisition = 'supervisor-process-acquisition';
    case Download = 'supervisor-process-download';
    case Prepare = 'supervisor-process-prepare';
    case Ai = 'supervisor-process-ai';
    case Publication = 'supervisor-process-publication';
}
