<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWebhookController;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubWebhookTransport;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Errors\OperationDenied;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Registers or synchronizes the inbound Agelto webhook endpoint in AgentHub without persisting secrets.
 */
#[AsCommand(name: 'llm:agenthub:register-webhook', description: 'Зарегистрировать или синхронизировать внутренний webhook Agelto в AgentHub')]
final class RegisterAgentHubWebhookCommand extends Command
{
    protected $signature = 'llm:agenthub:register-webhook
        {--connection=default : Идентификатор подключения AgentHub}
        {--url= : Переопределить URL вебхука Agelto}';

    public function handle(AgentHubWebhookTransport $transport, ControLlmOptions $options): int
    {
        $rawConnection = $this->option('connection');
        if (! is_string($rawConnection)) {
            $this->error('Некорректный идентификатор подключения AgentHub.');

            return self::INVALID;
        }
        $connectionId = $rawConnection;
        if (! AgentHubWebhookController::isValidConnectionId($connectionId)) {
            $this->error("Некорректный идентификатор подключения AgentHub '{$connectionId}'. Ожидается формат ^[a-z0-9][a-z0-9_-]{0,63}$.");

            return self::INVALID;
        }

        try {
            $connection = AgeltoAgentHubConnection::configured($connectionId);
        } catch (OperationDenied $denied) {
            $this->error('Подключение AgentHub не настроено: '.$denied->getMessage());

            return self::FAILURE;
        }

        try {
            $webhookUrl = $this->resolveWebhookUrl($connectionId);
        } catch (InvalidArgumentException $invalid) {
            $this->error($invalid->getMessage());

            return self::INVALID;
        }
        if ($webhookUrl === null) {
            $this->error('Некорректный URL вебхука. Укажите валидный http/https URL через --url или AGENTHUB_WEBHOOK_CALLBACK_BASE_URL.');

            return self::INVALID;
        }

        $secretKey = $this->resolveWebhookSecretKey($connectionId);
        if ($secretKey === null) {
            $this->error("Для подключения AgentHub '{$connectionId}' необходимо явно задать webhook_secret_key в конфигурации.");

            return self::INVALID;
        }

        $lockKey = 'agenthub:webhook:register:'.$connectionId.':'.$this->normalizeUrl($webhookUrl);
        app(ProviderCatalogRepository::class)->lockRegistration(DB::connection($options->connection), $lockKey);

        try {
            return $this->registerUnderLock($transport, $options, $connection, $connectionId, $webhookUrl, $secretKey);
        } finally {
            app(ProviderCatalogRepository::class)->unlockRegistration(DB::connection($options->connection), $lockKey);
        }
    }

    private function registerUnderLock(
        AgentHubWebhookTransport $transport,
        ControLlmOptions $options,
        AgeltoAgentHubConnection $connection,
        string $connectionId,
        string $webhookUrl,
        string $secretKey,
    ): int {
        $listResponse = $transport->listWebhooks($connection);
        if (! $listResponse->successful()) {
            $this->error('Не удалось получить список webhooks из AgentHub (HTTP '.$listResponse->status().').');

            return self::FAILURE;
        }

        $envSecretName = strtoupper($secretKey);

        $existing = $this->findMatchingEndpoint($listResponse->json('data'), $webhookUrl, $connectionId);
        if ($existing !== null) {
            if (! $this->persistEndpointMetadata($options, $connectionId, $existing['id'], $existing['url'], $secretKey)) {
                return self::FAILURE;
            }

            $this->info("Webhook уже зарегистрирован в AgentHub: {$existing['id']} ({$existing['url']}).");
            $this->line("Секрет подписи в БД не сохраняется; убедитесь, что {$envSecretName} (ключ {$secretKey}) задан в .env / Docker Secret.");

            return self::SUCCESS;
        }

        $createResponse = $transport->registerWebhook($connection, $webhookUrl, $connectionId);
        if (! in_array($createResponse->status(), [200, 201], true)) {
            $this->error('Не удалось зарегистрировать webhook в AgentHub (HTTP '.$createResponse->status().').');

            return self::FAILURE;
        }

        $created = $createResponse->json();
        if (! is_array($created) || (array_key_exists('connection_id', $created) && $created['connection_id'] !== $connectionId)) {
            $this->error('Ответ AgentHub не соответствует подключению вебхука.');

            return self::FAILURE;
        }
        $endpointId = $createResponse->json('id');
        $registeredUrl = $createResponse->json('url');
        $signingSecret = $createResponse->json('signing_secret');

        if (! is_string($endpointId) || $endpointId === '') {
            $this->error('AgentHub вернул некорректный ответ при создании webhook (отсутствует id).');

            return self::FAILURE;
        }

        $finalUrl = is_string($registeredUrl) && $registeredUrl !== '' ? $registeredUrl : $webhookUrl;
        if ($this->normalizeUrl($finalUrl) !== $this->normalizeUrl($webhookUrl)) {
            $this->error('Адрес зарегистрированного вебхука не совпадает с запрошенным.');

            return self::FAILURE;
        }
        if (! $this->persistEndpointMetadata($options, $connectionId, $endpointId, $finalUrl, $secretKey)) {
            return self::FAILURE;
        }

        $this->info("Webhook зарегистрирован в AgentHub: {$endpointId} ({$finalUrl}).");
        if (is_string($signingSecret) && $signingSecret !== '') {
            $this->warn("Добавьте секрет в .env или Docker Secret для ключа '{$secretKey}' (в БД секрет НЕ сохраняется):");
            $this->line("{$envSecretName}={$signingSecret}");
        } else {
            $this->line("Убедитесь, что {$envSecretName} (ключ {$secretKey}) задан в .env / Docker Secret (в БД секрет НЕ сохраняется).");
        }

        return self::SUCCESS;
    }

    private function resolveWebhookUrl(string $connectionId): ?string
    {
        $override = $this->option('url');
        $configured = config("llm.agenthub.connections.{$connectionId}.webhook_url");
        $callbackBaseUrl = config('llm.agenthub.webhook_callback_base_url', 'http://app:8080');

        if (is_string($override) && trim($override) !== '') {
            $rawCandidate = trim($override);
        } elseif (is_string($configured) && trim($configured) !== '') {
            $rawCandidate = trim($configured);
        } elseif (is_string($callbackBaseUrl) && trim($callbackBaseUrl) !== '') {
            $rawCandidate = rtrim(trim($callbackBaseUrl), '/').'/api/agenthub/v1/webhook';
        } else {
            return null;
        }

        $validated = filter_var($rawCandidate, FILTER_VALIDATE_URL);
        if (! is_string($validated) || str_contains($validated, '#')) {
            return null;
        }

        $scheme = strtolower((string) parse_url($validated, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $this->withConnectionQuery($validated, $connectionId);
    }

    private function withConnectionQuery(string $url, string $connectionId): string
    {
        $rawQuery = parse_url($url, PHP_URL_QUERY);
        $existing = AgentHubWebhookController::queryConnection(is_string($rawQuery) ? $rawQuery : '');
        if ($existing !== null) {
            if ($existing !== $connectionId) {
                throw new InvalidArgumentException('Параметр connection в URL конфликтует с --connection.');
            }

            return $url;
        }

        if ($connectionId === 'default') {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').'connection='.rawurlencode($connectionId);
    }

    /**
     * @return array{id: string, url: string}|null
     */
    private function findMatchingEndpoint(mixed $items, string $targetUrl, string $connectionId): ?array
    {
        if (! is_array($items)) {
            return null;
        }

        $normalizedTarget = $this->normalizeUrl($targetUrl);

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = $item['id'] ?? null;
            $url = $item['url'] ?? null;
            $enabled = $item['enabled'] ?? true;
            $itemConnectionId = $item['connection_id'] ?? null;

            if (! is_string($id) || $id === '' || ! is_string($url) || $enabled === false) {
                continue;
            }

            if (array_key_exists('connection_id', $item) && $itemConnectionId !== $connectionId) {
                continue;
            }

            if ($this->normalizeUrl($url) === $normalizedTarget) {
                return ['id' => $id, 'url' => $url];
            }
        }

        return null;
    }

    private function normalizeUrl(string $url): string
    {
        return str_contains($url, '?') ? $url : rtrim(trim($url), '/');
    }

    private function resolveWebhookSecretKey(string $connectionId): ?string
    {
        return AgentHubWebhookController::configuredSecretKey($connectionId);
    }

    private function persistEndpointMetadata(ControLlmOptions $options, string $connectionId, string $endpointId, string $url, string $resolvedSecretKey): bool
    {
        return DB::connection($options->connection)->transaction(function () use ($options, $connectionId, $endpointId, $url, $resolvedSecretKey): bool {
            $provider = app(ProviderCatalogRepository::class)->lockAgentHub($options->connection);
            if ($provider === null) {
                $this->error("Провайдер 'agenthub' не найден в llm_providers.");

                return false;
            }

            $config = $provider->connection_config ?? collect();
            $endpoints = $config->get('webhook_endpoints', []);
            if (! is_array($endpoints)) {
                $endpoints = [];
            }

            $endpoints[$connectionId] = [
                'id' => $endpointId,
                'url' => $url,
            ];

            $config->put('connection_id', $connectionId);
            $config->put('webhook_endpoint_id', $endpointId);
            $config->put('webhook_secret_key', $resolvedSecretKey);
            $config->put('webhook_endpoints', $endpoints);
            $config->forget('signing_secret');
            $config->forget('webhook_secret');

            $provider->connection_config = $config;
            app(ProviderCatalogRepository::class)->saveProvider($provider);

            return true;
        });
    }
}
