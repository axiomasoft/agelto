<?php

declare(strict_types=1);

use App\Enums\Llm\AsyncOperationStatus;
use App\Models\Llm\Provider;
use App\Repositories\Llm\Async\AsyncOperationRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Settings\LlmRoutingSettings;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    Http::fake([
        'http://agenthub:8080/v1/webhooks' => Http::sequence()
            ->push(['data' => []], 200)
            ->push([
                'id' => $endpointId,
                'url' => 'http://app:8080/api/agenthub/v1/webhook',
                'enabled' => true,
                'signing_secret' => $signingSecret,
            ], 201),
    ]);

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
        ->and(json_encode($config, JSON_THROW_ON_ERROR))->not->toContain($signingSecret);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://agenthub:8080/v1/webhooks'
        && $request->data()['url'] === 'http://app:8080/api/agenthub/v1/webhook'
        && $request->hasHeader('Authorization', 'Bearer client-token-123'));
});

test('llm:agenthub:register-webhook идемпотентен при уже зарегистрированном URL', function (): void {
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
    Http::fake([
        'http://agenthub:8080/v1/webhooks' => Http::response([
            'data' => [
                [
                    'id' => $existingId,
                    'url' => 'http://agelto-app:8080/api/agenthub/v1/webhook',
                    'enabled' => true,
                    'created_at' => '2026-12-08T00:00:00Z',
                ],
            ],
        ], 200),
    ]);

    $this->artisan('llm:agenthub:register-webhook', [
        '--url' => 'http://agelto-app:8080/api/agenthub/v1/webhook/',
    ])
        ->expectsOutputToContain($existingId)
        ->assertExitCode(0);

    Http::assertSentCount(1);
    $provider = Provider::query()->where('code', 'agenthub')->sole();
    expect($provider->connection_config->get('webhook_endpoint_id'))->toBe($existingId);
});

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

    Http::fake([
        'http://agenthub-primary:8080/v1/webhooks' => Http::sequence()
            ->push(['data' => []], 200)
            ->push([
                'id' => '11111111-1111-4111-8111-111111111111',
                'url' => 'http://nginx/api/agenthub/v1/webhook',
                'enabled' => true,
            ], 201),
        'http://agenthub-secondary:8080/v1/webhooks' => Http::sequence()
            ->push(['data' => []], 200)
            ->push([
                'id' => '22222222-2222-4222-8222-222222222222',
                'url' => 'http://nginx/api/agenthub/v1/webhook?connection=secondary',
                'enabled' => true,
            ], 201),
    ]);

    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(0);
    $this->artisan('llm:agenthub:register-webhook', ['--connection' => 'secondary'])->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://agenthub-primary:8080/v1/webhooks'
        && $request->data()['url'] === 'http://nginx/api/agenthub/v1/webhook');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://agenthub-secondary:8080/v1/webhooks'
        && $request->data()['url'] === 'http://nginx/api/agenthub/v1/webhook?connection=secondary');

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

    Http::fake(function (Request $request) use ($secondPdo, $lockKey, &$endpoints, &$lockHeldDuringList, &$lockHeldDuringCreate) {
        $stmt = $secondPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
        $stmt->execute([$lockKey]);
        $acquiredByCompetitor = (bool) $stmt->fetchColumn();
        if ($acquiredByCompetitor) {
            $unlock = $secondPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
            $unlock->execute([$lockKey]);
        }

        if ($request->method() === 'GET') {
            $lockHeldDuringList = ! $acquiredByCompetitor;

            return Http::response(['data' => $endpoints], 200);
        }

        $lockHeldDuringCreate = ! $acquiredByCompetitor;
        $created = [
            'id' => 'cccccccc-dddd-4eee-8fff-333333333333',
            'url' => $request->data()['url'],
            'enabled' => true,
            'signing_secret' => 'secret-once',
        ];
        $endpoints[] = $created;

        return Http::response($created, 201);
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

    $withWebhooks = AgentHubConnection::configured('default');
    expect($withWebhooks->webhooksEnabled)->toBeTrue()
        ->and($withWebhooks->pollInterval)->toBe(45);

    $settings->agenthub_webhooks_enabled = false;
    $settings->agenthub_poll_interval_seconds = 45;
    $settings->save();

    $withoutWebhooksDefault = AgentHubConnection::configured('default');
    expect($withoutWebhooksDefault->webhooksEnabled)->toBeFalse()
        ->and($withoutWebhooksDefault->pollInterval)->toBe(5);

    $settings->agenthub_poll_interval_seconds = 3;
    $settings->save();

    $withoutWebhooksCustom = AgentHubConnection::configured('default');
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
    Http::fake([
        'http://agenthub-secondary:8080/v1/webhooks' => Http::sequence()
            ->push(['data' => []], 200)
            ->push([
                'id' => '55555555-5555-4555-8555-555555555555',
                'url' => 'http://agelto/api/agenthub/v1/webhook?connection=secondary',
                'enabled' => true,
                'signing_secret' => $signingSecret,
            ], 201),
    ]);

    // Конфликтующий query-параметр connection=... в --url должен отклоняться до HTTP-вызовов.
    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'secondary',
        '--url' => 'http://agelto/api/agenthub/v1/webhook?connection=other',
    ])->assertExitCode(2);

    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'default',
        '--url' => 'http://agelto/api/agenthub/v1/webhook?connection=secondary',
    ])->assertExitCode(2);

    Http::assertNothingSent();

    $this->artisan('llm:agenthub:register-webhook', [
        '--connection' => 'secondary',
        '--url' => 'http://agelto/api/agenthub/v1/webhook',
    ])
        ->expectsOutputToContain('agenthub_secondary_webhook_secret')
        ->expectsOutputToContain('AGENTHUB_SECONDARY_WEBHOOK_SECRET='.$signingSecret)
        ->doesntExpectOutputToContain('AGENTHUB_WEBHOOK_SECRET')
        ->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://agenthub-secondary:8080/v1/webhooks'
        && $request->data()['url'] === 'http://agelto/api/agenthub/v1/webhook?connection=secondary');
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

    $connection = AgentHubConnection::configured('default');
    expect($connection->webhooksEnabled)->toBeTrue()
        ->and($connection->pollInterval)->toBe(7);
});
