<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

/**
 * Канонические статусы ответа операций агента (S06, 05-search.md).
 */
enum AgentOperationStatus: string
{
    case Ok = 'ok';
    case Partial = 'partial';
    case Denied = 'denied';
    case Expired = 'expired';
    case Invalid = 'invalid';
    case Unavailable = 'unavailable';
    case Transient = 'transient';
}
