<?php

declare(strict_types=1);

namespace App\Enums\Cleanup;

enum CleanupHandlerStatus: string
{
    case Success = 'success';
    case Skipped = 'skipped';
    case Failed = 'failed';
}
