<?php

declare(strict_types=1);

use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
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
        expect($policy['origin_budget'])->toEqual(['rate_per_minute' => 6, 'burst' => 1, 'max_inflight' => 1])
            ->and($policy['route_origin_budget'])->toEqual(['rate_per_minute' => 2, 'burst' => 1, 'max_inflight' => 1])
            ->and($policy['egress_origin_budget'])->toEqual(['rate_per_minute' => 2, 'burst' => 1, 'max_inflight' => 1]);
    }
    Http::assertNothingSent();
});

pest()->group('source-catalog-lifecycle');
