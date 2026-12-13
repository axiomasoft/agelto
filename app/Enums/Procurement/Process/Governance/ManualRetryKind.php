<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

enum ManualRetryKind
{
    case HandlerFault;
    case Quarantine;
    case FailedItem;
}
