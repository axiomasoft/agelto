<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

/**
 * Разрешённый белый список read-only операций агента (06.1a, 06.1b, S06).
 */
enum AgentOperationName: string
{
    case Search = 'search';
    case Package = 'package';
    case Evidence = 'evidence';
    case Compare = 'compare';
    case Aggregate = 'aggregate';
    case Contributors = 'contributors';
}
