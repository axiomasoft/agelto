<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore\Http;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Network\StandaloneOutboundClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;

final class CallerFixtures
{
    public static function platform(WireFixture $wire): Registry
    {
        config(['crawler.eis.csv_endpoint' => $wire->url('/csv')->reveal(),
            'platforms.eis.endpoints.listing.url' => $wire->url('/csv')->reveal(),
            'platforms.eis.endpoints.card.url' => $wire->url('/card')->reveal(),
            'platforms.eis.endpoints.document.url' => $wire->url('/')->reveal(),
            'platforms.eis.endpoints.document.target' => 'document.'.substr($wire->url('/')->origin->hash()->hex, 0, 16),
            'platforms.eis.okpd2.children_endpoint' => $wire->url('/children')->reveal(),
            'documents.allowed_hosts' => ['fixture.test'],
            'platforms.eis.documents_allowed_hosts' => ['fixture.test'],
            'outbound.http.tls_bundles' => ['fixture.test' => $wire->root.'/cert.pem']]);
        $client = app()->makeWith(StandaloneOutboundClient::class, ['urls' => $wire->policy()]);
        app()->instance(StandaloneOutbound::class, $client);
        app()->instance(StandaloneOutboundClient::class, $client);
        $platform = Platform::query()->firstOrCreate(['code' => 'eis'], ['name' => 'ЕИС', 'base_url' => $wire->url('/')->reveal(), 'is_active' => true]);
        $registry = Registry::query()->firstOrCreate(['platform_id' => $platform->id, 'code' => 'fz44'], ['name' => '44-ФЗ', 'settings' => []]);
        app(SourceCatalogSync::class)->syncRegistered(['eis']);
        ProxymaCallerFixtures::install($wire);

        return $registry;
    }

    public static function healthReady(): void
    {
        $tables = PackageSchema::tables();
        if (! Schema::hasTable($tables['route_health'])) {
            return;
        }
        foreach (['route_health', 'route_target_health', 'profile_health', 'target_health'] as $name) {
            DB::table($tables[$name])->update($name === 'target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed']);
        }
        DB::table($tables['budgets'])->update(['emission_interval_us' => 100_000]);
    }

    public static function provider(WireFixture $wire): void
    {
        $client = app()->makeWith(StandaloneOutboundClient::class, ['urls' => $wire->policy()]);
        app()->instance(StandaloneOutbound::class, $client);
        app()->instance(StandaloneOutboundClient::class, $client);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('wire'), [
            new SourceTargetDefinition('provider:wire:api', 'provider', $wire->url('/')->origin, [TransportFixtures::profile()]),
        ]));
        ProxymaCallerFixtures::install($wire);
    }

    public static function assertAccounting(WireFixture $wire, int $sends, string $caller): void
    {
        $tables = PackageSchema::tables();
        expect($wire->receipts())->toHaveCount($sends)
            ->and(DB::table('prc_outbound_operations')->where('caller_code', $caller)->where('state', 'closed')->count())->toBe($sends)
            ->and(DB::table($tables['permits'])->count())->toBe($sends)
            ->and(DB::table($tables['attempts'])->whereNotNull('finished_at')->count())->toBe($sends)
            ->and(Schema::hasTable('prc_fetches'))->toBeFalse();
    }
}
