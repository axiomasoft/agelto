<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum ProviderErrorKind: string
{
    case TransientRateLimit = 'transient_rate_limit';
    case BalanceExhausted = 'balance_exhausted';
    case SpendLimitExceeded = 'spend_limit_exceeded';
    case DailyQuotaExhausted = 'daily_quota_exhausted';
    case AuthExpired = 'auth_expired';
    case ContextLengthExceeded = 'context_length_exceeded';
    case FileProcessing = 'file_processing';
    case ServiceUnavailable = 'service_unavailable';
    case ClientRejected = 'client_rejected';
    case Unknown = 'unknown';
}
