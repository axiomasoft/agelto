<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum AsyncPollError: string
{
    case RegistrationPending = 'registration_pending';
    case MetadataUnavailable = 'metadata_unavailable';
    case ResultUnavailable = 'result_unavailable';
    case RemotePollUnavailable = 'remote_poll_unavailable';
    case TerminalReceiptUnavailable = 'terminal_receipt_unavailable';
    case RecoveryTtlExpired = 'recovery_ttl_expired';
}
