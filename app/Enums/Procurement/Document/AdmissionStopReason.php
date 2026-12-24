<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum AdmissionStopReason: string
{
    case CapacityUnknown = 'capacity_unknown';
    case Bytes = 'bytes';
    case Inodes = 'inodes';
    case Downloaded = 'downloaded';
    case Prepared = 'prepared';
    case Slots = 'slots';
    case AutomaticDisabled = 'automatic_disabled';
    case Paused = 'paused';
    case OperatorFull = 'operator_full';
    case AwaitingFull = 'awaiting_full';
}
