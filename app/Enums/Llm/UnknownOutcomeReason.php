<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum UnknownOutcomeReason: string
{
    case RegistrationPending = 'registration_pending';
    case IdentityMismatch = 'identity_mismatch';
    case ResultUnavailable = 'result_unavailable';
    case ReceiptUnavailable = 'receipt_unavailable';
    case ExecutionTimeout = 'execution_timeout';
}
