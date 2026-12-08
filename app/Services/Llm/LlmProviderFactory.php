<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Exceptions\Llm\UnknownProviderDriver;
use App\Repositories\Llm\LlmProviderReadRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;

/**
 * Catalog origins for outbound network sync. Execution belongs to the durable provider owner.
 */
final readonly class LlmProviderFactory
{
    public function __construct(private LlmProviderReadRepository $configured) {}

    /** @return array<string, list<string>> Invoked only by explicit catalog synchronization. */
    public function networkOrigins(): array
    {
        $origins = [];
        foreach ($this->configured->active() as $configuration) {
            $baseUrl = is_string($configuration->base_url) ? trim($configuration->base_url) : '';
            if ($configuration->driver === 'agenthub') {
                $hubUrls = $baseUrl !== '' ? [$baseUrl] : [];
                foreach ($this->agentHubConnections() as $connection) {
                    if (! in_array($connection->origin, $hubUrls, true)) {
                        $hubUrls[] = $connection->origin;
                    }
                }
                if ($hubUrls === []) {
                    continue;
                }
                $origins[$configuration->code] = $hubUrls;

                continue;
            }

            $origins[$configuration->code] = [match ($configuration->driver) {
                'openai' => $baseUrl !== '' ? $baseUrl : 'https://api.openai.com',
                'gemini' => $baseUrl !== '' ? $baseUrl : 'https://generativelanguage.googleapis.com',
                'openai_compatible' => $baseUrl !== ''
                    ? $baseUrl : throw new \RuntimeException('OpenAI-compatible provider has no configured base URL.'),
                default => throw new UnknownProviderDriver($configuration->driver),
            }];
        }

        return $origins;
    }

    /**
     * @return list<AgentHubConnection>
     */
    public function agentHubConnections(): array
    {
        if (config('llm.agenthub.enabled') !== true) {
            return [];
        }

        $configured = config('llm.agenthub.connections', []);
        if (! is_array($configured)) {
            return [];
        }

        $connections = [];
        foreach (array_keys($configured) as $id) {
            $connections[] = AgentHubConnection::configured((string) $id);
        }

        return $connections;
    }
}
