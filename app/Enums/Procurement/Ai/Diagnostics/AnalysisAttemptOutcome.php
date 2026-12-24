<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Diagnostics;

enum AnalysisAttemptOutcome: string
{
    case Started = 'started';
    case Queued = 'queued';
    case WaitingRemoteJob = 'waiting_remote_job';
    case Completed = 'completed';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Blocked = 'blocked';
    case Unknown = 'unknown';
    case FailoverRetry = 'failover_retry';
    case Deferred = 'deferred';
    case Partial = 'partial';
}
