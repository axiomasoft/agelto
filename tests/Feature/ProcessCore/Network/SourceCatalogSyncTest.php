<?php

declare(strict_types=1);

use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkChangeStatus;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\SourceCatalogRegistry;
use App\Services\Procurement\Network\SourceCatalogSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ProcessCore\NetworkFixtureDefinition;
use Tests\Support\ProcessCore\NetworkFixtures;

beforeEach(function (): void {
    Http::preventStrayRequests();
    NetworkFixtures::platform();
});

test('повтор sync сохраняет origin aliases и policy version без нового audit', function (): void {
    $sync = app(SourceCatalogSync::class);
    $first = $sync->sync(NetworkFixtures::catalog());
    expect($first->targetsCreated)->toBe(2)
        ->and($first->budgetsCreated)->toBe(0)->and($first->healthRowsCreated)->toBe(0);
    $events = DB::table('prc_process_transitions')->count();
    $repeat = $sync->sync(NetworkFixtures::catalog());
    expect($repeat->changed())->toBeFalse()->and($repeat->driftedBudgets)->toBe([])
        ->and(DB::table('prc_process_transitions')->count())->toBe($events)
        ->and(DB::table('prc_source_targets')->pluck('policy_version')->all())->toBe([1, 1]);
    expect(fn () => new OriginBudgetPolicy(0, 1, 2))->toThrow(InvalidArgumentException::class);
    expect(DB::table('prc_process_transitions')->count())->toBe($events);
});

test('target key принадлежит platform а quota общему canonical origin', function (): void {
    $sync = app(SourceCatalogSync::class);
    $sync->sync(NetworkFixtures::catalog());
    NetworkFixtures::platform('other');
    $sync->sync(NetworkFixtures::catalog('other'));
    expect(DB::table('prc_source_targets')->where('target_key', 'card')->count())->toBe(2);
    expect(fn () => $sync->sync(NetworkFixtures::catalog('other', new OriginBudgetPolicy(16, 1, 2))))->toThrow(InvalidArgumentException::class, 'Conflicting origin');
    expect(DB::table('prc_source_targets')->pluck('policy_version')->all())->toBe([1, 1, 1, 1]);
});

test('retire сохраняет tombstone и explicit sync не оживляет target', function (): void {
    $sync = app(SourceCatalogSync::class);
    $sync->sync(NetworkFixtures::catalog());
    $id = new ProcessUuid((string) DB::table('prc_source_targets')->where('target_key', 'card')->sole()->id);
    expect($sync->retireTarget($id, 1, null, 'fixture retire')->status)->toBe(NetworkChangeStatus::Applied);
    $repeat = $sync->sync(NetworkFixtures::catalog());
    expect($repeat->retiredDeclared)->toBe(['card'])->and($repeat->changed())->toBeFalse()
        ->and(DB::table('prc_source_targets')->where('id', $id->value)->sole()->policy_version)->toBe(2)
        ->and(DB::table('prc_source_targets')->where('id', $id->value)->sole()->retired_at)->not->toBeNull();
    $sync->sync(new SourceTargetDefinitions('fixture', []));
    expect(DB::table('prc_source_targets')->whereNotNull('retired_at')->count())->toBe(2);
});

test('config-only registry и dependency resolution не делают DB или HTTP I/O', function (): void {
    config()->set('platforms.definitions', ['fixture' => NetworkFixtureDefinition::class]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $policy = app(OutboundPolicy::class);
    $registry = app(SourceCatalogRegistry::class);
    app(SourceCatalogSync::class);
    expect(array_keys($registry->catalogs()))->toBe(['fixture'])
        ->and($policy->statusHourlyCap($policy->originBudget))->toBe(270)
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    test()->artisan('platform:sync-catalog')->assertSuccessful();
    expect(DB::table('prc_source_targets')->count())->toBe(2);
    Http::assertNothingSent();
});

test('каталог ЕИС сохраняет общие и помаршрутные ограничения для всех запросов к источнику', function (): void {
    NetworkFixtures::platform('eis');
    app(SourceCatalogSync::class)->syncRegistered(['eis']);

    $policies = DB::table('prc_source_targets')->where('canonical_origin', 'https://zakupki.gov.ru:443')
        ->whereNull('retired_at')->pluck('endpoint_policy');
    expect($policies)->not->toBeEmpty();
    foreach ($policies as $encoded) {
        $policy = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
        expect($policy['origin_budget'])->toEqual(config('platforms.eis.budgets.origin_budget'))
            ->and($policy['route_origin_budget'])->toEqual(config('platforms.eis.budgets.route_origin_budget'))
            ->and($policy['egress_origin_budget'])->toEqual(config('platforms.eis.budgets.egress_origin_budget'));
    }
    Http::assertNothingSent();
});

test('platform:sync-catalog материализует pxm_targets, prc_proxyma_target_links, pxm_target_health, pxm_route_target_health и global:system', function (): void {
    NetworkFixtures::platform('eis');
    $routeId = ProcessUuid::random()->value;
    DB::table('pxm_routes')->insert([
        'id' => $routeId,
        'tenant_key' => 'system',
        'route_key' => 'sync-test-direct',
        'kind' => 'direct',
        'enabled' => true,
        'egress_key' => 'sync-test-direct-egress',
        'conservative_pool' => false,
        'shared_grant' => false,
        'revision' => 1,
    ]);

    app(SourceCatalogSync::class)->syncRegistered(['eis']);

    $sourceIds = DB::table('prc_source_targets')->whereNull('retired_at')->pluck('id')->all();
    expect($sourceIds)->not->toBeEmpty()
        ->and(DB::table('pxm_policy_heads')->where('tenant_key', 'system')->where('scope_key', 'global:system')->exists())->toBeTrue()
        ->and(DB::table('prc_proxyma_target_links')->whereIn('source_target_id', $sourceIds)->count())->toBe(count($sourceIds))
        ->and(DB::table('pxm_targets')->where('tenant_key', 'system')->whereIn('id', $sourceIds)->count())->toBe(count($sourceIds))
        ->and(DB::table('pxm_target_health')->where('tenant_key', 'system')->whereIn('target_id', $sourceIds)->count())->toBe(count($sourceIds))
        ->and(DB::table('pxm_route_target_health')->where('tenant_key', 'system')->where('route_id', $routeId)->whereIn('target_id', $sourceIds)->count())->toBe(count($sourceIds));

    // Повторный sync идемпотентен и не плодит дублей.
    app(SourceCatalogSync::class)->syncRegistered(['eis']);
    expect(DB::table('pxm_policy_heads')->where('tenant_key', 'system')->where('scope_key', 'global:system')->count())->toBe(1)
        ->and(DB::table('prc_proxyma_target_links')->whereIn('source_target_id', $sourceIds)->count())->toBe(count($sourceIds));
});

pest()->group('source-catalog-lifecycle');
