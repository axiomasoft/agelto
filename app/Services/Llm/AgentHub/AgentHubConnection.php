<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use App\Exceptions\Llm\OperationDenied;

final readonly class AgentHubConnection
{
    private function __construct(
        public string $id,
        public string $origin,
        public string $account,
        #[\SensitiveParameter] private string $token,
        public int $timeout,
        public int $pollInterval,
        public int $maxWait,
        public int $maxUploadBytes,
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
            || preg_match('/[\r\n\x00]/', $token) || ! is_string($origin) || ! is_string($account) || $account === '') {
            throw new OperationDenied('provider_configuration_hold');
        }
        $canonical = rtrim($origin, '/');
        $parts = parse_url($canonical);
        if (! is_array($parts) || ! is_string($parts['host'] ?? null) || preg_match('/[\x00-\x20\x7f]/', $canonical)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || array_diff_key($parts, array_flip(['scheme', 'host', 'port'])) !== []) {
            throw new OperationDenied('provider_configuration_hold');
        }

        $scheme = $parts['scheme'];
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $canonical = $scheme.'://'.strtolower($parts['host']).':'.$port;

        return new self($id, $canonical, $account, $token,
            self::positiveInteger($settings['request_timeout_seconds'] ?? 60),
            self::positiveInteger($settings['poll_interval_seconds'] ?? 5),
            self::positiveInteger($settings['max_wait_seconds'] ?? 540),
            min(52_428_800, self::positiveInteger($settings['max_upload_bytes'] ?? 52_428_800)));
    }

    private static function positiveInteger(mixed $value): int
    {
        if (! is_int($value) && ! is_numeric($value)) {
            throw new OperationDenied('provider_configuration_hold');
        }

        return max(1, (int) $value);
    }

    public function credential(): string
    {
        return $this->token;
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
        throw new \LogicException('AgentHubConnection cannot be serialized.');
    }
}
