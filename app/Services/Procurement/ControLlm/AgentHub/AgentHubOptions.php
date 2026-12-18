<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use Packman\Config\Data\SecretRef;

/**
 * Immutable AgentHub client and webhook configuration on the Agelto host side.
 */
final readonly class AgentHubOptions
{
    public function __construct(
        public SecretRef $webhookSecret = new SecretRef(''),
        public string $defaultPreset = '',
        public ?string $baseUrl = null,
    ) {}

    public static function fromConfig(): self
    {
        $connections = config('llm.agenthub.connections', []);
        $default = is_array($connections) && is_array($connections['default'] ?? null) ? $connections['default'] : [];

        $origin = is_string($default['origin'] ?? null) && trim($default['origin']) !== '' ? trim($default['origin']) : null;
        $webhookKey = is_string($default['webhook_secret_key'] ?? null) ? $default['webhook_secret_key'] : 'agenthub_webhook_secret';
        $rawWebhookSecret = config('llm.credentials.'.$webhookKey);

        $rawPreset = config('llm.agenthub.default_preset');

        return new self(
            webhookSecret: new SecretRef(is_string($rawWebhookSecret) ? $rawWebhookSecret : ''),
            defaultPreset: is_string($rawPreset) ? trim($rawPreset) : '',
            baseUrl: $origin,
        );
    }
}
