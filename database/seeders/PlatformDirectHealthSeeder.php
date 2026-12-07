<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Proxyma\NetworkAuthority;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\BindingCommands;
use Proxyma\Contracts\CatalogCommands;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SettingChange;
use Proxyma\Domain\Policy\SettingPatch;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Ramsey\Uuid\Uuid as NamedUuid;

final class PlatformDirectHealthSeeder extends Seeder
{
    public function run(CatalogCommands $catalog): void
    {
        $code = env('PLATFORM_HEALTH_CODE');
        if (! is_string($code) || ! array_key_exists($code, config()->array('platforms.definitions'))) {
            throw new \RuntimeException('Specify a registered PLATFORM_HEALTH_CODE.');
        }
        $operator = env('PLATFORM_HEALTH_SEED_OPERATOR');
        if (! is_string($operator) || ! ctype_digit($operator) || ! Auth::onceUsingId($operator)) {
            throw new \RuntimeException('A catalog operator is required in PLATFORM_HEALTH_SEED_OPERATOR.');
        }
        try {
            $generation = DB::table((new NetworkAuthority)->getTable())->where('id', 'network')
                ->where('authority', 'proxyma')->value('generation');
            if (! is_numeric($generation)) {
                throw new \RuntimeException('Expected an active Proxyma catalog.');
            }
            $base = 'platforms.'.$code;
            $profile = config()->string($base.'.readiness.direct_profile');
            $id = static fn (string $key): Uuid => new Uuid(NamedUuid::uuid5(NamedUuid::NAMESPACE_URL,
                'agelto:'.$code.':direct-health:'.$key)->toString());
            $actor = static fn (string $key): CatalogMutationActor => new CatalogMutationActor($operator,
                'Install direct '.strtoupper($code).' health probe', 0, $code.':direct-health:'.$key, 'proxyma:'.$generation);
            $tenant = TenantKey::system();
            $endpoint = config()->string($base.'.readiness.endpoint');
            $origin = CanonicalOrigin::fromUrl(config()->string($base.'.endpoints.'.$endpoint.'.url'));
            $egress = EgressIdentity::conservativePool($code.'-direct');
            $route = $id('route');
            $budgets = [];
            foreach (['origin_budget' => $origin->budgetScopeKey(), 'route_origin_budget' => $origin->routeScopeKey($route),
                'egress_origin_budget' => $origin->egressScopeKey($egress)] as $kind => $scope) {
                $budgets[] = self::budget($base.'.budgets.'.$kind, $scope);
            }
            $catalog->upsertRoute(new UpsertRouteCommand($route, $tenant, $code.'.direct-health', RouteKind::Direct,
                null, true, $egress, null, false, $actor('route'), $budgets));
            $catalog->upsertProfile(new UpsertRouteProfileCommand($id('profile:'.$profile), $tenant, $profile,
                [$route], 'uniform_random', $actor('profile:'.$profile), [self::budget('outbound.probe_budget', $origin->probeScopeKey())]));
            $subject = new SubjectRef($tenant, 'platform', (string) Platform::query()->where('code', $code)->sole()->id);
            app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand($subject, $id('profile:'.$profile),
                $code.'.direct-health', $actor('binding'), 'agelto.acquisition', 'direct_health',
                new SettingPatch(1, ['route.allow_direct' => SettingChange::set(true)])));
        } finally {
            Auth::forgetGuards();
        }
    }

    private static function budget(string $config, string $scope): BudgetConstraint
    {
        return new BudgetConstraint($scope, (int) ceil(60_000_000 / config()->integer($config.'.rate_per_minute')),
            config()->integer($config.'.burst'), config()->integer($config.'.max_inflight'), mandatory: true);
    }
}
