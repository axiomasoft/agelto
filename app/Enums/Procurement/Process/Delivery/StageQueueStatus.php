<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum StageQueueStatus: string
{
    case Paused = 'paused';
    case StorageUnavailable = 'storage_unavailable';
    case NoRoute = 'no_route';
    case WaitingRemoteJob = 'waiting_remote_job';
    case NoWork = 'no_work';
    case UnconsumedQueue = 'unconsumed_queue';
    case StalledProgress = 'stalled_progress';
    case ActiveBacklog = 'active_backlog';
}
