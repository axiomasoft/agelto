<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

/**
 * Standalone outbound owner без ProcessAttempt. standalone обслуживает callers,
 * у которых нет собственного Process ExecutionContext.
 */
enum OutboundOperationKind: string
{
    case Standalone = 'standalone';
    case Diagnostic = 'diagnostic';
    case Probe = 'probe';
}
