<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Batch;

/**
 * Финансовое состояние элемента партии DirectBatch (`prc_direct_batch_items.financial_state`).
 */
enum DirectBatchItemFinancialState: string
{
    case Queued = 'queued';
    case Claimed = 'claimed';
    case ReceiptRecorded = 'receipt_recorded';
    case NotSent = 'not_sent';
    case UnknownUnresolved = 'unknown_unresolved';
}
