<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum AttemptTerminalKind: string
{
    case Blocked = 'blocked';
    case Deferred = 'deferred';
    case Succeeded = 'succeeded';
    case Partial = 'partial';
    case FailedItem = 'failed_item';
    case Interrupted = 'interrupted';
    case Cancelled = 'cancelled';
    case Superseded = 'superseded';
}
