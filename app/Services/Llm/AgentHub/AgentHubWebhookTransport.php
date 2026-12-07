<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use Illuminate\Http\Client\Response;

interface AgentHubWebhookTransport
{
    public function listWebhooks(AgentHubConnection $connection): Response;

    public function registerWebhook(AgentHubConnection $connection, string $url): Response;
}
