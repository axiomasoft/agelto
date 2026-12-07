<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Exceptions\Llm\UnknownProviderDriver;
use App\Repositories\Llm\LlmProviderReadRepository;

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
            if ($configuration->driver === 'agenthub' && ($configuration->base_url === null || $configuration->base_url === '')) {
                continue;
            }

            $origins[$configuration->code] = [match ($configuration->driver) {
                'openai' => $configuration->base_url ?? 'https://api.openai.com',
                'gemini' => $configuration->base_url ?? 'https://generativelanguage.googleapis.com',
                'agenthub' => (string) $configuration->base_url,
                'openai_compatible' => $configuration->base_url !== null && $configuration->base_url !== ''
                    ? $configuration->base_url : throw new \RuntimeException('OpenAI-compatible provider has no configured base URL.'),
                default => throw new UnknownProviderDriver($configuration->driver),
            }];
        }

        return $origins;
    }
}
