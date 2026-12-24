<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Network\AdapterValidation\AdapterContractRef;
use App\Dto\Procurement\Platform\Capabilities\DownloadSettingsFields;
use App\Dto\Procurement\Platform\Capabilities\SupportedDetailCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingPartitioningCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedStatusCapability;
use App\Dto\Procurement\Platform\Definition\AcquisitionProfileDescriptor;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\ExtensionDescriptor;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinitions;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Platform\Diagnostics\DiagnosticChecks;
use App\Dto\Procurement\Platform\Identity\AdapterVersion;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Enums\Platforms\Eis\EndpointKey;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\SourceCapability;
use App\Filament\Platforms\Eis\EisUiExtension;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use Illuminate\Contracts\Config\Repository;

final readonly class EisDefinition implements PlatformDefinitionProvider
{
    public const string CODE = 'eis';

    public const string REGISTRY_44 = 'registry:44fz';

    public EisPolicy $policy;

    private SourceTargetDefinitions $targets;

    public function __construct(Repository $config)
    {
        $this->policy = new EisPolicy($config);
        $targets = [];
        foreach ($this->policy->endpoints->endpoints as $endpoint) {
            $capability = match ($endpoint->code) {
                EndpointKey::Card->value => SourceCapability::Detail->value,
                EndpointKey::Document->value => SourceCapability::Download->value,
                default => $endpoint->code,
            };
            $targets[$endpoint->targetKey] = new SourceTargetDefinition($endpoint->targetKey, $capability,
                CanonicalOrigin::fromUrl($endpoint->url), [$endpoint->profile],
                originBudget: $this->policy->originBudget,
                adapterContract: in_array($capability, [SourceCapability::Listing->value, SourceCapability::Detail->value], true)
                    ? new AdapterContractRef(self::CODE, $capability, '1', '1') : null,
                routeOriginBudget: $this->policy->routeOriginBudget,
                egressOriginBudget: $this->policy->egressOriginBudget);
        }
        $referenceUrl = $this->policy->referenceEndpoint;
        $hosts = $this->policy->documentHosts;
        $targets['okpd2'] = new SourceTargetDefinition('okpd2', SourceCapability::ReferenceSync->value, CanonicalOrigin::fromUrl($referenceUrl), [
            new RequestProfile('eis.reference', 5, 10, 20, 2_097_152, 6_291_456, 3, 2, 2, [200], ResponseKind::Text, 'UTF-8', 1),
        ], originBudget: $this->policy->originBudget, routeOriginBudget: $this->policy->routeOriginBudget, egressOriginBudget: $this->policy->egressOriginBudget);
        foreach ($hosts as $host) {
            $origin = CanonicalOrigin::of('https', $host);
            $key = 'document.'.substr($origin->hash()->hex, 0, 16);
            $targets[$key] ??= new SourceTargetDefinition($key, SourceCapability::Download->value, $origin, [$this->policy->endpoints->get(EndpointKey::Document->value)->profile],
                originBudget: $this->policy->originBudget, routeOriginBudget: $this->policy->routeOriginBudget, egressOriginBudget: $this->policy->egressOriginBudget);
        }
        $crlUrls = $config->get('platforms.eis.readiness.crl_urls', []);
        if (is_array($crlUrls)) {
            foreach ($crlUrls as $crlUrl) {
                if (! is_string($crlUrl) || $crlUrl === '') {
                    continue;
                }
                $origin = CanonicalOrigin::fromUrl($crlUrl);
                $key = 'crl.'.substr($origin->hash()->hex, 0, 16);
                $targets[$key] ??= new SourceTargetDefinition($key, SourceCapability::Diagnostic->value, $origin, [$this->policy->endpoints->get(EndpointKey::Diagnostic->value)->profile],
                    originBudget: $this->policy->originBudget, routeOriginBudget: $this->policy->routeOriginBudget, egressOriginBudget: $this->policy->egressOriginBudget);
            }
        }
        $this->targets = new SourceTargetDefinitions(self::CODE, array_values($targets));
    }

    public function definition(): PlatformDefinition
    {

        return new PlatformDefinition(
            code: new PlatformCode(self::CODE),
            version: new AdapterVersion('1'),
            registries: new RegistryDefinitions([new RegistryDefinition('fz44', new SourceIdentifierType(self::REGISTRY_44))]),
            endpoints: $this->policy->endpoints,
            listing: new SupportedListingCapability(EisListingSource::class, [EndpointKey::Listing->value]),
            detail: new SupportedDetailCapability(EisDetailSource::class, [EndpointKey::Card->value]),
            status: new SupportedStatusCapability(EisDetailSource::class, [EndpointKey::Card->value]),
            documents: new SupportedDocumentAccessCapability($this->policy->documentAccessResolver, [EndpointKey::Document->value], new DownloadSettingsFields(
                mode: 'eis_download_transport_mode',
                route: 'eis_download_route_profile',
                maxFailures: 'eis_http_failures_before_browser_fallback',
                immediateFallback: 'eis_anubis_immediate_browser_fallback',
            )),
            checks: new DiagnosticChecks(['listing_filter' => Diagnostics\ListingFilterCheck::class]),
            sourceTargets: $this->targets,
            partitioning: new SupportedListingPartitioningCapability(EisListingPartitioner::class, [EndpointKey::Listing->value]),
            extension: new ExtensionDescriptor(EisDetailExtension::class,
                EisExtensionPersister::class, new AdapterVersion('1'), new AdapterVersion('1')),
            uiExtension: EisUiExtension::class,
            acquisitionProfile: new AcquisitionProfileDescriptor(
                EisSearchFilter::class, Listing\EisProfilePreparer::class, 'ОКПД2.'),
            stageRouteProfiles: $this->policy->stageRouteProfiles,
            documentRefererResolver: Card\EisCardCatalog::class,
            challengeDetector: Validators\EisChallengeDetector::class,
        );
    }
}
