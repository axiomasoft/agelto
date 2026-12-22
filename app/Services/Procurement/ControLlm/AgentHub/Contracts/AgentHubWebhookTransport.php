<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub\Contracts;

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use Illuminate\Http\Client\Response;

interface AgentHubWebhookTransport
{
    public function listWebhooks(AgeltoAgentHubConnection $connection): Response;

    public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response;
}
