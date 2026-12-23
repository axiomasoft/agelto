<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Platform\Capabilities\SupportedDetailCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingPartitioningCapability;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Crawler\ProfileBindingRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Acquisition\Listing\AcquisitionProfiles;
use App\Services\Procurement\Parsing\ParsingRuleSetResolver;
use App\Services\Procurement\Platform\Contracts\DetailPartsSource;
use App\Services\Procurement\Platform\Contracts\ListingFilterCodec;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use Illuminate\Support\Facades\DB;

/** CLI-only request. Prepare through the same adapter as process:run --preview, without allocation. */
final readonly class ProcurementPreflightProfile
{
    private function __construct(
        public bool $annual,
        public bool $collection,
        public int $profileId,
        public ?string $platform,
        public ?int $version,
        public ?AcquisitionKind $kind,
        public ?DateTimeImmutable $from,
        public ?DateTimeImmutable $to,
        public ?int $browsehubAcks,
        public ?string $preset,
        public bool $paused,
        public ?string $operator,
    ) {}

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $options = [];
        foreach ($arguments as $arg) {
            if (! preg_match('/^--(?:(annual|collection|paused)|(profile|platform|kind|expect-profile-version|from|to|browsehub-acks|preset|operator)=(.+))$/D', $arg, $match)) {
                throw new InvalidArgumentException('Invalid option.');
            }
            $key = $match[1] ?: $match[2];
            if (isset($options[$key])) {
                throw new InvalidArgumentException('Duplicate option.');
            }
            $options[$key] = $match[3] ?? true;
        }
        $legacy = array_diff_key($options, ['annual' => true, 'collection' => true, 'paused' => true, 'operator' => true]) === [];
        if (! $legacy && ! isset($options['profile'])) {
            throw new InvalidArgumentException('An explicit selection requires a profile ID.');
        }
        foreach (['profile', 'expect-profile-version', 'browsehub-acks'] as $key) {
            if (isset($options[$key]) && (! preg_match('/^[1-9][0-9]*$/D', $options[$key]) || (string) (int) $options[$key] !== $options[$key])) {
                throw new InvalidArgumentException('Expected a positive integer.');
            }
        }
        if (isset($options['operator']) && trim($options['operator']) === '') {
            throw new InvalidArgumentException('An operator is required.');
        }
        $registry = require __DIR__.'/platforms/preflight.php';
        $preset = $legacy ? $registry['legacy'] : ($options['preset'] ?? null);
        if ($preset !== null) {
            $defaults = $registry['presets'][$preset] ?? throw new InvalidArgumentException('Unknown preset.');
            if (! isset($registry['checks'][$defaults['platform']]) || array_diff_assoc(array_intersect_key($options, $defaults), $defaults)) {
                throw new InvalidArgumentException('Unregistered or conflicting preset parameters.');
            }
            $options += $defaults;
        }
        $date = static function (string $value): DateTimeImmutable {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (! $date || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException('Invalid date.');
            }

            return $date;
        };
        if (isset($options['from']) !== isset($options['to']) || (($options['from'] ?? '') > ($options['to'] ?? ''))) {
            throw new InvalidArgumentException('Expected an ordered date pair.');
        }

        return new self(isset($options['annual']), isset($options['collection']), (int) $options['profile'],
            isset($options['platform']) ? (new PlatformCode($options['platform']))->value : null,
            isset($options['expect-profile-version']) ? (int) $options['expect-profile-version'] : null,
            isset($options['kind']) ? AcquisitionKind::from($options['kind']) : null,
            isset($options['from']) ? $date($options['from']) : null, isset($options['to']) ? $date($options['to']) : null,
            isset($options['browsehub-acks']) ? (int) $options['browsehub-acks'] : null, $preset,
            isset($options['paused']), isset($options['operator']) ? trim($options['operator']) : null);
    }

    /** @return null|Closure(Closure, self, Crawler, AcquisitionLaunch, array<string, string>): array{browsehub: bool, stations: ?int} */
    public static function checks(string $platform): ?Closure
    {
        $registry = require __DIR__.'/platforms/preflight.php';
        $file = $registry['checks'][$platform] ?? null;

        if ($file === null) {
            return null;
        }
        $checks = require $file;

        return $checks instanceof Closure ? $checks : throw new LogicException('Invalid platform checks.');

    }

    /** @return array{Crawler,PlatformDefinition,AcquisitionLaunch} */
    public function prepare(): array
    {
        $profile = app(ProfileBindingRepository::class)->requireProfile((string) $this->profileId);
        $registry = $profile->registry;
        $platform = $registry?->platform;
        if (! $platform?->is_active || ! $platform->is_public || ! $profile->is_active
            || ($this->platform !== null && $platform->code !== $this->platform)
            || ($this->version !== null && $profile->profile_version !== $this->version)
            || ($this->kind !== null && $profile->listing_kind !== $this->kind)) {
            throw new DomainException('Inactive or mismatched profile.');
        }
        $definition = app(PlatformRegistry::class)->get(new PlatformCode($platform->code));
        $launch = app(AcquisitionProfiles::class)->prepare($profile, $profile->listing_kind, $this->from, $this->to);
        $settings = AcquisitionConfiguration::decode($launch->configuration);
        $windows = $launch->plan->windows;
        $last = $launch->plan->continuation ?? ($windows[array_key_last($windows)] ?? null);
        if ($launch->profileId !== $profile->id || $launch->profileVersion !== $profile->profile_version
            || $launch->kind !== $profile->listing_kind || $launch->adapterVersion !== $definition->version->value
            || $launch->registryId !== $registry->id || $launch->registry !== $registry->code
            || $launch->platformId !== $platform->id || $settings->kind !== $launch->kind
            || $settings->profileVersion !== $launch->profileVersion || $windows === []
            || ($this->from !== null && ($windows[0]->start !== $this->from->format('Y-m-d') || $last?->end !== $this->to->format('Y-m-d')))) {
            throw new DomainException('Prepared plan does not cover the selected profile or dates.');
        }

        return [$profile, $definition, $launch];
    }

    public function supports(PlatformDefinition $definition): bool
    {
        return $definition->listing instanceof SupportedListingCapability
            && $definition->partitioning instanceof SupportedListingPartitioningCapability
            && is_a($definition->partitioning->implementation, ListingFilterCodec::class, true)
            && $definition->detail instanceof SupportedDetailCapability
            && is_a($definition->detail->implementation, DetailPartsSource::class, true)
            && ($this->collection || $definition->documents instanceof SupportedDocumentAccessCapability);
    }

    /** Match AcquisitionHandler's immutable route mapping and stage fallback. */
    public static function stagePool(PlatformDefinition $definition, AcquisitionLaunch $launch, StageCode $stage): string
    {
        $settings = AcquisitionConfiguration::decode($launch->configuration);
        $bound = app(BindingAdapter::class)->snapshotProfile($settings, $stage);
        $resolver = app(ProfileResolver::class);
        $key = $definition->stageRouteProfileKey($stage);
        $route = ! $settings->hasStageRouteProfile($stage) && $key !== null
            ? $resolver->snapshot(key: $key) : $resolver->snapshot($settings->routeProfileIdForStage($stage));
        if (! $route || $bound['profile_version'] !== $settings->routePolicyVersionForStage($stage)
            || ! DB::table('pxm_route_profile_members as m')->join('pxm_routes as r', 'r.id', '=', 'm.route_id')
                ->where('m.profile_id', $route->string('id'))->where('m.tenant_key', 'system')
                ->where('r.tenant_key', 'system')->where('r.enabled', true)->whereNull('r.retired_at')->exists()) {
            throw new DomainException('Missing, changed or empty route pool.');
        }
        $capability = $stage === StageCode::Listing ? $definition->listing : $definition->detail;
        if (! $capability instanceof SupportedListingCapability && ! $capability instanceof SupportedDetailCapability) {
            throw new DomainException('Unsupported acquisition stage.');
        }
        $endpoint = $definition->endpoints->get($capability->endpoints[0]);
        $contract = $definition->sourceTargets->targets[$endpoint->targetKey]->adapterContract;
        if (! $contract || ! app(SourceCatalogRepository::class)->findActiveAdapterTarget(
            $launch->platformId, $endpoint->targetKey, $contract)) {
            throw new DomainException('Missing active adapter target.');
        }
        app(ParsingRuleSetResolver::class)->resolveForPlatformId($launch->platformId, $definition->code->value, $stage, $launch->registry);

        return $route->string('profile_key');
    }
}
