<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum TransportKind: string
{
    case AgentHubGateway = 'agenthub_gateway';
    case DirectApi = 'direct_api';
}
