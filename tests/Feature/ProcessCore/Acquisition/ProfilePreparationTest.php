<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Platform\Definition\AcquisitionProfileDescriptor;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Crawler\ListingSortField;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Services\Platforms\Eis\EisListingPartitioner;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Platforms\Eis\Listing\EisProfilePreparer;
use App\Services\Procurement\Platform\PlatformRegistry;
use Database\Factories\Platforms\Eis\EisCrawlerFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\Platforms\Contract\RecordingOutbound;

test('registered profile preparation pins scope price sort route and bounded archive continuation', function (): void {
    $route = ListingStoreRepository::id('profile-route')->value;
    DB::table('pxm_route_profiles')->insert(['id' => $route, 'tenant_key' => 'system', 'profile_key' => 'profile-test', 'strategy_key' => 'uniform_random', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $profile = EisCrawlerFactory::new()->create(['route_profile_id' => $route, 'filter' => new EisSearchFilter(
        stageCompleted: true, priceFrom: 12, priceTo: 750, searchString: 'ремонт', morphology: true,
        okpd2Codes: ['43'], sortField: ListingSortField::Published)]);
    Okpd2Node::factory()->create(['platform_id' => $profile->registry->platform_id, 'code' => '43', 'external_id' => '123']);
    $descriptor = app(PlatformRegistry::class)->get(new PlatformCode('eis'))->acquisitionProfile;
    expect($descriptor)->toBeInstanceOf(AcquisitionProfileDescriptor::class);
    $launch = app($descriptor->preparerClass)->prepare($profile, AcquisitionKind::Archive,
        new DateTimeImmutable('2024-01-01'), new DateTimeImmutable('2025-03-01'));
    $cursor = EisListingCursor::decode($launch->plan->windows[0]->cursor);
    $filter = (new EisListingPartitioner)->restoreFilter($launch->filter);
    expect($launch->plan->windows)->toHaveCount(400)->and($launch->plan->continuation)->not->toBeNull()
        ->and($cursor->lowCents)->toBe(1200)->and($cursor->highCents)->toBe(75000)
        ->and($filter->okpd2Ids)->toBe(['123'])->and($filter->stages)->toBe(['pc'])
        ->and($filter->morphology)->toBeTrue()->and($filter->sortBy)->toBe('PUBLISH_DATE')
        ->and(json_decode($launch->configuration->json, true)['route_profile_id'])->toBe($route);
    $source = new EisListingSource(new EisPolicy(config()),
        new RecordingOutbound, ListingStoreRepository::id('preview-target'));
    $request = new ListingRequest('fz44', $filter, $launch->plan->windows[0]->cursor);
    parse_str((string) parse_url($source->plan($request)->url->reveal(), PHP_URL_QUERY), $query);
    expect($query)->toMatchArray(['okpd2Ids' => '123', 'okpd2IdsWithNested' => 'on',
        'registryNumberCsv' => 'on', 'publishDateCsv' => 'on', 'lastDateChangeCsv' => 'on']);
    $version = $launch->profileVersion;
    $profile->update(['name' => 'Updated profile']);
    expect((int) $profile->getAttribute('profile_version'))->toBe($version + 1);
});

test('unresolved reference and absent archive range cannot silently widen a profile', function (): void {
    $profile = EisCrawlerFactory::new()->create();
    $descriptor = app(PlatformRegistry::class)->get(new PlatformCode('eis'))->acquisitionProfile;
    $preparer = app($descriptor->preparerClass);
    expect(fn () => $preparer->prepare($profile, AcquisitionKind::Fresh))
        ->toThrow(InvalidArgumentException::class, 'unresolved');
    Okpd2Node::factory()->create(['platform_id' => $profile->registry->platform_id, 'code' => '43', 'external_id' => '123']);
    expect(fn () => $preparer->prepare($profile, AcquisitionKind::Archive))
        ->toThrow(InvalidArgumentException::class, 'start date');
});

test('profile descriptor rejects an implementation outside its typed contract', function (): void {
    expect(fn () => new AcquisitionProfileDescriptor(EisSearchFilter::class, stdClass::class, 'scope'))
        ->toThrow(InvalidPlatformDefinition::class);
})->group('platform-definition-boot');

pest()->group('acquisition-operations');

test('тридцать дней RSS не создают архивный повтор, CSV возвращается к исходной границе', function (): void {
    $route = ListingStoreRepository::id('rss-route')->value;
    DB::table('pxm_route_profiles')->insert(['id' => $route, 'tenant_key' => 'system', 'profile_key' => 'rss-test', 'strategy_key' => 'uniform_random', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $profile = EisCrawlerFactory::new()->create([
        'route_profile_id' => $route,
        'created_at' => '2025-01-01 10:00:00',
        'filter' => new EisSearchFilter(okpd2Codes: ['43'], searchString: null),
    ]);
    Okpd2Node::factory()->create(['platform_id' => $profile->registry->platform_id, 'code' => '43', 'external_id' => '123']);
    $through = new DateTimeImmutable('2025-01-30T12:00:00+03:00');
    config()->set('platforms.eis.listing_source_mode', 'rss');
    $rss = app()->makeWith(EisProfilePreparer::class, ['policy' => new EisPolicy(config())]);
    $launch = $rss->prepare($profile, AcquisitionKind::Fresh, through: $through);
    expect($rss->canVerifyCoverage())->toBeFalse()
        ->and(array_column($launch->plan->windows, 'start'))->toBe(['2025-01-28', '2025-01-29', '2025-01-30']);

    config()->set('platforms.eis.listing_source_mode', 'csv');
    $csv = app()->makeWith(EisProfilePreparer::class, ['policy' => new EisPolicy(config())]);
    $full = $csv->prepare($profile, AcquisitionKind::Fresh, through: $through);
    expect($csv->canVerifyCoverage())->toBeTrue()
        ->and($full->streamKey)->toEqual($launch->streamKey)
        ->and($full->plan->windows)->toHaveCount(30);
});
