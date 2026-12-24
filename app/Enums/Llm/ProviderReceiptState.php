<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum ProviderReceiptState: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Unknown = 'unknown';
    case NotSent = 'not_sent';
    case PreSendNotSent = 'pre_send_not_sent';
}
