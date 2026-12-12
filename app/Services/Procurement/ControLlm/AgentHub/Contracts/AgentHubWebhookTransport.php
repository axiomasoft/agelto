<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub\Contracts;

interface AgentHubWebhookTransport
{
    /** @return array{status: int, body: string} */
    public function registerWebhook(string $connectionId, string $webhookUrl, string $secret): array;
}
