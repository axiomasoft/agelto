<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;

final readonly class HttpAgentHubWebhookTransport implements AgentHubWebhookTransport
{
    public function __construct(private HttpFactory $http) {}

    public function listWebhooks(AgentHubConnection $connection): Response
    {
        return $this->http
            ->baseUrl($connection->origin)
            ->withToken($connection->credential())
            ->acceptJson()
            ->timeout($connection->timeout)
            ->get('/v1/webhooks');
    }

    public function registerWebhook(AgentHubConnection $connection, string $url): Response
    {
        return $this->http
            ->baseUrl($connection->origin)
            ->withToken($connection->credential())
            ->acceptJson()
            ->asJson()
            ->timeout($connection->timeout)
            ->post('/v1/webhooks', ['url' => $url]);
    }
}
