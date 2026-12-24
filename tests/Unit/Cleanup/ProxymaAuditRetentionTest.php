<?php

declare(strict_types=1);

use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use App\Services\Procurement\Proxyma\Panel\AgeltoAuthorizer;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Configuration\MaintenanceOptions;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantContext;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Audit\CatalogAudit;
use Proxyma\Infrastructure\Database\DatabaseCatalogQueries;

test('config/proxyma.php отключает read-аудит и выставляет prune_max_limit в 1000', function (): void {
    $options = app(ProxymaOptions::class);

    expect($options->audit->recordReads)->toBeFalse()
        ->and($options->maintenance->batchSize)->toBe(32)
        ->and($options->maintenance->retentionSeconds)->toBe(2_592_000)
        ->and($options->maintenance->pruneMaxLimit)->toBe(MaintenanceOptions::MAX_PRUNE_LIMIT)
        ->and($options->maintenance->pruneMaxLimit)->toBe(1000);
});

test('контейнер передаёт record_reads=false в DatabaseCatalogQueries и read/readBatch не пишут в pxm_audit_events, а mutation сохраняет аудит и receipt', function (): void {
    $recordReads = app(ProxymaOptions::class)->audit->recordReads;
    $queries = app(CatalogQueries::class);
    expect($queries)->toBeInstanceOf(DatabaseCatalogQueries::class)
        ->and((new ReflectionProperty($queries, 'recordReadAudit'))->getValue($queries))->toBeFalse();

    $inserts = [];
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('table')->andReturnUsing(static function (string $table) use (&$inserts): Builder {
        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('insert')->andReturnUsing(static function (array $values) use (&$inserts, $table): bool {
            $inserts[] = ['table' => $table, 'values' => $values];

            return true;
        });

        return $builder;
    });

    $tenant = TenantKey::system();
    $context = new TenantContext($tenant, new ActorRef('worker', 'audit-retention-test'));
    $targetId = Uuid::random();

    $audit = new CatalogAudit($connection, $recordReads);
    $audit->read('targets', $targetId, 'catalog.target.read', $context, 1);
    $audit->readBatch([
        ['table' => 'targets', 'id' => $targetId, 'ability' => 'catalog.target.read', 'context' => $context, 'revision' => 1],
    ]);

    expect($inserts)->toBe([]);

    $actor = new CatalogMutationActor(
        actorId: new ActorRef('admin', 'audit-retention-test'),
        reason: 'verify-mutation-audit',
        expectedRevision: 1,
        idempotencyKey: Uuid::random()->value,
    );
    $previous = (object) [
        'id' => $targetId->value,
        'tenant_key' => $tenant->value,
        'target_key' => 'eis.gov.ru',
        'canonical_origin' => 'https://zakupki.gov.ru:443',
        'destination_policy_key' => 'public',
        'revision' => 1,
        'retired_at' => null,
    ];
    $updated = (object) array_merge((array) $previous, ['revision' => 2]);

    $audit->mutation(
        'targets',
        $tenant,
        $targetId,
        'catalog.target.update',
        $actor,
        hash('sha256', 'mutation-test'),
        $previous,
        $updated,
        ['destination_policy_key'],
    );

    expect(array_column($inserts, 'table'))->toBe([
        'pxm_audit_events',
        'pxm_catalog_command_receipts',
    ])
        ->and($inserts[0]['values']['ability'])->toBe('catalog.target.update')
        ->and($inserts[0]['values']['revision'])->toBe(2)
        ->and($inserts[1]['values']['audit_event_id'])->toBe($inserts[0]['values']['id']);
});

test('RetentionPruner из контейнера принимает prune_max_limit до 1000 и отклоняет 1001', function (): void {
    $pruner = app(RetentionPruner::class);
    $maxLimit = (new ReflectionProperty($pruner, 'maxLimit'))->getValue($pruner);

    expect($maxLimit)->toBe(1000)
        ->and(fn () => $pruner->prune(TenantKey::system(), limit: 1001))
        ->toThrow(InvalidArgumentException::class, '1..1000');
});

test('доступ к секрету и отказ другой организации оставляют след без значения и обычных чтений', function (): void {
    $observed = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$observed): void {
        if ($event->message === 'proxyma.access') {
            $observed[] = $event->context;
        }
    });

    $maintenance = app(ProxymaMaintenanceContext::class);
    $authorizer = app(AgeltoAuthorizer::class);
    $resource = Uuid::random();
    $maintenance->run(ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ, function () use ($maintenance, $authorizer, $resource): void {
        $actor = $maintenance->context()->actor;
        $authorizer->authorize($actor, TenantKey::system(), 'catalog.profile.select', $resource);
        $authorizer->authorize($actor, TenantKey::system(), 'catalog.credential.resolve', $resource);
        expect(fn () => $authorizer->authorize($actor, new TenantKey('other-tenant'), 'catalog.credential.resolve', $resource))
            ->toThrow(AuthorizationDenied::class);
    });

    expect(array_column($observed, 'allowed'))->toBe([true, false])
        ->and(array_column($observed, 'resource_id'))->toBe([$resource->value, $resource->value])
        ->and(json_encode($observed))->not->toContain('proxyma-maintenance', 'other-tenant')
        ->and($maintenance->context())->toBeNull();
});
