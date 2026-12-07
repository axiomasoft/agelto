<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Services\Procurement\Network\Contracts\SourceCatalogProvider;
use App\Services\Procurement\Network\SourceCatalogSync;

/** Initial machinery for standalone outbound operations and source catalog fixtures. */
final class NetworkFixtures implements SourceCatalogProvider
{
    public static function profile(): RequestProfile
    {
        return new RequestProfile('fixture.card', 5, 15, 30, 8_388_608, 25_165_824, 3, 3, 2, [200, 600], ResponseKind::Text, 'UTF-8', 1);
    }

    public function sourceTargets(): SourceTargetDefinitions
    {
        return self::catalog();
    }

    public static function catalog(string $code = 'fixture', ?OriginBudgetPolicy $budget = null, string $host = 'example.test'): SourceTargetDefinitions
    {
        return new SourceTargetDefinitions($code, [
            new SourceTargetDefinition('card', 'detail', CanonicalOrigin::fromUrl('https://'.strtoupper($host).'/card'), [self::profile()], $budget),
            new SourceTargetDefinition('status', 'status_refresh', CanonicalOrigin::fromUrl('https://'.$host.':443/status'), [self::profile()], $budget),
        ]);
    }

    public static function platform(string $code = 'fixture'): Platform
    {
        return Platform::factory()->create(['code' => $code]);
    }

    public static function open(OutboundOperationKind $kind = OutboundOperationKind::Standalone): OutboundOperationHandle
    {
        app(SourceCatalogSync::class)->sync(self::catalog());
        $token = LedgerFixtures::uuid();

        return app(OutboundOperationRepository::class)->open(
            LedgerFixtures::uuid(), $token, $kind,
            null, 'fixture.call', LedgerFixtures::hash('policy'), ['acquisition:platform:fixture'], 60, 120,
            probeToken: $kind === OutboundOperationKind::Probe ? $token : null,
        );
    }
}
