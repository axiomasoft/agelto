<?php

declare(strict_types=1);

namespace App\Enums\Cleanup;

enum CleanupReason: string
{
    case Busy = 'busy';
    case PartialBudget = 'partial_budget';
    case Maintenance = 'maintenance';
    case Denied = 'denied';
    case Disabled = 'disabled';
    case NotDue = 'not_due';
    case StorageDisabled = 'storage_disabled';
    case PreviewUnavailable = 'preview_unavailable';
}
