<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Discovery;

enum CallOutcome: string
{
    case Reserved = 'reserved';
    case Submitted = 'submitted';
    case Unknown = 'unknown';
    case Accepted = 'accepted';
    case Invalid = 'invalid';
    case Refused = 'refused';
    case Failed = 'failed';
}
