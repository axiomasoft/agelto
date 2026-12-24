<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Diagnostics;

enum AnalysisAttemptEvent: string
{
    case AttemptStarted = 'attempt_started';
    case AttemptDenied = 'attempt_denied';
    case AttemptCompleted = 'attempt_completed';
    case AttemptFailed = 'attempt_failed';
    case RemoteSubmitted = 'remote_submitted';
    case FailoverScheduled = 'failover_scheduled';
    case RetryScheduled = 'retry_scheduled';
    case SubmitSendDenied = 'submit_send_denied';
    case SubmitRejected = 'submit_rejected';
    case RemoteJobDiscovered = 'remote_job_discovered';
    case TransportBlocked = 'transport_blocked';
    case PollDeferred = 'poll_deferred';
    case RecoveryTtlExpired = 'recovery_ttl_expired';
    case RecoveryReceiptCaptured = 'recovery_receipt_captured';
    case StageBlocked = 'stage_blocked';
    case ValidationBlocked = 'validation_blocked';
    case StageFailure = 'stage_failure';
    case StageSucceeded = 'stage_succeeded';
}
