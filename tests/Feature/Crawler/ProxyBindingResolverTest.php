<?php

declare(strict_types=1);

use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Services\Procurement\Proxy\ProxyBindingResolver;
use Database\Factories\Platforms\Eis\EisCrawlerFactory;
use Illuminate\Support\Facades\DB;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\StandaloneBusinessNetwork;

beforeEach(fn () => StandaloneBusinessNetwork::install(fakeResponses: false));

test('резолвер профиля возвращает только явно привязанные узлы', function (): void {
    $bound = StandaloneBusinessNetwork::proxy();
    StandaloneBusinessNetwork::proxy();
    $profileId = StandaloneBusinessNetwork::profile([$bound]);
    $crawler = EisCrawlerFactory::new()->create(['route_profile_id' => $profileId]);
    $policy = app(ProxyBindingResolver::class)->forCrawler($crawler);
    expect(array_keys($policy->bindings))->toBe([$bound])->and($policy->profileId->value)->toBe($crawler->route_profile_id);
});

test('резолвер стадии объединяет только наборы активных proxy-профилей реестра закупки', function (): void {
    $registry = Registry::factory()->eis()->create();
    $procurement = Procurement::factory()->for($registry)->create();
    $first = StandaloneBusinessNetwork::proxy();
    $second = StandaloneBusinessNetwork::proxy();
    $sharedProfile = StandaloneBusinessNetwork::profile([$first, $second]);
    $crawler = EisCrawlerFactory::new()->for($registry)->create(['route_profile_id' => $sharedProfile]);
    EisCrawlerFactory::new()->for($registry)->create(['route_profile_id' => $crawler->route_profile_id]);
    EisCrawlerFactory::new()->for($registry)->create(['route_profile_id' => StandaloneBusinessNetwork::profile([StandaloneBusinessNetwork::proxy()]), 'is_active' => false]);
    $otherRegistry = Registry::factory()->create();
    Crawler::withoutEvents(fn () => EisCrawlerFactory::new()->for($otherRegistry)->create(['route_profile_id' => StandaloneBusinessNetwork::profile([StandaloneBusinessNetwork::proxy()])]));
    $policy = app(ProxyBindingResolver::class)->forProcurement($procurement->id);
    // Exact shared canonical profile replaces implicit unions, so revocation remains fenced.
    expect(array_keys($policy->bindings))->toEqualCanonicalizing([$first, $second])
        ->and($policy->profileId->value)->toBe($crawler->route_profile_id);
});

test('резолвер стадии выбирает default без profile и direct только при явном opt-out всех профилей', function (): void {
    $registry = Registry::factory()->eis()->create();
    $procurement = Procurement::factory()->for($registry)->create();
    $crawler = EisCrawlerFactory::new()->for($registry)->create();
    $default = app(ProxyBindingResolver::class)->forProcurement($procurement->id);
    $tables = PackageSchema::tables();
    $profile = DB::table($tables['route_profiles'])->where('profile_key', 'default')->sole();
    $directRouteId = DB::table($tables['routes'])->where('kind', 'direct')->sole()->id;
    expect($default->profileId->value)->toBe($profile->id)
        ->and(array_keys($default->bindings))->toBe([$directRouteId]);
    $explicitProfileId = StandaloneBusinessNetwork::profile([ProxymaCallerFixtures::DIRECT_ROUTE_ID], 'explicit-direct');
    $crawler->update(['route_profile_id' => $explicitProfileId]);
    $direct = app(ProxyBindingResolver::class)->forProcurement($procurement->id);
    expect($direct->profileId->value)->toBe($explicitProfileId)
        ->and(array_keys($direct->bindings))->toBe([$directRouteId]);
});

test('разные активные профили закупки дают явный configuration hold без расширения маршрутов', function (): void {
    $registry = Registry::factory()->eis()->create();
    $procurement = Procurement::factory()->for($registry)->create();
    EisCrawlerFactory::new()->for($registry)->create(['route_profile_id' => StandaloneBusinessNetwork::profile([StandaloneBusinessNetwork::proxy()])]);
    EisCrawlerFactory::new()->for($registry)->create(['route_profile_id' => StandaloneBusinessNetwork::profile([StandaloneBusinessNetwork::proxy()])]);
    expect(fn () => app(ProxyBindingResolver::class)->forProcurement($procurement->id))
        ->toThrow(OutboundUnavailable::class, 'configuration_hold');
});
