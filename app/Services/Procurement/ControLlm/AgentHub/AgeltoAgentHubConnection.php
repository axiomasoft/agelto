<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Settings\LlmRoutingSettings;
use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\QueryException;
use LogicException;
use PDOException;
use SensitiveParameter;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Throwable;

/**
 * Multi-connection AgentHub descriptor backed by `config('llm.agenthub.*')` and Spatie routing settings.
 */
final readonly class AgeltoAgentHubConnection
{
    private function __construct(
        public string $id,
        public string $origin,
        public string $account,
        #[SensitiveParameter]
        private string $token,
        public int $timeout,
        public int $pollInterval,
        public int $maxWait,
        public int $maxUploadBytes,
        public bool $webhooksEnabled = true,
    ) {}

    public static function configured(string $id): self
    {
        $connections = config('llm.agenthub.connections', []);
        $settings = is_array($connections) ? ($connections[$id] ?? null) : null;
        if (config('llm.agenthub.enabled') !== true || ! is_array($settings)) {
            throw new OperationDenied('provider_configuration_hold');
        }

        $key = $settings['credential_key'] ?? null;
        $token = is_string($key) ? config('llm.credentials.'.$key) : null;
        $origin = $settings['origin'] ?? null;
        $account = $settings['budget_account'] ?? null;
        if (! is_string($token) || $token === ''
            || preg_match('/[\r\n\x00]/', $token)
            || ! is_string($origin)
            || ! is_string($account) || $account === '') {
            throw new OperationDenied('provider_configuration_hold');
        }

        $canonical = rtrim($origin, '/');
        $parts = parse_url($canonical);
        if (! is_array($parts) || ! is_string($parts['host'] ?? null) || preg_match('/[\x00-\x20\x7f]/', $canonical)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || array_diff_key($parts, array_flip(['scheme', 'host', 'port'])) !== []) {
            throw new OperationDenied('provider_configuration_hold');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        $isDefaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $canonical = $scheme.'://'.$host.($port !== null && ! $isDefaultPort ? ':'.$port : '');

        $configuredPoll = self::positiveInteger($settings['poll_interval_seconds'] ?? 5);
        $configuredMaxWait = self::positiveInteger($settings['max_wait_seconds'] ?? 540);
        ['webhooksEnabled' => $webhooksEnabled, 'pollInterval' => $pollInterval, 'maxWait' => $maxWait] = self::resolveRouting($configuredPoll, $configuredMaxWait);

        return new self(
            id: $id,
            origin: $canonical,
            account: $account,
            token: $token,
            timeout: self::positiveInteger($settings['request_timeout_seconds'] ?? 60),
            pollInterval: $pollInterval,
            maxWait: $maxWait,
            maxUploadBytes: min(52_428_800, self::positiveInteger($settings['max_upload_bytes'] ?? 52_428_800)),
            webhooksEnabled: $webhooksEnabled,
        );
    }

    public function credential(): string
    {
        return $this->token;
    }

    public function toCoreConnection(): AgentHubConnection
    {
        return new AgentHubConnection(
            connectionId: $this->id,
            baseUrl: $this->origin,
            token: $this->token,
            webhooksEnabled: $this->webhooksEnabled,
            pollIntervalSeconds: $this->pollInterval,
            maxWaitSeconds: $this->maxWait,
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'origin' => $this->origin,
            'account' => $this->account,
            'token' => '[redacted]',
        ];
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('AgeltoAgentHubConnection cannot be serialized.');
    }

    /** @return array{webhooksEnabled: bool, pollInterval: int, maxWait: int} */
    private static function resolveRouting(int $configuredPoll, int $configuredMaxWait): array
    {
        if (! function_exists('app')) {
            return ['webhooksEnabled' => true, 'pollInterval' => $configuredPoll, 'maxWait' => $configuredMaxWait];
        }

        $container = app();
        if (! $container->bound(LlmRoutingSettings::class) && ! $container->bound('db')) {
            return ['webhooksEnabled' => true, 'pollInterval' => $configuredPoll, 'maxWait' => $configuredMaxWait];
        }

        try {
            $routing = $container->make(LlmRoutingSettings::class);
            $webhooksEnabled = $routing->agenthub_webhooks_enabled;
            $settingPoll = max(1, $routing->agenthub_poll_interval_seconds);
            $settingMaxWait = max(1, $routing->agenthub_max_wait_seconds);
        } catch (Throwable $exception) {
            if ($exception instanceof MissingSettings
                || $exception instanceof QueryException
                || $exception instanceof PDOException) {
                return ['webhooksEnabled' => true, 'pollInterval' => $configuredPoll, 'maxWait' => $configuredMaxWait];
            }

            throw $exception;
        }

        return [
            'webhooksEnabled' => $webhooksEnabled,
            'pollInterval' => $webhooksEnabled
                ? max($configuredPoll, $settingPoll)
                : min($configuredPoll, $settingPoll),
            'maxWait' => $settingMaxWait,
        ];
    }

    private static function positiveInteger(mixed $value): int
    {
        if (! is_int($value) && ! is_numeric($value)) {
            throw new OperationDenied('provider_configuration_hold');
        }

        return max(1, (int) $value);
    }
}
