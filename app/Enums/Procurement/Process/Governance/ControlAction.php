<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

enum ControlAction: string
{
    case Pause = 'pause';
    case Resume = 'resume';
    case CancelWork = 'cancel-work';
    case CancelRun = 'cancel-run';
    case RetryFault = 'retry-fault';
    case RetryQuarantine = 'retry-quarantine';
    case RetryFailedItem = 'retry-failed-item';
    case ReleaseReviewedListing = 'release-reviewed-listing';
    case ReleaseReviewedWork = 'release-reviewed-work';
    case AckIncident = 'ack-incident';
    case ReleaseHandlerHold = 'release-handler-hold';
}
