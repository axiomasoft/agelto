<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubWebhookTransport;
use App\Settings\LlmRoutingSettings;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use Database\Seeders\LlmCatalogSeeder;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\FinancialFixtures;

test('llm:agenthub:register-webhook регистрирует endpoint, сохраняет только webhook_endpoint_id и не сохраняет секрет в БД', function (): void {
    config([
        'app.url' => 'http://app:8080',
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.webhook_secret_key' => 'agenthub_webhook_secret',
        'llm.credentials.agenthub_default' => 'client-token-123',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => ['api_version' => 'v1'],
        ],
    );

    $endpointId = 'aaaaaaaa-bbbb-4ccc-8ddd-111111111111';
    $signingSecret = str_repeat('ab', 32);
    $registeredCalls = [];

    app()->bind(AgentHubWebhookTransport::class, static function () use ($endpointId, $signingSecret, &$registeredCalls): AgentHubWebhookTransport {
        return new class($endpointId, $signingSecret, $registeredCalls) implements AgentHubWebhookTransport
        {
            /** @param list<array{origin: string, token: string, url: string}> $registeredCalls */
            public function __construct(private string $endpointId, private string $signingSecret, private array &$registeredCalls) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => []], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->registeredCalls[] = ['origin' => $connection->origin, 'token' => $connection->credential(), 'url' => $url];

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
                    'id' => $this->endpointId,
                    'url' => 'http://app:8080/api/agenthub/v1/webhook',
                    'enabled' => true,
                    'signing_secret' => $this->signingSecret,
                ], JSON_THROW_ON_ERROR)));
            }
        };
    });

    $this->artisan('llm:agenthub:register-webhook')
        ->expectsOutputToContain($endpointId)
        ->expectsOutputToContain('AGENTHUB_WEBHOOK_SECRET='.$signingSecret)
        ->assertExitCode(0);

    $provider = Provider::query()->where('code', 'agenthub')->sole();
    $config = $provider->connection_config->all();

    expect($config['webhook_endpoint_id'] ?? null)->toBe($endpointId)
        ->and($config['webhook_secret_key'] ?? null)->toBe('agenthub_webhook_secret')
        ->and($config['api_version'] ?? null)->toBe('v1')
        ->and($config)->not->toHaveKey('signing_secret')
        ->and($config)->not->toHaveKey('webhook_secret')
        ->and(json_encode($config, JSON_THROW_ON_ERROR))->not->toContain($signingSecret)
        ->and($registeredCalls)->toBe([
            ['origin' => 'http://agenthub:8080', 'token' => 'client-token-123', 'url' => 'http://app:8080/api/agenthub/v1/webhook'],
        ]);
});

test('llm:agenthub:register-webhook идемпотентен при уже зарегистрированном URL', function (array $binding): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.credentials.agenthub_default' => 'client-token-123',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $existingId = 'bbbbbbbb-cccc-4ddd-8eee-222222222222';
    $listCalls = 0;
    $registerCalls = 0;
    app()->bind(AgentHubWebhookTransport::class, static function () use ($existingId, &$listCalls, &$registerCalls, $binding): AgentHubWebhookTransport {
        return new class($existingId, $listCalls, $registerCalls, $binding) implements AgentHubWebhookTransport
        {
            public function __construct(private string $existingId, private int &$listCalls, private int &$registerCalls, private array $binding) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                $this->listCalls++;

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
                    'data' => [
                        [
                            'id' => 'another-endpoint',
                            'url' => 'http://agelto-app:8080/api/agenthub/v1/webhook',
                            'connection_id' => 'other',
                        ],
                        [
                            ...$this->binding,
                            'id' => $this->existingId,
                            'url' => 'http://agelto-app:8080/api/agenthub/v1/webhook',
                            'enabled' => true,
                            'created_at' => '2026-12-08T00:00:00Z',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->registerCalls++;

                return new Response(new PsrResponse(500));
            }
        };
    });

    $this->artisan('llm:agenthub:register-webhook', [
        '--url' => 'http://agelto-app:8080/api/agenthub/v1/webhook/',
    ])
        ->expectsOutputToContain($existingId)
        ->assertExitCode(0);

    expect($listCalls)->toBe(1)->and($registerCalls)->toBe(0);
    $provider = Provider::query()->where('code', 'agenthub')->sole();
    expect($provider->connection_config->get('webhook_endpoint_id'))->toBe($existingId);
})->with([
    'legacy' => [[]],
    'bound' => [['connection_id' => 'default']],
]);

test('llm:agenthub:register-webhook завершается ошибкой при отключённом AgentHub', function (): void {
    config(['llm.agenthub.enabled' => false]);

    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(1);
});

test('llm:agenthub:register-webhook использует внутренний Docker URL вместо APP_URL=localhost и добавляет ?connection= для вторичных подключений', function (): void {
    config([
        'app.url' => 'http://localhost:8080',
        'llm.agenthub.enabled' => true,
        'llm.agenthub.webhook_callback_base_url' => 'http://nginx',
        'llm.agenthub.connections.default.origin' => 'http://agenthub-primary:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.webhook_secret_key' => 'agenthub_webhook_secret',
        'llm.agenthub.connections.secondary' => [
            'origin' => 'http://agenthub-secondary:8080',
            'credential_key' => 'agenthub_secondary',
            'webhook_secret_key' => 'agenthub_secondary_webhook_secret',
            'budget_account' => 'agenthub-secondary',
        ],
        'llm.credentials.agenthub_default' => 'token-default',
        'llm.credentials.agenthub_secondary' => 'token-secondary',
        'llm.credentials.agenthub_secondary_webhook_secret' => 'sec-webhook-secret',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $registered = [];
    app()->bind(AgentHubWebhookTransport::class, static function () use (&$registered): AgentHubWebhookTransport {
        return new class($registered) implements AgentHubWebhookTransport
        {
            /** @param list<array{origin: string, url: string}> $registered */
            public function __construct(private array &$registered) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => []], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->registered[] = ['origin' => $connection->origin, 'url' => $url];
                $id = str_contains($connection->origin, 'secondary')
                    ? '22222222-2222-4222-8222-222222222222'
                    : '11111111-1111-4111-8111-111111111111';

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
                    'id' => $id,
                    'url' => $url,
                    'enabled' => true,
                ], JSON_THROW_ON_ERROR)));
            }
        };
    });

    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(0);
    $this->artisan('llm:agenthub:register-webhook', ['--connection' => 'secondary'])->assertExitCode(0);

    expect($registered)->toBe([
        ['origin' => 'http://agenthub-primary:8080', 'url' => 'http://nginx/api/agenthub/v1/webhook'],
        ['origin' => 'http://agenthub-secondary:8080', 'url' => 'http://nginx/api/agenthub/v1/webhook?connection=secondary'],
    ]);

    // Проверяем, что AgentHubWebhookController по ?connection=secondary проверяет секрет и обновляет операцию этого подключения.
    $period = FinancialFixtures::reset();
    [, , , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = '33333333-3333-4333-8333-333333333333';
    app(AsyncOperationRepository::class)->create($physical, 'secondary', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => AsyncOperationStatus::Running->value,
    ]);

    $body = json_encode([
        'event_id' => '44444444-4444-4444-8444-444444444444',
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $ts = time();
    $sig = "t={$ts},v1=".hash_hmac('sha256', $ts.'.'.$body, 'sec-webhook-secret');

    $this->call('POST', '/api/agenthub/v1/webhook?connection=secondary', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $sig,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(200)->assertJson(['ok' => true]);

    expect(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('remote_status'))
        ->toBe('completed');
});

test('llm:agenthub:register-webhook удерживает advisory lock PostgreSQL на время list+create и предотвращает дубли', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.webhook_callback_base_url' => 'http://app:8080',
        'llm.agenthub.connections.default.origin' => 'http://agenthub-lock:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.credentials.agenthub_default' => 'client-token-lock',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $lockKey = 'agenthub:webhook:register:default:http://app:8080/api/agenthub/v1/webhook';
    $pg = DB::connection('pgsql');
    $secondPdo = new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $pg->getConfig('host'),
            $pg->getConfig('port'),
            $pg->getConfig('database'),
        ),
        (string) $pg->getConfig('username'),
        (string) $pg->getConfig('password'),
    );

    $endpoints = [];
    $lockHeldDuringList = null;
    $lockHeldDuringCreate = null;

    app()->bind(AgentHubWebhookTransport::class, static function () use ($secondPdo, $lockKey, &$endpoints, &$lockHeldDuringList, &$lockHeldDuringCreate): AgentHubWebhookTransport {
        return new class($secondPdo, $lockKey, $endpoints, $lockHeldDuringList, $lockHeldDuringCreate) implements AgentHubWebhookTransport
        {
            /** @param list<array<string, mixed>> $endpoints */
            public function __construct(
                private PDO $secondPdo,
                private string $lockKey,
                private array &$endpoints,
                private ?bool &$lockHeldDuringList,
                private ?bool &$lockHeldDuringCreate,
            ) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                $this->lockHeldDuringList = ! $this->tryCompetitorLock();

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => $this->endpoints], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->lockHeldDuringCreate = ! $this->tryCompetitorLock();
                $created = [
                    'id' => 'cccccccc-dddd-4eee-8fff-333333333333',
                    'url' => $url,
                    'enabled' => true,
                    'signing_secret' => 'secret-once',
                ];
                $this->endpoints[] = $created;

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode($created, JSON_THROW_ON_ERROR)));
            }

            private function tryCompetitorLock(): bool
            {
                $stmt = $this->secondPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
                $stmt->execute([$this->lockKey]);
                $acquiredByCompetitor = (bool) $stmt->fetchColumn();
                if ($acquiredByCompetitor) {
                    $unlock = $this->secondPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
                    $unlock->execute([$this->lockKey]);
                }

                return $acquiredByCompetitor;
            }
        };
    });

    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(0);
    // Сериализованный второй вызов видит созданный endpoint под lock и не создаёт дубликат.
    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(0);

    $afterStmt = $secondPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
    $afterStmt->execute([$lockKey]);
    $releasedAfterCommand = (bool) $afterStmt->fetchColumn();
    if ($releasedAfterCommand) {
        $unlock = $secondPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
        $unlock->execute([$lockKey]);
    }

    expect($lockHeldDuringList)->toBeTrue()
        ->and($lockHeldDuringCreate)->toBeTrue()
        ->and($releasedAfterCommand)->toBeTrue()
        ->and(count($endpoints))->toBe(1);
});

test('AgentHubConnection применяет LlmRoutingSettings::agenthub_webhooks_enabled и agenthub_poll_interval_seconds', function (): void {
    (new LlmCatalogSeeder)->run();
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.poll_interval_seconds' => 5,
        'llm.credentials.agenthub_default' => 'token-settings',
    ]);

    /** @var LlmRoutingSettings $settings */
    $settings = app(LlmRoutingSettings::class);
    $settings->agenthub_webhooks_enabled = true;
    $settings->agenthub_poll_interval_seconds = 45;
    $settings->save();

    $withWebhooks = AgeltoAgentHubConnection::configured('default');
    expect($withWebhooks->webhooksEnabled)->toBeTrue()
        ->and($withWebhooks->pollInterval)->toBe(45);

    $settings->agenthub_webhooks_enabled = false;
    $settings->agenthub_poll_interval_seconds = 45;
    $settings->save();

    $withoutWebhooksDefault = AgeltoAgentHubConnection::configured('default');
    expect($withoutWebhooksDefault->webhooksEnabled)->toBeFalse()
        ->and($withoutWebhooksDefault->pollInterval)->toBe(5);

    $settings->agenthub_poll_interval_seconds = 3;
    $settings->save();

    $withoutWebhooksCustom = AgeltoAgentHubConnection::configured('default');
    expect($withoutWebhooksCustom->webhooksEnabled)->toBeFalse()
        ->and($withoutWebhooksCustom->pollInterval)->toBe(3);
});

test('llm:agenthub:register-webhook применяет ?connection= к --url, отклоняет конфликты и печатает webhook_secret_key подключения', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub-primary:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.webhook_secret_key' => 'agenthub_webhook_secret',
        'llm.agenthub.connections.secondary' => [
            'origin' => 'http://agenthub-secondary:8080',
            'credential_key' => 'agenthub_secondary',
            'webhook_secret_key' => 'agenthub_secondary_webhook_secret',
            'budget_account' => 'agenthub-secondary',
        ],
        'llm.credentials.agenthub_default' => 'token-default',
        'llm.credentials.agenthub_secondary' => 'token-secondary',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $signingSecret = str_repeat('cd', 24);
    $calls = [];
    app()->bind(AgentHubWebhookTransport::class, static function () use ($signingSecret, &$calls): AgentHubWebhookTransport {
        return new class($signingSecret, $calls) implements AgentHubWebhookTransport
        {
            /** @param list<array{method: string, origin: string, url: ?string}> $calls */
            public function __construct(private string $signingSecret, private array &$calls) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                $this->calls[] = ['method' => 'GET', 'origin' => $connection->origin, 'url' => null];

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => []], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->calls[] = ['method' => 'POST', 'origin' => $connection->origin, 'url' => $url];

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
                    'id' => '55555555-5555-4555-8555-555555555555',
                    'url' => 'http://agelto/api/agenthub/v1/webhook?connection=secondary',
                    'enabled' => true,
                    'signing_secret' => $this->signingSecret,
                ], JSON_THROW_ON_ERROR)));
            }
        };
    });

    foreach (['connection=other&connection=secondary', 'connection[]=secondary', 'connection=secondary%0A'] as $query) {
        $this->artisan('llm:agenthub:register-webhook', [
            '--connection' => 'secondary',
            '--url' => 'http://agelto/api/agenthub/v1/webhook?'.$query,
        ])->assertExitCode(2);
    }

    // Конфликтующий query-параметр connection=... в --url должен отклоняться до HTTP-вызовов.
    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'secondary',
        '--url' => 'http://agelto/api/agenthub/v1/webhook?connection=other',
    ])->assertExitCode(2);

    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'default',
        '--url' => 'http://agelto/api/agenthub/v1/webhook?connection=secondary',
    ])->assertExitCode(2);

    expect($calls)->toBe([]);

    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'secondary',
        '--url' => 'http://agelto/api/agenthub/v1/webhook',
    ])
        ->expectsOutputToContain('agenthub_secondary_webhook_secret')
        ->expectsOutputToContain('AGENTHUB_SECONDARY_WEBHOOK_SECRET='.$signingSecret)
        ->doesntExpectOutputToContain('AGENTHUB_WEBHOOK_SECRET')
        ->assertExitCode(0);

    expect($calls)->toBe([
        ['method' => 'GET', 'origin' => 'http://agenthub-secondary:8080', 'url' => null],
        ['method' => 'POST', 'origin' => 'http://agenthub-secondary:8080', 'url' => 'http://agelto/api/agenthub/v1/webhook?connection=secondary'],
    ]);
});

test('llm:agenthub:register-webhook передаёт канонический connection_id и отклоняет невалидное имя', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.alpha' => [
            'origin' => 'http://agenthub-alpha:8080',
            'credential_key' => 'agenthub_alpha',
            'webhook_secret_key' => 'agenthub_alpha_webhook_secret',
            'budget_account' => 'agenthub-alpha',
        ],
        'llm.credentials.agenthub_alpha' => 'token-alpha',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $registered = [];
    app()->bind(AgentHubWebhookTransport::class, static function () use (&$registered): AgentHubWebhookTransport {
        return new class($registered) implements AgentHubWebhookTransport
        {
            /** @param list<array{url: string, connection_id: string}> $registered */
            public function __construct(private array &$registered) {}

            public function listWebhooks(AgeltoAgentHubConnection $connection): Response
            {
                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => []], JSON_THROW_ON_ERROR)));
            }

            public function registerWebhook(AgeltoAgentHubConnection $connection, string $url, string $connectionId = 'default'): Response
            {
                $this->registered[] = ['url' => $url, 'connection_id' => $connectionId];

                return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
                    'id' => '66666666-6666-4666-8666-666666666666',
                    'url' => $url,
                    'connection_id' => $connectionId,
                    'enabled' => true,
                ], JSON_THROW_ON_ERROR)));
            }
        };
    });

    $this->artisan('llm:agenthub:register-webhook', ['--connection' => 'alpha,beta'])->assertExitCode(2);
    $this->artisan('llm:agenthub:register-webhook', ['--connection' => 'INVALID!'])->assertExitCode(2);
    $this->artisan('llm:agenthub:register-webhook', ['--connection' => 'alpha'])->assertExitCode(0);

    expect($registered)->toBe([
        ['url' => 'http://app:8080/api/agenthub/v1/webhook?connection=alpha', 'connection_id' => 'alpha'],
    ]);
});

test('AgentHubConnection безопасно откатывается к config при пустой группе настроек llm_routing', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.poll_interval_seconds' => 7,
        'llm.credentials.agenthub_default' => 'token-empty-settings',
    ]);

    DB::table('prc_settings')->where('group', 'llm_routing')->delete();
    app()->forgetInstance(LlmRoutingSettings::class);

    $connection = AgeltoAgentHubConnection::configured('default');
    expect($connection->webhooksEnabled)->toBeTrue()
        ->and($connection->pollInterval)->toBe(7);
});
