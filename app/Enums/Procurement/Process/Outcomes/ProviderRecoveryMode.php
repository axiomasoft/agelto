<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum ProviderRecoveryMode: string
{
    case ResumeAsyncOperation = 'resume_async_operation';
    case ResumeFromReceipt = 'resume_from_receipt';
    case ResumeProviderAsset = 'resume_provider_asset';
    case KnownRetryEligible = 'known_retry_eligible';
    case BlockedUnknown = 'blocked_unknown';
}
