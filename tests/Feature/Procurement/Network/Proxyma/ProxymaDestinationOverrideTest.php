<?php

declare(strict_types=1);

use App\Providers\ProxymaServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\DnsResolver;

test('ProxymaServiceProvider не кэширует деградированную DestinationPolicy при сбое DNS и логирует предупреждение', function (): void {
    $provider = new ProxymaServiceProvider(app());
    app()->register($provider, force: true);
    app()->forgetScopedInstances();

    $previousEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'local');

    try {
        config([
            'llm.agenthub.enabled' => true,
            'llm.agenthub.connections' => [
                'default' => ['origin' => 'http://agenthub-dns-fail.test:8080'],
            ],
        ]);

        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('inTransaction')->andReturn(false);
        $connection = new Connection($pdo);
        $scope = new ConnectionScope($connection, new DatabaseTransactionsManager);

        $failDns = true;
        $calls = 0;
        app()->instance(DnsResolver::class, new DnsResolver($scope, static function () use (&$failDns, &$calls): array {
            $calls++;
            if ($failDns) {
                throw new RuntimeException('DNS lookup failed');
            }

            return ['8.8.8.8'];
        }));

        // Подменяем DatabaseManager, чтобы transactionLevel() === 0 и мы реально пошли в DNS.
        $dbManager = Mockery::mock(DatabaseManager::class);
        $dbManager->shouldReceive('connection')->andReturn($connection);
        app()->instance(DatabaseManager::class, $dbManager);

        Log::spy();

        $first = app(DestinationPolicy::class);
        $failDns = false;
        // Деградированный результат НЕ закэшировался на scope — повторный resolve снова вызывает DNS и уже кэширует здоровый.
        $second = app(DestinationPolicy::class);
        $third = app(DestinationPolicy::class);

        expect($first)->toBeInstanceOf(DestinationPolicy::class)
            ->and($second)->not->toBe($first)
            ->and($third)->toBe($second)
            ->and($calls)->toBe(2);

        Log::shouldHaveReceived('channel')->with('network')->atLeast()->once();
    } finally {
        app()->detectEnvironment(static fn (): string => $previousEnv);
        app()->forgetScopedInstances();
    }
});

test('ProxymaServiceProvider не кэширует деградированную DestinationPolicy при QueryException из agentHubTargets', function (): void {
    $provider = new ProxymaServiceProvider(app());
    app()->register($provider, force: true);
    app()->forgetScopedInstances();

    $previousEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'local');

    try {
        config([
            'llm.agenthub.enabled' => true,
            'llm.agenthub.connections' => [
                'default' => ['origin' => 'http://127.0.0.1:8080'],
            ],
        ]);

        $targetId = Uuid::random()->value;
        $shouldFailDb = true;

        $failingConnection = new class(Mockery::mock(PDO::class)) extends Connection
        {
            public bool $failTargets = true;

            public string $fakeTargetId = '';

            public function table($table, $as = null): Builder
            {
                if ($this->failTargets) {
                    throw new QueryException('pgsql', 'select', [], new PDOException('connection refused'));
                }

                $builder = Mockery::mock(Builder::class);
                $builder->shouldReceive('join')->andReturnSelf();
                $builder->shouldReceive('where')->andReturnSelf();
                $builder->shouldReceive('whereNull')->andReturnSelf();
                $builder->shouldReceive('pluck')->andReturn(collect([$this->fakeTargetId]));

                return $builder;
            }
        };
        $failingConnection->fakeTargetId = $targetId;

        $dbManager = Mockery::mock(DatabaseManager::class);
        $dbManager->shouldReceive('connection')->andReturn($failingConnection);
        app()->instance(DatabaseManager::class, $dbManager);

        $scopePdo = Mockery::mock(PDO::class);
        $scopePdo->shouldReceive('inTransaction')->andReturn(false);
        $scope = new ConnectionScope(new Connection($scopePdo), new DatabaseTransactionsManager);
        app()->instance(DnsResolver::class, new DnsResolver($scope, static fn (): array => ['127.0.0.1']));

        $first = app(DestinationPolicy::class);
        $failingConnection->failTargets = false;
        $second = app(DestinationPolicy::class);
        $third = app(DestinationPolicy::class);

        $target = new Target(new Uuid($targetId), new TenantKey('system'), 'agenthub', CanonicalOrigin::of('http', '127.0.0.1', 8080), 'provider', 1);
        $context = (new ReflectionClass(ExecutionContext::class))->newInstanceWithoutConstructor();

        expect(fn () => $first->resolve(new SafeUrl('http://127.0.0.1:8080/'), $context, 100, $target))
            ->toThrow(InvalidArgumentException::class);

        expect($second->resolve(new SafeUrl('http://127.0.0.1:8080/'), $context, 100, $target)->address)
            ->toBe('127.0.0.1')
            ->and($third)->toBe($second);
    } finally {
        app()->detectEnvironment(static fn (): string => $previousEnv);
        app()->forgetScopedInstances();
        DB::purge();
    }
});
