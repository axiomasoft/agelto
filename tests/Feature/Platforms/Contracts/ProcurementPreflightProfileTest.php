<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Acquisition\Listing\ListingPlan;
use App\Dto\Procurement\Acquisition\Listing\ListingTask;
use App\Dto\Procurement\Acquisition\Listing\ListingWindow;
use App\Dto\Procurement\Acquisition\Listing\PartitionResult;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingPartitioningCapability;
use App\Dto\Procurement\Platform\Definition\AcquisitionProfileDescriptor;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Services\Procurement\Acquisition\Contracts\AcquisitionProfilePreparer;
use App\Services\Procurement\Platform\Contracts\ListingFilter;
use App\Services\Procurement\Platform\Contracts\ListingFilterCodec;
use App\Services\Procurement\Platform\Contracts\ListingPartitioner;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Data;
use Tests\Support\Platforms\JsonProcurement\JsonProcurementDefinition;

require_once __DIR__.'/../../../../scripts/ops/ProcurementPreflightProfile.php';

final class PreflightTestFilter extends Data {}

final class PreflightTestAdapter implements AcquisitionProfilePreparer, ListingFilterCodec, ListingPartitioner, PlatformDefinitionProvider
{
    public function definition(): PlatformDefinition
    {
        $base = (new JsonProcurementDefinition)->definition();

        return new PlatformDefinition($base->code, $base->version, $base->registries, $base->endpoints,
            $base->listing, $base->detail, $base->status, $base->documents, $base->checks, $base->sourceTargets,
            new SupportedListingPartitioningCapability(self::class, ['detail']),
            acquisitionProfile: new AcquisitionProfileDescriptor(PreflightTestFilter::class, self::class, 'JSON'));
    }

    public function prepare(Crawler $profile, AcquisitionKind $kind, ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $through = null): AcquisitionLaunch
    {
        $settings = new AcquisitionConfiguration($profile->profile_version,
            new ProcessUuid('6341780d-d1f2-4cc4-856a-6deaa49db570'), 1, $kind, $from, $through, $from, $through);
        $filter = new CursorEnvelope('json', 1, '{}');
        $window = new ListingWindow($filter, $from->format('Y-m-d'), $through->format('Y-m-d'), $through->format(DATE_ATOM));

        return new AcquisitionLaunch($profile->id, $profile->profile_version, $profile->registry->platform_id,
            $profile->registry_id, $profile->registry->code, $kind, '1', $filter,
            ContentHash::of('access'), ContentHash::of('stream'), new ListingPlan([$window]), $settings->encode());
    }

    public function recoveryPlan(ListingTask $task): ListingPlan
    {
        throw new LogicException('No recovery in preview.');
    }

    public function split(CursorEnvelope $cursor, int $allocatedPartitions): PartitionResult
    {
        throw new LogicException('No split in preview.');
    }

    public function restoreFilter(CursorEnvelope $snapshot): ListingFilter
    {
        throw new LogicException('No fetch in preview.');
    }
}

test('старый вызов и явный пресет фиксируют одинаковую проверку ЕИС', function (): void {
    $legacy = ProcurementPreflightProfile::parse(['--annual', '--collection']);
    $preset = ProcurementPreflightProfile::parse(['--annual', '--collection', '--preset=eis-2025', '--platform=eis',
        '--profile=1', '--kind=archive', '--from=2025-01-01', '--to=2025-12-31', '--expect-profile-version=1', '--browsehub-acks=7']);
    expect($legacy)->toEqual($preset)
        ->and($legacy->preset)->toBe('eis-2025')
        ->and(ProcurementPreflightProfile::checks($legacy->platform))->toBeInstanceOf(Closure::class)
        ->and($legacy->paused)->toBeFalse();
});

test('некорректная или противоречивая команда отклонена до обращения к БД', function (string $arguments): void {
    expect(fn () => ProcurementPreflightProfile::parse(explode(' ', $arguments)))->toThrow(InvalidArgumentException::class);
})->with(['--profile=1 --preset=unknown', '--platform=json', '--profile=1 --profile=2', '--profile=0', '--profile=1 --from=2024-01-01',
    '--profile=1 --from=2025-02-29 --to=2025-03-01', '--profile=1 --from=2026-01-02 --to=2026-01-01',
    '--profile=2 --preset=eis-2025', '--profile=1 --preset=eis-2025 --browsehub-acks=2', '--profile=1 --browsehub-acks=0',
    '--profile=1 --preset=eis-2025 --platform=json', '--profile=1 --preset=eis-2025 --expect-profile-version=2']);

test('профиль второго адаптера с тем же кодом реестра получает собственный план без выделения работ', function (): void {
    config(['platforms.definitions.json' => PreflightTestAdapter::class]);
    app()->forgetInstance(PlatformRegistry::class);
    $platform = Platform::factory()->create(['code' => 'json']);
    $registry = Registry::factory()->for($platform)->create(['code' => 'fz44']);
    $profile = Crawler::factory()->for($registry)->create(['listing_kind' => AcquisitionKind::Archive]);
    $before = DB::table('prc_process_runs')->count();
    $args = ['--profile='.$profile->id, '--from=2024-02-28', '--to=2024-03-01', '--expect-profile-version=1'];
    $request = ProcurementPreflightProfile::parse([...$args, '--platform=json', '--collection', '--operator=2', '--paused']);
    [, $definition, $launch] = $request->prepare();
    expect($request->preset)->toBeNull()
        ->and(ProcurementPreflightProfile::checks($definition->code->value))->toBeNull()
        ->and($request->operator)->toBe('2')
        ->and($request->paused)->toBeTrue()
        ->and($request->browsehubAcks)->toBeNull()
        ->and($request->supports($definition))->toBeTrue()
        ->and($definition->code->value)->toBe('json')
        ->and($launch->platformId)->toBe($platform->id)
        ->and($launch->plan->windows)->toHaveCount(1)
        ->and($launch->plan->windows[0]->end)->toBe('2024-03-01')
        ->and(ProcurementPreflightProfile::parse($args)->supports($definition))->toBeFalse()
        ->and(fn () => ProcurementPreflightProfile::stagePool($definition, $launch, StageCode::Listing))->toThrow(DomainException::class)
        ->and(fn () => ProcurementPreflightProfile::parse([...$args, '--platform=eis'])->prepare())->toThrow(DomainException::class)
        ->and(fn () => ProcurementPreflightProfile::parse([...$args, '--kind=fresh'])->prepare())->toThrow(DomainException::class);
    $profile->save();
    expect(fn () => $request->prepare())->toThrow(DomainException::class)
        ->and(DB::table('prc_process_runs')->count())->toBe($before);
});
