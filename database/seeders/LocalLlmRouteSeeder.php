<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Services\Procurement\Proxyma\Catalog\SourceTargetProxymaSynchronizer;
use App\Support\Config\LlmAccountManifest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Bindings\BindingQueries;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\SettingChange;
use Proxyma\Domain\Policy\SettingPatch;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Ramsey\Uuid\Uuid as NamedUuid;

/**
 * Устанавливает недостающие локальные привязки для явно выбранных LLM-провайдеров.
 *
 * @phpstan-import-type Account from LlmAccountManifest
 */
final class LocalLlmRouteSeeder extends Seeder
{
    // Верхние границы Proxyma::CoreSettings для policy binding (`timeout.read_ms <= 120s`, `timeout.total_ms <= 300s`).
    private const int MAX_READ_TIMEOUT_MS = 120_000;

    private const int MAX_TOTAL_TIMEOUT_MS = 300_000;

    public function run(CatalogCommands $catalog, BindingCommands $bindings, BindingQueries $queries,
        ProfileResolver $profiles, SourceTargetProxymaSynchronizer $targets): void
    {
        if (! app()->environment('local')) {
            throw new \RuntimeException('Маршрут через компьютер оператора доступен только на локальном стенде.');
        }
        /** @var array<string, Account> $accounts */
        $accounts = config()->array('llm.estimate_accounts');
        $providers = array_unique(array_column(array_filter($accounts, static fn (array $a): bool => $a['local_router']), 'provider'));
        if (config('llm.agenthub.enabled') === true && ! in_array('agenthub', $providers, true)) {
            $providers[] = 'agenthub';
        }
        if ($providers === []) {
            return;
        }
        $operator = config('llm.route_seed_operator');
        if (! is_string($operator) || ! ctype_digit($operator) || ! Auth::onceUsingId($operator)) {
            throw new \RuntimeException('Укажите ID оператора каталога в LLM_ROUTE_SEED_OPERATOR.');
        }
        try {
            $tenant = TenantKey::system();
            $default = config()->string('outbound.routing.provider_profile');
            $id = static fn (string $key): Uuid => new Uuid(NamedUuid::uuid5(NamedUuid::NAMESPACE_URL, 'agelto:local-llm:'.$key)->toString());
            $actor = static fn (string $operation, int $revision = 0): CatalogMutationActor => new CatalogMutationActor(
                $operator, 'Локальный маршрут LLM через маршрутизатор хоста', $revision, 'local-llm:'.$operation,
            );
            $totalTimeoutMs = max(1_000, min(self::MAX_TOTAL_TIMEOUT_MS, config()->integer('llm.local_route_timeout_ms', 180_000)));
            $readTimeoutMs = min($totalTimeoutMs, self::MAX_READ_TIMEOUT_MS);
            $timeouts = ['timeout.read_ms' => SettingChange::set($readTimeoutMs), 'timeout.total_ms' => SettingChange::set($totalTimeoutMs)];
            $unbound = [];
            foreach ($providers as $provider) {
                $subject = new SubjectRef($tenant, 'provider', $provider);
                $binding = $queries->findBinding($subject, 'agelto.provider', 'llm');
                if ($binding === null) {
                    $unbound[] = $subject;
                } elseif (
                    ! $binding->retired
                    && $binding->policyKey === 'llm.local'
                    && $binding->routeProfileId?->equals($id('profile:llm.local'))
                    && (
                        ($binding->patch->changes['timeout.read_ms'] ?? null)?->value !== $readTimeoutMs
                        || ($binding->patch->changes['timeout.total_ms'] ?? null)?->value !== $totalTimeoutMs
                    )
                ) {
                    $bindings->bindPolicy(new BindSubjectPolicyCommand($subject, $binding->routeProfileId, $binding->policyKey,
                        $actor('timeouts:'.$subject->id.':'.$binding->revision, $binding->revision), 'agelto.provider', 'llm',
                        new SettingPatch(1, array_replace($binding->patch->changes, $timeouts))));
                }
            }
            if ($unbound !== [] || $profiles->snapshot(key: $default) === null) {
                $route = $id('route');
                $catalog->upsertRoute(new UpsertRouteCommand($route, $tenant, 'llm.local', RouteKind::Direct, null, true,
                    EgressIdentity::conservativePool(config()->string('outbound.direct_route.egress_id')), null, false, $actor('route')));
                foreach (array_unique(['llm.local', $default]) as $key) {
                    if ($profiles->snapshot(key: $key) === null) {
                        $catalog->upsertProfile(new UpsertRouteProfileCommand($id('profile:'.$key), $tenant, $key, [$route], 'uniform_random', $actor('profile:'.$key)));
                    }
                }
                $profile = $profiles->snapshot(key: 'llm.local') ?? throw new \RuntimeException('Профиль llm.local отсутствует.');
                foreach ($unbound as $subject) {
                    $bindings->bindPolicy(new BindSubjectPolicyCommand($subject, new Uuid($profile->string('id')), 'llm.local',
                        $actor('binding:'.$subject->id), 'agelto.provider', 'llm', new SettingPatch(1, ['route.allow_direct' => SettingChange::set(true), ...$timeouts])));
                }
            }
        } finally {
            Auth::forgetGuards();
        }
        foreach ($providers as $provider) {
            $targets->syncOwner(null, $provider);
        }

        // Локальный direct-маршрут llm.local готов к работе сразу без предварительного внешнего probe.
        $localRouteId = $id('route')->value;
        $localProfileId = $id('profile:llm.local')->value;
        $now = now();
        DB::table('pxm_profile_health')
            ->where('profile_id', $localProfileId)
            ->where('state', 'unknown')
            ->update(['state' => 'closed', 'last_success_at' => $now, 'stable_since' => $now]);
        DB::table('pxm_route_health')
            ->where('route_id', $localRouteId)
            ->where('state', 'unknown')
            ->update(['state' => 'closed', 'last_success_at' => $now, 'stable_since' => $now]);
        DB::table('pxm_route_target_health')
            ->where('route_id', $localRouteId)
            ->where('state', 'unknown')
            ->update(['state' => 'closed', 'last_success_at' => $now, 'stable_since' => $now]);
    }
}
