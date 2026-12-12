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
        public bool $enabled = false,
        public bool $webhookRouteEnabled = false,
        public SecretRef $webhookSecret = new SecretRef(''),
        public string $defaultPreset = '',
        public string $defaultClientId = 'agelto',
        public ?string $baseUrl = null,
        public SecretRef $token = new SecretRef(''),
    ) {}

    public static function fromConfig(): self
    {
        $enabled = config('llm.agenthub.enabled') === true;
        $connections = config('llm.agenthub.connections', []);
        $default = is_array($connections) && is_array($connections['default'] ?? null) ? $connections['default'] : [];

        $origin = is_string($default['origin'] ?? null) && trim($default['origin']) !== '' ? trim($default['origin']) : null;
        $credKey = is_string($default['credential_key'] ?? null) ? $default['credential_key'] : 'agenthub_default';
        $rawToken = config('llm.credentials.'.$credKey);
        $webhookKey = is_string($default['webhook_secret_key'] ?? null) ? $default['webhook_secret_key'] : 'agenthub_webhook_secret';
        $rawWebhookSecret = config('llm.credentials.'.$webhookKey);

        $rawPreset = config('llm.agenthub.default_preset');

        return new self(
            enabled: $enabled,
            webhookRouteEnabled: true,
            webhookSecret: new SecretRef(is_string($rawWebhookSecret) ? $rawWebhookSecret : ''),
            defaultPreset: is_string($rawPreset) ? trim($rawPreset) : '',
            defaultClientId: 'agelto',
            baseUrl: $origin,
            token: new SecretRef(is_string($rawToken) ? $rawToken : ''),
        );
    }
}
