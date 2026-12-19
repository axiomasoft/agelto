<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Providers;

use App\Enums\Llm\BuiltinProvider;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use ControLlm\Errors\UnknownProviderDriver;
use ControLlm\Infrastructure\Repositories\LlmProviderReadRepository;
use RuntimeException;

/**
 * Resolves active provider origins and configured AgentHub connections for Proxyma catalog synchronization.
 */
final readonly class AgeltoProviderNetworkCatalog
{
    public function __construct(
        private LlmProviderReadRepository $configured,
    ) {}

    /** @return array<string, list<string>> */
    public function networkOrigins(): array
    {
        $origins = [];
        foreach ($this->configured->active() as $configuration) {
            $baseUrl = is_string($configuration->base_url) ? trim($configuration->base_url) : '';
            if ($configuration->driver === BuiltinProvider::AgentHub->value) {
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
                BuiltinProvider::OpenAi->value => $baseUrl !== '' ? $baseUrl : 'https://api.openai.com',
                BuiltinProvider::Gemini->value => $baseUrl !== '' ? $baseUrl : 'https://generativelanguage.googleapis.com',
                'openai_compatible' => $baseUrl !== ''
                    ? $baseUrl : throw new RuntimeException('OpenAI-compatible provider has no configured base URL.'),
                default => throw new UnknownProviderDriver($configuration->driver),
            }];
        }

        return $origins;
    }

    /**
     * @return list<AgeltoAgentHubConnection>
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
            $connections[] = AgeltoAgentHubConnection::configured((string) $id);
        }

        return $connections;
    }
}
