<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum ProviderRequestState: string
{
    case Prepared = 'prepared';
    case Sending = 'sending';
    case Unknown = 'unknown';
    case AbandonedUnknown = 'abandoned_unknown';
    case Completed = 'completed';
    case FailedKnown = 'failed_known';
}
