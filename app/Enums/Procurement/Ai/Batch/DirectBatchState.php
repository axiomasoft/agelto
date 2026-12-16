<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Batch;

/**
 * Жизненный цикл партии DirectBatch в `prc_direct_batches.state`.
 */
enum DirectBatchState: string
{
    case Collecting = 'collecting';
    case Sealed = 'sealed';
    case Uploading = 'uploading';
    case Uploaded = 'uploaded';
    case Submitting = 'submitting';
    case SubmitReconciling = 'submit_reconciling';
    case Polling = 'polling';
    case Downloading = 'downloading';
    case Settling = 'settling';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';
    case CancelledBeforeSubmit = 'cancelled_before_submit';
    case AmbiguousUnknown = 'ambiguous_unknown';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed,
            self::Failed,
            self::Expired,
            self::CancelledBeforeSubmit,
            self::AmbiguousUnknown => true,
            default => false,
        };
    }

    public function isActive(): bool
    {
        return ! $this->isTerminal();
    }
}
