<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum ExecutionVia: string
{
    case AgentHubCli = 'agenthub_cli';
    case AgentHubApi = 'agenthub_api';
    case DirectApi = 'direct_api';
}
