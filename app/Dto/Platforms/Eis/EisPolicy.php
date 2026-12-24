<?php

declare(strict_types=1);

namespace App\Dto\Platforms\Eis;

use App\Dto\Procurement\Platform\Definition\EndpointCatalog;
use App\Dto\Procurement\Platform\Definition\EndpointDefinition;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Enums\Platforms\Eis\DetailSourceMode;
use App\Enums\Platforms\Eis\EndpointKey;
use App\Enums\Platforms\Eis\ListingSourceMode;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;

/** Config boundary only. Origin rate/retry execution and TLS remain owned by Network. */
final readonly class EisPolicy
{
    public int $blockSize;

    public DateTimeZone $sourceTimezone;

    public EndpointCatalog $endpoints;

    public EisListingPolicy $listing;

    public string $documentAccessResolver;

    public string $referenceEndpoint;

    public string $referenceRoot;

    public int $referenceRootLevel;

    public int $referenceMaxRequests;

    /** @var list<string> */
    public array $documentHosts;

    public ?OriginBudgetPolicy $originBudget;

    public ?OriginBudgetPolicy $routeOriginBudget;

    public ?OriginBudgetPolicy $egressOriginBudget;

    /** @var array<string, string> */
    public array $stageRouteProfiles;

    public string $listingTransport;

    public string $listingDesktopRouteProfile;

    public int $listingDesktopPollDeferSeconds;

    public int $listingDesktopMaxAttempts;

    public bool $listingDesktopAllowDirect;

    public string $detailTransport;

    public string $detailDesktopRouteProfile;

    public string $statusDesktopRouteProfile;

    public int $detailDesktopPollDeferSeconds;

    public int $detailDesktopMaxAttempts;

    public bool $detailDesktopAllowDirect;

    public string $listingSourceMode;

    public string $detailSourceMode;

    public int $varnishEmptyRetrySeconds;

    public function __construct(Repository $config)
    {
        $root = $config->get('platforms.eis');
        $this->keys(
            $root,
            ['block_size', 'source_timezone', 'endpoints', 'listing_bounds', 'document_access_resolver', 'okpd2', 'documents_allowed_hosts'],
            'platforms.eis',
            ['budgets', 'stage_route_profiles', 'readiness', 'listing_transport', 'listing_desktop', 'detail_transport', 'detail_desktop', 'listing_source_mode', 'detail_source_mode', 'varnish_empty_retry_seconds'],
        );
        $reference = $root['okpd2'];
        $this->keys($reference, ['children_endpoint', 'root_external_id', 'root_level', 'max_requests'], 'platforms.eis.okpd2');
        foreach (['children_endpoint', 'root_external_id'] as $key) {
            if (! is_string($reference[$key]) || $reference[$key] === '') {
                throw new InvalidPlatformDefinition('platforms.eis.okpd2.'.$key.': expected nonempty string.');
            }
        }
        foreach (['root_level', 'max_requests'] as $key) {
            if (! is_int($reference[$key]) || $reference[$key] < 1) {
                throw new InvalidPlatformDefinition('platforms.eis.okpd2.'.$key.': expected positive integer.');
            }
        }
        $this->referenceEndpoint = $reference['children_endpoint'];
        $this->referenceRoot = $reference['root_external_id'];
        $this->referenceRootLevel = $reference['root_level'];
        $this->referenceMaxRequests = $reference['max_requests'];
        $hosts = $root['documents_allowed_hosts'];
        if (! is_array($hosts) || ! array_is_list($hosts) || $hosts === []) {
            throw new InvalidPlatformDefinition('platforms.eis.documents_allowed_hosts: expected nonempty list.');
        }
        foreach ($hosts as $host) {
            if (! is_string($host) || $host === '') {
                throw new InvalidPlatformDefinition('platforms.eis.documents_allowed_hosts: expected nonempty host string.');
            }
        }
        $this->documentHosts = $hosts;
        $resolver = $root['document_access_resolver'];
        if (! is_string($resolver) || $resolver === '') {
            throw new InvalidPlatformDefinition('platforms.eis.document_access_resolver: implementation class required.');
        }
        $this->documentAccessResolver = $resolver;
        $bounds = $root['listing_bounds'];
        $this->keys($bounds, ['max_blocks', 'min_interval_cents', 'max_depth', 'max_partitions', 'parser_seconds'], 'platforms.eis.listing_bounds');
        foreach ($bounds as $key => $value) {
            if (! is_int($value)) {
                throw new InvalidPlatformDefinition('platforms.eis.listing_bounds.'.$key.': expected integer.');
            }
        }
        try {
            $this->listing = new EisListingPolicy($bounds['max_blocks'], $bounds['min_interval_cents'],
                $bounds['max_depth'], $bounds['max_partitions'], $bounds['parser_seconds']);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_bounds: invalid bounds.', previous: $exception);
        }
        $size = $root['block_size'];
        if (! is_int($size) || $size < 1 || $size > 1000) {
            throw new InvalidPlatformDefinition('platforms.eis.block_size: expected integer 1..1000.');
        }
        $this->blockSize = $size;
        $timezone = $root['source_timezone'];
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidPlatformDefinition('platforms.eis.source_timezone: invalid timezone.');
        }
        $this->sourceTimezone = new DateTimeZone($timezone);
        $endpoints = $root['endpoints'];
        $this->keys($endpoints, [EndpointKey::Listing->value, EndpointKey::Card->value, EndpointKey::Document->value, EndpointKey::Diagnostic->value], 'platforms.eis.endpoints');
        $catalog = [];
        foreach ($endpoints as $code => $data) {
            $path = 'platforms.eis.endpoints.'.$code;
            $this->keys($data, ['target', 'url', 'profile'], $path);
            if (! is_string($data['target']) || ! is_string($data['url']) || ! is_array($data['profile'])) {
                throw new InvalidPlatformDefinition($path.': invalid target, URL or profile.');
            }
            try {
                $profile = RequestProfile::fromArray($data['profile']);
                $catalog[] = new EndpointDefinition($code, $data['target'], $data['url'], $profile);
            } catch (\InvalidArgumentException $exception) {
                throw new InvalidPlatformDefinition($path.'.profile: '.$exception->getMessage(), previous: $exception);
            }
        }
        $this->endpoints = new EndpointCatalog($catalog);
        $budgets = $root['budgets'] ?? null;
        if ($budgets !== null) {
            $this->keys($budgets, [], 'platforms.eis.budgets', ['origin_budget', 'route_origin_budget', 'egress_origin_budget']);
            $this->originBudget = isset($budgets['origin_budget']) ? $this->budget($budgets['origin_budget'], 'platforms.eis.budgets.origin_budget') : null;
            $this->routeOriginBudget = isset($budgets['route_origin_budget']) ? $this->budget($budgets['route_origin_budget'], 'platforms.eis.budgets.route_origin_budget') : null;
            $this->egressOriginBudget = isset($budgets['egress_origin_budget']) ? $this->budget($budgets['egress_origin_budget'], 'platforms.eis.budgets.egress_origin_budget') : null;
        } else {
            $this->originBudget = null;
            $this->routeOriginBudget = null;
            $this->egressOriginBudget = null;
        }
        $stageProfiles = $root['stage_route_profiles'] ?? [];
        if (! is_array($stageProfiles) || array_diff(array_keys($stageProfiles), [StageCode::Listing->value, StageCode::Detail->value, StageCode::StatusRefresh->value, StageCode::Download->value]) !== []) {
            throw new InvalidPlatformDefinition('platforms.eis.stage_route_profiles: expected map of listing/detail/status_refresh/download.');
        }
        $resolvedProfiles = [];
        foreach ($stageProfiles as $stage => $profileKey) {
            if (! is_string($stage) || ! is_string($profileKey) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $profileKey) !== 1) {
                throw new InvalidPlatformDefinition('platforms.eis.stage_route_profiles.'.$stage.': expected valid route profile key.');
            }
            $resolvedProfiles[$stage] = $profileKey;
        }
        $this->stageRouteProfiles = $resolvedProfiles;

        $listingTransport = $root['listing_transport'] ?? SourceTransport::Http->value;
        if (! is_string($listingTransport) || SourceTransport::tryFrom($listingTransport) === null) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_transport: expected http or desktop_browser.');
        }
        $this->listingTransport = $listingTransport;

        $desktop = $root['listing_desktop'] ?? [];
        if (! is_array($desktop)) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_desktop: expected array.');
        }
        $this->keys($desktop, [], 'platforms.eis.listing_desktop', ['route_profile', 'poll_defer_seconds', 'max_attempts', 'allow_direct']);
        $desktopRouteProfile = $desktop['route_profile'] ?? null;
        if ($desktopRouteProfile === null || $desktopRouteProfile === '') {
            $desktopRouteProfile = $this->stageRouteProfiles[StageCode::Listing->value] ?? 'eis-listing';
        }
        if (! is_string($desktopRouteProfile) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $desktopRouteProfile) !== 1) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_desktop.route_profile: expected valid route profile key.');
        }
        $this->listingDesktopRouteProfile = $desktopRouteProfile;

        $pollDeferSeconds = $desktop['poll_defer_seconds'] ?? 30;
        if (! is_int($pollDeferSeconds) || $pollDeferSeconds < 5 || $pollDeferSeconds > 300) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_desktop.poll_defer_seconds: expected integer 5..300.');
        }
        $this->listingDesktopPollDeferSeconds = $pollDeferSeconds;

        $desktopMaxAttempts = $desktop['max_attempts'] ?? 3;
        if (! is_int($desktopMaxAttempts) || $desktopMaxAttempts < 1 || $desktopMaxAttempts > 10) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_desktop.max_attempts: expected integer 1..10.');
        }
        $this->listingDesktopMaxAttempts = $desktopMaxAttempts;

        $allowDirect = $desktop['allow_direct'] ?? false;
        if (! is_bool($allowDirect)) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_desktop.allow_direct: expected boolean.');
        }
        $this->listingDesktopAllowDirect = $allowDirect;

        $detailTransport = $root['detail_transport'] ?? SourceTransport::Http->value;
        if (! is_string($detailTransport) || SourceTransport::tryFrom($detailTransport) === null) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_transport: expected http or desktop_browser.');
        }
        $this->detailTransport = $detailTransport;

        $detailDesktop = $root['detail_desktop'] ?? [];
        if (! is_array($detailDesktop)) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_desktop: expected array.');
        }
        $this->keys($detailDesktop, [], 'platforms.eis.detail_desktop', ['route_profile', 'poll_defer_seconds', 'max_attempts', 'allow_direct']);
        $detailRouteProfile = $detailDesktop['route_profile'] ?? null;
        if ($detailRouteProfile === null || $detailRouteProfile === '') {
            $detailRouteProfile = $desktop['route_profile'] ?? null;
        }
        if ($detailRouteProfile === null || $detailRouteProfile === '') {
            $detailRouteProfile = $this->stageRouteProfiles[StageCode::Detail->value] ?? 'eis-detail';
        }
        if (! is_string($detailRouteProfile) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $detailRouteProfile) !== 1) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_desktop.route_profile: expected valid route profile key.');
        }
        $this->detailDesktopRouteProfile = $detailRouteProfile;
        $statusRoute = $this->stageRouteProfiles[StageCode::StatusRefresh->value] ?? null;
        $this->statusDesktopRouteProfile = $statusRoute !== null && $statusRoute !== ($this->stageRouteProfiles[StageCode::Detail->value] ?? null)
            ? $statusRoute
            : $detailRouteProfile;

        $detailPollDeferSeconds = $detailDesktop['poll_defer_seconds'] ?? $this->listingDesktopPollDeferSeconds;
        if (! is_int($detailPollDeferSeconds) || $detailPollDeferSeconds < 5 || $detailPollDeferSeconds > 300) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_desktop.poll_defer_seconds: expected integer 5..300.');
        }
        $this->detailDesktopPollDeferSeconds = $detailPollDeferSeconds;

        $detailMaxAttempts = $detailDesktop['max_attempts'] ?? $this->listingDesktopMaxAttempts;
        if (! is_int($detailMaxAttempts) || $detailMaxAttempts < 1 || $detailMaxAttempts > 10) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_desktop.max_attempts: expected integer 1..10.');
        }
        $this->detailDesktopMaxAttempts = $detailMaxAttempts;

        $detailAllowDirect = $detailDesktop['allow_direct'] ?? $this->listingDesktopAllowDirect;
        if (! is_bool($detailAllowDirect)) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_desktop.allow_direct: expected boolean.');
        }
        $this->detailDesktopAllowDirect = $detailAllowDirect;

        $listingSourceMode = $root['listing_source_mode'] ?? ListingSourceMode::Csv->value;
        if (! is_string($listingSourceMode) || ListingSourceMode::tryFrom($listingSourceMode) === null) {
            throw new InvalidPlatformDefinition('platforms.eis.listing_source_mode: expected csv or rss.');
        }
        $this->listingSourceMode = $listingSourceMode;

        $detailSourceMode = $root['detail_source_mode'] ?? DetailSourceMode::Html->value;
        if (! is_string($detailSourceMode) || DetailSourceMode::tryFrom($detailSourceMode) === null) {
            throw new InvalidPlatformDefinition('platforms.eis.detail_source_mode: expected html, xml_with_html_fallback or xml.');
        }
        $this->detailSourceMode = $detailSourceMode;

        $varnishRetry = $root['varnish_empty_retry_seconds'] ?? 4;
        if (! is_int($varnishRetry) || $varnishRetry < 1 || $varnishRetry > 60) {
            throw new InvalidPlatformDefinition('platforms.eis.varnish_empty_retry_seconds: expected integer 1..60.');
        }
        $this->varnishEmptyRetrySeconds = $varnishRetry;
    }

    private function budget(mixed $value, string $path): OriginBudgetPolicy
    {
        $this->keys($value, ['rate_per_minute', 'burst', 'max_inflight'], $path);
        foreach (['rate_per_minute', 'burst', 'max_inflight'] as $field) {
            if (! is_int($value[$field]) || $value[$field] < 1) {
                throw new InvalidPlatformDefinition($path.'.'.$field.': expected positive integer.');
            }
        }
        try {
            return new OriginBudgetPolicy($value['rate_per_minute'], $value['burst'], $value['max_inflight']);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidPlatformDefinition($path.': '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $optional
     *
     * @phpstan-assert array<string, mixed> $value
     */
    private function keys(mixed $value, array $keys, string $path, array $optional = []): void
    {
        if (! is_array($value)
            || array_diff($keys, array_keys($value)) !== []
            || array_diff(array_keys($value), [...$keys, ...$optional]) !== []) {
            throw new InvalidPlatformDefinition($path.': expected exactly '.implode(', ', $keys).'.');
        }
    }
}
