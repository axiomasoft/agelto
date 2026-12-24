<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Network\Control\CatalogSyncReport;
use App\Dto\Procurement\Network\Control\NetworkChangeResult;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\RequestProfileCode;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Repositories\Procurement\Network\SourceCatalogReadRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Services\Procurement\ControLlm\Providers\AgeltoProviderNetworkCatalog;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Catalog\SourceTargetProxymaSynchronizer;

/**
 * Explicit idempotent `platform:sync-catalog`: запускается ПОСЛЕ migrations
 * и ДО worker activation, никогда routine boot. Отдельные короткие tx без сети: control authority
 * (ensureScopes) → configured direct route → source catalog площадки. Override/retire —
 * audited operator mutations тех же authority rows с теми же lock tiers.
 */
final readonly class SourceCatalogSync
{
    public function __construct(
        private OutboundPolicy $policy,
        private SourceCatalogRegistry $registry,
        private SourceCatalogRepository $catalog,
        private ControlRepository $controls,
        private ProcessTransaction $transaction,
        private AgeltoProviderNetworkCatalog $providerFactory,
        private SourceTargetProxymaSynchronizer $proxyma,
        private SourceCatalogReadRepository $reads = new SourceCatalogReadRepository,
    ) {}

    /**
     * @param  list<string>|null  $platformCodes  null — все зарегистрированные catalogs
     * @return list<CatalogSyncReport>
     */
    public function syncRegistered(?array $platformCodes = null): array
    {
        $catalogs = $this->registry->catalogs();
        if ($platformCodes !== null) {
            $unknown = array_diff($platformCodes, array_keys($catalogs));
            if ($unknown !== []) {
                throw new \InvalidArgumentException('No source catalog registered for: '.implode(', ', $unknown));
            }
            $catalogs = array_intersect_key($catalogs, array_flip($platformCodes));
        }

        return array_values(array_map($this->sync(...), $catalogs));
    }

    public function sync(SourceTargetDefinitions $catalog): CatalogSyncReport
    {
        $platform = $this->reads->platform($catalog->platformCode)
            ?? throw new \InvalidArgumentException('Source catalog platform is not installed: '.$catalog->platformCode);
        $this->ensureBaseTopology(self::platformScopes($catalog->platformCode));
        [$eventId, $projectionId] = [ProcessUuid::random(), ProcessUuid::random()];

        $report = $this->transaction->run(fn (): CatalogSyncReport => $this->catalog->syncPlatform(
            $platform->int('id'), $catalog, $this->policy, $eventId, $projectionId,
        ));
        $this->proxyma->syncOwner($platform->int('id'), null);

        return $report;
    }

    public function syncProvider(ProviderTargetDefinitions $catalog): CatalogSyncReport
    {
        $this->ensureBaseTopology([
            ControlScopeKey::root(ScopeKind::System)->definition(),
            ControlScopeKey::monitoring()->definition(),
            ControlScopeKey::provider($catalog->providerKey->value)->definition(),
        ]);
        [$eventId, $projectionId] = [ProcessUuid::random(), ProcessUuid::random()];

        $report = $this->transaction->run(fn (): CatalogSyncReport => $this->catalog->syncProvider($catalog, $this->policy, $eventId, $projectionId));
        $this->proxyma->syncOwner(null, $catalog->providerKey->value);

        return $report;
    }

    /** @param list<ScopeDefinition> $scopes */
    private function ensureBaseTopology(array $scopes): void
    {
        $this->transaction->run(fn () => $this->controls->ensureScopes($scopes));

    }

    /**
     * @param  list<string>|null  $providerKeys
     * @return list<CatalogSyncReport>
     */
    public function syncProviders(?array $providerKeys = null): array
    {
        $catalogs = $this->registry->providers();
        if (is_string(config('services.telegram.bot_token')) && config('services.telegram.bot_token') !== '') {
            $catalogs[ProviderKey::TELEGRAM] = new ProviderTargetDefinitions(new ProviderKey(ProviderKey::TELEGRAM), [
                new SourceTargetDefinition('provider:telegram:notification', SourceCapability::Notification->value, CanonicalOrigin::fromUrl('https://api.telegram.org'), [
                    new RequestProfile(RequestProfileCode::NotificationTelegram->value, 5, 10, 10, 65_536, 196_608, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1),
                ]),
            ]);
        }
        foreach ($this->providerFactory->networkOrigins() as $key => $urls) {
            if (isset($catalogs[$key])) {
                throw new \InvalidArgumentException('Duplicate configured provider catalog: '.$key);
            }
            if ($key === ProviderKey::AGENTHUB) {
                $catalogs[$key] = AgentHubNetwork::targetDefinitions($this->providerFactory, $key, $urls);

                continue;
            }
            $catalogs[$key] = self::directApiTargets($key, $urls, app(AnalysisConfiguration::class)->connections);
        }
        if ($providerKeys !== null) {
            if (array_diff($providerKeys, array_keys($catalogs)) !== []) {
                throw new \InvalidArgumentException('Unknown provider catalog.');
            }
            $catalogs = array_intersect_key($catalogs, array_flip($providerKeys));
        }
        $reports = [];
        foreach ($catalogs as $catalog) {
            $reports[] = $this->syncProvider($catalog);
        }

        return $reports;
    }

    /**
     * @param  list<string>  $urls
     * @param  array<array-key, AnalysisProviderConnection>  $connections
     */
    public static function directApiTargets(string $provider, array $urls, array $connections): ProviderTargetDefinitions
    {
        $profiles = [];
        foreach ($urls as $url) {
            $profiles[CanonicalOrigin::fromUrl($url)->value()] = AnalysisProviderConnection::requestProfile();
        }
        foreach ($connections as $connection) {
            if ($connection->context->provider === $provider) {
                $profiles[CanonicalOrigin::fromUrl($connection->origin)->value()] = $connection->profile;
            }
        }
        $targets = [];
        foreach ($profiles as $url => $analysis) {
            $origin = CanonicalOrigin::fromUrl($url);
            $requestProfiles = [
                $analysis,
                new RequestProfile(RequestProfileCode::ProviderResponse->value, 5, 15, 90, 8_388_608, 25_165_824, 0, 3, 2, [200, 600], ResponseKind::Text, 'UTF-8', 1),
                new RequestProfile(RequestProfileCode::NetworkProbe->value, 5, 10, 20, 2_097_152, 6_291_456, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1),
            ];
            if (in_array($provider, [ProviderKey::OPENAI, ProviderKey::GEMINI], true)) {
                $requestProfiles[] = new RequestProfile(RequestProfileCode::ProviderBatch->value, 10, 120, 180, 52_428_800, 52_428_800, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
            }
            $targets[] = new SourceTargetDefinition('provider:'.$provider.':'.substr($origin->hash()->hex, 0, 16), SourceCapability::Provider->value, $origin, $requestProfiles, probeUrl: $url.'/');
        }

        return new ProviderTargetDefinitions(new ProviderKey($provider), $targets);
    }

    public function retireTarget(ProcessUuid $targetId, int $expectedVersion, ?int $actorId, string $reason): NetworkChangeResult
    {
        [$eventId, $projectionId] = [ProcessUuid::random(), ProcessUuid::random()];

        $result = $this->transaction->run(fn (): NetworkChangeResult => $this->catalog->retireTarget(
            $targetId, $expectedVersion, $actorId, $reason, $eventId, $projectionId,
        ));
        if ($result->status->value === 'applied') {
            $this->proxyma->retireSourceTarget($targetId);
        }

        return $result;
    }

    /**
     * Control authority площадки до первой работы: acquisition и documents purpose ветви.
     *
     * @return list<ScopeDefinition>
     */
    public static function platformScopes(string $platformCode): array
    {
        return [
            ControlScopeKey::root(ScopeKind::System)->definition(),
            ControlScopeKey::monitoring()->definition(),
            ControlScopeKey::root(ScopeKind::Acquisition)->definition(),
            ControlScopeKey::root(ScopeKind::Documents)->definition(),
            ControlScopeKey::platform(ScopeKind::Acquisition, $platformCode)->definition(),
            ControlScopeKey::platform(ScopeKind::Documents, $platformCode)->definition(),
        ];
    }
}
