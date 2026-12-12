<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/**
 * Validated AgentHub connection descriptor whose secrets are masked in debug output and never serialized.
 */
final readonly class AgentHubConnection
{
    private const int DEFAULT_POLL_INTERVAL_SECONDS = 5;

    private const int DEFAULT_MAX_WAIT_SECONDS = 1800;

    public string $baseUrl;

    public function __construct(
        public string $connectionId,
        string $baseUrl,
        #[SensitiveParameter]
        private string $token,
        #[SensitiveParameter]
        private string $webhookSecret = '',
        public bool $webhooksEnabled = false,
        public int $pollIntervalSeconds = self::DEFAULT_POLL_INTERVAL_SECONDS,
        public int $maxWaitSeconds = self::DEFAULT_MAX_WAIT_SECONDS,
        public string $defaultPreset = 'structured-document-extractor',
        public string $defaultClientId = 'agelto',
        private ?SecretRedactor $redactor = null,
    ) {
        if (trim($connectionId) === '') {
            throw new InvalidArgumentException('AgentHub connection id must not be empty.');
        }

        $trimmed = rtrim(trim($baseUrl), '/');
        if ($trimmed === '' || parse_url($trimmed, PHP_URL_SCHEME) === null || parse_url($trimmed, PHP_URL_HOST) === null) {
            throw new OperationDenied('agenthub_base_url_invalid');
        }
        if ($token === '') {
            throw new OperationDenied('agenthub_token_missing');
        }
        if ($pollIntervalSeconds < 1 || $maxWaitSeconds < $pollIntervalSeconds) {
            throw new InvalidArgumentException('Invalid AgentHub polling intervals.');
        }

        $this->baseUrl = $trimmed;
    }

    public static function fromOptions(
        AgentHubOptions $options,
        ?RoutingSettingsProvider $routingSettings = null,
        ?ProviderEndpointPolicy $endpointPolicy = null,
        ?SecretRedactor $redactor = null,
        string $connectionId = 'default',
    ): self {
        if (! $options->enabled) {
            throw new OperationDenied('agenthub_disabled');
        }

        $baseUrl = $options->baseUrl;
        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            throw new OperationDenied('agenthub_base_url_missing');
        }

        $normalizedUrl = rtrim(trim($baseUrl), '/');
        ($endpointPolicy ?? new ProviderEndpointPolicy)->assertAllowed($normalizedUrl);

        $token = $options->token->isPresent() ? $options->token->reveal() : '';
        $webhookSecret = $options->webhookSecret->isPresent() ? $options->webhookSecret->reveal() : '';

        $routing = $routingSettings?->routing() ?? [];
        $webhooksEnabled = $options->webhookRouteEnabled && ($routing['async_webhooks_enabled'] ?? false);
        $pollInterval = is_int($routing['async_poll_interval_seconds'] ?? null)
            ? max(1, $routing['async_poll_interval_seconds'])
            : self::DEFAULT_POLL_INTERVAL_SECONDS;
        $maxWait = is_int($routing['async_max_wait_seconds'] ?? null)
            ? max($pollInterval, $routing['async_max_wait_seconds'])
            : self::DEFAULT_MAX_WAIT_SECONDS;

        return new self(
            connectionId: $connectionId,
            baseUrl: $normalizedUrl,
            token: $token,
            webhookSecret: $webhookSecret,
            webhooksEnabled: $webhooksEnabled,
            pollIntervalSeconds: $pollInterval,
            maxWaitSeconds: $maxWait,
            defaultPreset: $options->defaultPreset,
            defaultClientId: $options->defaultClientId,
            redactor: $redactor,
        );
    }

    public function token(): string
    {
        return $this->token;
    }

    public function credential(): string
    {
        return $this->token;
    }

    public function webhookSecret(): string
    {
        return $this->webhookSecret;
    }

    public function origin(): string
    {
        $parts = parse_url($this->baseUrl);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new OperationDenied('agenthub_base_url_invalid');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $parts['scheme'].'://'.$parts['host'].$port;
    }

    public function endpoint(string $path): string
    {
        return $this->baseUrl.'/'.ltrim($path, '/');
    }

    /** @return array<string, mixed> */
    public function redacted(): array
    {
        return [
            'connection_id' => $this->connectionId,
            'base_url' => $this->baseUrl,
            'token' => $this->redactor !== null ? $this->redactor->redactText($this->token) : '[redacted]',
            'webhook_secret' => $this->webhookSecret === ''
                ? ''
                : ($this->redactor !== null ? $this->redactor->redactText($this->webhookSecret) : '[redacted]'),
            'webhooks_enabled' => $this->webhooksEnabled,
            'poll_interval_seconds' => $this->pollIntervalSeconds,
            'max_wait_seconds' => $this->maxWaitSeconds,
            'default_preset' => $this->defaultPreset,
            'default_client_id' => $this->defaultClientId,
        ];
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->redacted();
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('AgentHubConnection contains secrets and cannot be serialized.');
    }

    public function __clone(): void
    {
        throw new LogicException('AgentHubConnection cannot be cloned.');
    }
}
