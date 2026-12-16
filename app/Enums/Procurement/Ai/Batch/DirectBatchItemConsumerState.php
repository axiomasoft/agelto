<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Batch;

/**
 * Потребительское состояние элемента партии DirectBatch (`prc_direct_batch_items.consumer_state`).
 */
enum DirectBatchItemConsumerState: string
{
    case Waiting = 'waiting';
    case Woken = 'woken';
    case Consumed = 'consumed';
    case Superseded = 'superseded';
    case Cancelled = 'cancelled';
}
