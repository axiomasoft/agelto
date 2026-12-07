<?php

declare(strict_types=1);

namespace Database\Seeders\Platforms\Eis;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Catalog\RotateCredentials;
use Proxyma\Contracts\BindingCommands;
use Proxyma\Contracts\CatalogCommands;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Ramsey\Uuid\Uuid as NamedUuid;

final class EisCrawlerProxySeeder extends Seeder
{
    public const string SERVICE = 'ЕИС — RU CSV audit';

    public function run(): void
    {
        $operator = env('EIS_PROXY_SEED_OPERATOR');
        if ($operator === null) {
            $profiles = DB::table(PackageSchema::tables()['route_profiles'])->where('tenant_key', TenantKey::SYSTEM)
                ->whereIn('profile_key', ['eis.audit', 'default'])->whereNull('retired_at')->count();
            if ($profiles !== 2) {
                throw new \RuntimeException('Specify EIS_PROXY_SEED_OPERATOR to install the proxy catalog.');
            }

            return;
        }
        if (! is_string($operator) || ! ctype_digit($operator) || ! Auth::onceUsingId($operator)) {
            throw new \RuntimeException('A valid proxy catalog operator is required.');
        }
        try {
            $this->install($operator);
        } finally {
            Auth::forgetGuards();
        }
    }

    private function install(string $operator): void
    {
        $generation = env('EIS_PROXY_SEED_GENERATION');
        if (! is_string($generation) || ! ctype_digit($generation) || (int) $generation < 1) {
            throw new \RuntimeException('Specify the expected active Proxyma generation.');
        }
        $authority = 'proxyma:'.$generation;
        $tenant = TenantKey::system();
        $catalog = app(CatalogCommands::class);
        $origin = CanonicalOrigin::fromUrl(config()->string('platforms.eis.endpoints.listing.url'));
        $egress = EgressIdentity::conservativePool('eis-socks');
        $routes = [];
        $entries = [];
        foreach (explode(',', (string) env('DEFAULT_PROXY_URLS')) as $url) {
            $p = parse_url(trim($url));
            if (! is_array($p) || ($p['scheme'] ?? '') !== 'socks5' || ! isset($p['host'], $p['port'], $p['user'], $p['pass'])
                || $p['user'] === '' || $p['pass'] === '' || isset($p['path']) || isset($p['query']) || isset($p['fragment'])) {
                throw new \RuntimeException('Expected authenticated SOCKS5 endpoints.');
            }
            $entries[strtolower($p['host']).':'.$p['port']] = $p;
        }
        if (count($entries) !== 3) {
            throw new \RuntimeException('Expected three distinct SOCKS5 endpoints.');
        }
        ksort($entries);
        $actor = static fn (string $key, int $revision = 0): CatalogMutationActor => new CatalogMutationActor(
            $operator, 'Initial EIS catalog', $revision, 'eis-install:'.$key, $authority);
        foreach ($entries as $address => $p) {
            $endpoint = self::id('endpoint:'.$address);
            $route = self::id('route:'.$address);
            $catalog->upsertEndpoint(new UpsertEndpointCommand($endpoint, $tenant, ProxyProtocol::Socks5,
                $p['host'], $p['port'], null, $actor('endpoint:'.$endpoint->value)));
            app(RotateCredentials::class)->handle($endpoint, $tenant, rawurldecode($p['user']), rawurldecode($p['pass']),
                $actor('credential:'.$endpoint->value, 1));
            $budgets = [
                $this->budget('origin_budget', $origin->budgetScopeKey()),
                $this->budget('route_origin_budget', $origin->routeScopeKey($route)),
                $this->budget('egress_origin_budget', $origin->egressScopeKey($egress)),
            ];
            $catalog->upsertRoute(new UpsertRouteCommand($route, $tenant, 'eis.'.$route->value, RouteKind::Proxy,
                $endpoint, true, $egress, 'eis-proxy-provider', false, $actor('route:'.$route->value), $budgets));
            $routes[] = $route;
        }
        $keys = array_unique(['eis.audit', config()->string('outbound.routing.default_profile'), ...config()->array('platforms.eis.stage_route_profiles')]);
        foreach ($keys as $key) {
            if (! is_string($key)) {
                throw new \RuntimeException('Expected EIS profile key.');
            }
            $catalog->upsertProfile(new UpsertRouteProfileCommand(self::id('profile:'.$key), $tenant, $key,
                $routes, 'uniform_random', $actor('profile:'.$key)));
        }
        // A newly installed target and route start with unknown health. The first canary
        // needs its own mandatory scope in addition to the three ordinary limits.
        $default = config()->string('outbound.routing.default_profile');
        $probe = new BudgetConstraint($origin->probeScopeKey(),
            (int) ceil(60_000_000 / config()->integer('outbound.probe_budget.rate_per_minute')),
            config()->integer('outbound.probe_budget.burst'), config()->integer('outbound.probe_budget.max_inflight'), mandatory: true);
        $catalog->upsertProfile(new UpsertRouteProfileCommand(self::id('profile:'.$default), $tenant, $default,
            $routes, 'uniform_random', $actor('probe-budget:'.$default, 1), [$probe]));
        $crawler = DB::table('prc_crawlers as c')->join('prc_registries as r', 'r.id', '=', 'c.registry_id')
            ->join('prc_platforms as p', 'p.id', '=', 'r.platform_id')
            ->where('p.code', 'eis')->where('r.code', 'fz44')->where('c.name', 'ЕИС 44-ФЗ — архив 2025 (завершённые)')
            ->sole(['c.id']);
        $subject = new SubjectRef($tenant, 'crawler', (string) $crawler->id);
        foreach (['listing', 'detail'] as $stage) {
            $key = config()->string('platforms.eis.stage_route_profiles.'.$stage);
            app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand($subject, self::id('profile:'.$key),
                'eis.archive', $actor('binding:'.$subject->id.':'.$stage, 1), 'agelto.acquisition', $stage));
        }
    }

    private function budget(string $kind, string $key): BudgetConstraint
    {
        $base = 'platforms.eis.budgets.'.$kind;

        return new BudgetConstraint($key, (int) ceil(60_000_000 / config()->integer($base.'.rate_per_minute')),
            config()->integer($base.'.burst'), config()->integer($base.'.max_inflight'), mandatory: true);
    }

    private static function id(string $key): Uuid
    {
        return new Uuid(NamedUuid::uuid5(NamedUuid::NAMESPACE_URL, 'agelto:eis:'.$key)->toString());
    }
}
