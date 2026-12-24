<?php

declare(strict_types=1);

use App\Dto\Procurement\Platform\Capabilities\DownloadSettingsFields;
use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Capabilities\UnsupportedCapability;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\EndpointCatalog;
use App\Dto\Procurement\Platform\Definition\EndpointDefinition;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinitions;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Platform\Diagnostics\DiagnosticChecks;
use App\Dto\Procurement\Platform\Identity\AdapterVersion;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\DownloadTransportMode;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Services\Procurement\Document\CatalogDocumentAccess;
use App\Services\Procurement\Document\Download\DownloadContext;
use App\Services\Procurement\Document\RuntimeDownloadHandler;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Contracts\Config\Repository;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\CallerFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

final readonly class SecondDownloadPlatform implements PlatformDefinitionProvider
{
    public function __construct(private Repository $config) {}

    public function definition(): PlatformDefinition
    {
        $code = $this->config->get('second.code', 'second');
        $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
        $endpoint = new EndpointDefinition('document', 'card', $this->config->get('second.url', 'https://second.test/file'), $profile);
        $pending = new UnsupportedCapability('Download fixture.');

        return new PlatformDefinition(
            code: new PlatformCode($code),
            version: new AdapterVersion('1'),
            registries: new RegistryDefinitions([new RegistryDefinition('main', new SourceIdentifierType('opaque:notice'))]),
            endpoints: new EndpointCatalog([$endpoint]),
            listing: $pending,
            detail: $pending,
            status: $pending,
            documents: new SupportedDocumentAccessCapability(CatalogDocumentAccess::class, ['document'], $this->config->get('second.fields')),
            checks: new DiagnosticChecks([]),
            sourceTargets: new SourceTargetDefinitions($code, [
                new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl($endpoint->url), [$profile]),
            ]),
            partitioning: $pending,
            stageRouteProfiles: ['download' => $this->config->get('second.profile', 'other-download')],
        );
    }
}

test('маршрут и режим загрузки принадлежат одной площадке', function (): void {
    config(['platforms.definitions.second' => SecondDownloadPlatform::class]);
    $registry = new PlatformRegistry(config());
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->eis_download_transport_mode = 'browser_only';
    $settings->eis_download_route_profile = '  first-download  ';
    $settings->eis_http_failures_before_browser_fallback = 7;
    $settings->eis_anubis_immediate_browser_fallback = false;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    $first = $registry->get(new PlatformCode('eis'));
    $second = $registry->get(new PlatformCode('second'));
    expect(DownloadContext::acquisitionSettings($first))->toBe([
        'transportMode' => DownloadTransportMode::BrowserOnly,
        'maxHttpFailures' => 7,
        'challengeImmediate' => false,
        'routeProfileKey' => 'first-download',
    ])->and(DownloadContext::acquisitionSettings($second))->toBe([
        'transportMode' => DownloadTransportMode::HttpOnly,
        'maxHttpFailures' => 3,
        'challengeImmediate' => true,
        'routeProfileKey' => 'other-download',
    ]);
    $settings->eis_download_route_profile = ' ';
    expect(DownloadContext::acquisitionSettings($first)['routeProfileKey'])->toBe('eis-download');
});

test('объявление чужих настроек загрузки запрещено до выдачи работ', function (): void {
    config(['platforms.definitions.second' => SecondDownloadPlatform::class, 'second.fields' => new DownloadSettingsFields('eis_download_transport_mode', 'eis_download_route_profile', 'eis_http_failures_before_browser_fallback', 'eis_anubis_immediate_browser_fallback')]);
    expect(fn () => new PlatformRegistry(config()))->toThrow(InvalidPlatformDefinition::class, 'second.documents.settingsFields');
});

test('вторая площадка загружает по HTTP при браузерном режиме ЕИС', function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $wire = new WireFixture;
    try {
        $fixture = new DownloadFixtures($wire);
        CallerFixtures::healthReady();
        [$input, , $execution] = $fixture->running();
        $wire->respond('/document', "%PDF-1.4\nfixture\n%%EOF", headers: ['Content-Type' => 'application/pdf']);
        $code = $fixture->network->code;
        config([
            'platforms.definitions.'.$code => SecondDownloadPlatform::class,
            'second.code' => $code,
            'second.url' => $wire->url('/document')->reveal(),
            'second.profile' => config('outbound.routing.default_profile'),
        ]);
        $settings = app(DocumentAcquisitionSettings::class);
        $settings->eis_download_transport_mode = 'browser_only';
        app()->instance(DocumentAcquisitionSettings::class, $settings);
        $handler = app()->makeWith(RuntimeDownloadHandler::class, ['platforms' => new PlatformRegistry(config()), 'urls' => $wire->policy()]);
        $result = $handler->execute($input, $execution);
        expect($result)->toBeInstanceOf(StageSucceeded::class)
            ->and($wire->receipts())->toHaveCount(1)
            ->and($execution->lease()->checkpoint?->stageProgress?->desktopTaskId)->toBeNull();
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});
