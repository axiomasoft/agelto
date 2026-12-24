<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum DemandWaitReason: string
{
    case RateWait = 'rate_wait';
    case BudgetWait = 'budget_wait';
    case CapacityWait = 'capacity_wait';
    case FifoPredecessor = 'fifo_predecessor';
    case FifoPredecessorWait = 'fifo_predecessor_wait';
    case FifoSkipBound = 'fifo_skip_bound';
    case QueueFull = 'queue_full';
    case QuotaWindowWait = 'quota_window_wait';
    case QuotaExhausted = 'quota_exhausted';
    case SliceExhausted = 'slice_exhausted';
    case WorkBudgetExhausted = 'work_budget_exhausted';
}
