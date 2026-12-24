<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Discovery;

enum JobState: string
{
    case Queued = 'queued';
    case Skipped = 'skipped';
    case Reconciling = 'reconciling';
    case AwaitingReceipt = 'awaiting_receipt';
    case Succeeded = 'succeeded';
    case Partial = 'partial';
    case Failed = 'failed';
    case ManualReview = 'manual_review';
    case Unknown = 'unknown';
}
