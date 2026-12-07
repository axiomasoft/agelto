<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Services\Platforms\Eis\EisListingPartitioner;
use App\Services\Procurement\Acquisition\Diagnostics\AcquisitionDiagnostic;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Services\Procurement\Proxyma\Migration\Cutover;
use App\Services\Procurement\Proxyma\Migration\CutoverJournal;
use Database\Seeders\Platforms\Eis\EisCrawlerProfileSeeder;
use Database\Seeders\Platforms\Eis\EisCrawlerProxySeeder;
use Database\Seeders\Platforms\Eis\EisPlatformSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Proxyma\Infrastructure\Http\DnsResolver;
use Tests\Support\Platforms\Eis\EisCsvFixture;
use Tests\Support\ProcessCore\CutoverFixtures as F;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\ProcessCore\ProxymaUpgradeFixtures as U;

afterEach(function (): void {
    ProxymaFixtures::resetAuthority();
    DB::statement('TRUNCATE prc_network_budgets CASCADE');
});

test('до первого нового claim rollback доказывает точное равенство counters epochs receipts и удержаний', function (): void {
    [$command, $id, $f] = F::prepare();
    expect($command->run($id, $f['map'], 1, 0))->toBe('accepted');
    $before = F::snapshot();
    expect($command->rollback($id, 2, 0))->toBe('rolled_back')
        ->and(F::snapshot())->toBe($before)
        ->and(DB::table('prc_network_authorities')->sole()->authority)->toBe('legacy')
        ->and(DB::table('prc_network_authorities')->sole()->generation)->toBe(3)
        ->and(fn () => $command->run($id, $f['map'], 1, 0))->toThrow(DomainException::class);
});

test('изменённый source или target не выдаётся за точный rollback и остаётся held', function (string $side): void {
    [$command, $id, $f] = F::prepare();
    expect($command->run($id, $f['map'], 1, 0))->toBe('accepted');
    if ($side === 'target') {
        DB::table(PackageSchema::tables()['budgets'])->increment('revision');
    } else {
        DB::table('prc_request_attempts')->where('request_id', $f['request'])->update(['bytes' => 1]);
    }
    expect(fn () => $command->rollback($id, 2, 0))->toThrow(DomainException::class)
        ->and(DB::table('prc_network_authorities')->sole()->authority)->toBe('proxyma')
        ->and(DB::table('prc_network_authorities')->sole()->paused)->toBeTrue();
})->with(['source', 'target']);

test('первый joint claim без socket делает rollback необратимым сохраняет finance hold и не даёт stale worker send', function (): void {
    $wire = new WireFixture;
    try {
        $f = new ProviderSendFixtures($wire);
        new ProxymaProviderFixtures($f);
        $gate = $f->gate();
        $reservationMarkers = [];
        DB::listen(function ($query) use (&$reservationMarkers): void {
            if (str_starts_with(strtolower($query->sql), 'insert into "pxm_permits"')) {
                $reservationMarkers[] = DB::table('prc_network_cutover_journals')->sole()->first_authorized_at;
            }
        });
        $claim = $gate->claimSend($f->operation, $f->wire);
        expect($reservationMarkers)->toBe([null]);
        expect($claim->transport)->not->toBeNull()->and($wire->receipts())->toBe([]);
        $selector = DB::table('prc_network_authorities')->sole();
        $journal = DB::table('prc_network_cutover_journals')->where('id', $selector->cutover_id)->sole();
        expect($journal->first_authorized_at)->not->toBeNull();
        [$inventory] = U::services();
        $cutover = new Cutover(new CutoverJournal($inventory));
        $before = F::snapshot();
        // Simulate loss of capability after commit, before a byte can reach the fixture.
        unset($claim, $gate);
        expect($cutover->rollback($selector->cutover_id, 2, 0))->toBe('rollback_refused_held')
            ->and(F::snapshot())->toBe($before)
            ->and(DB::table('prc_network_authorities')->sole()->paused)->toBeTrue()
            ->and(DB::table('prc_network_cutover_journals')->where('id', $selector->cutover_id)->sole()->first_authorized_at)->toBe($journal->first_authorized_at)
            ->and(fn () => $cutover->resume($selector->cutover_id, 2))->toThrow(DomainException::class)
            ->and($wire->receipts())->toBe([]);
        expect(fn () => DB::transaction(fn () => DB::table('prc_network_cutover_journals')->where('id', $journal->id)->update(['first_authorized_at' => null])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('prc_network_authorities')->update(['authority' => 'legacy', 'cutover_id' => null])))
            ->toThrow(QueryException::class);
        expect(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(1)
            ->and(DB::table('llm_budget_reservations')->where('state', 'settled')->count())->toBe(0);
    } finally {
        $wire->stop();
    }
});

test('чистая установка с каталогом ЕИС переносит цели и оставляет маршруты закрытыми до настройки', function (bool $tls): void {
    [$command, $id] = F::prepare(populated: false);
    $wire = new WireFixture(authenticatedSocks: true);
    config(['platforms.eis.endpoints.listing.url' => $wire->url('/csv', $tls)->reveal(),
        'platforms.eis.endpoints.card.url' => $wire->url('/card', $tls)->reveal(),
        'outbound.http.tls_bundles' => ['fixture.test' => $wire->root.'/cert.pem'],
        'proxyma.wire.digest_key' => 'fixture-only-archive-wire-digest-key',
        'proxyma.private_proxies' => ['127.0.0.1' => ['127.0.0.1']]]);
    app()->instance(PlatformRegistry::class,
        new PlatformRegistry(config()));
    $this->seed(EisPlatformSeeder::class);
    $this->seed(EisCrawlerProfileSeeder::class);
    $this->artisan('platform:sync-catalog', ['--platform' => ['eis']])->assertSuccessful();
    expect($command->run($id, [], 1, 0))->toBe('accepted')
        ->and(DB::table('prc_proxyma_target_links')->count())->toBeGreaterThan(0)
        ->and(DB::table('prc_proxyma_binding_links')->where('slot', 'listing')->count())->toBeGreaterThan(0)
        ->and(DB::table('pxm_routes')->count())->toBe(0)
        ->and(DB::table('prc_network_route_profiles')->count())->toBe(0);
    $this->artisan('guard:sync-roles')->assertSuccessful();
    $operator = User::factory()->create();
    $environment = Env::getRepository();
    $environment->set('EIS_PROXY_SEED_GENERATION', '2');
    $environment->set('EIS_PROXY_SEED_OPERATOR', (string) $operator->id);
    $environment->set('DEFAULT_PROXY_URLS', implode(',', array_map(fn (string $key): string => 'socks5://fixture:'.$key.'@127.0.0.1:'.$wire->ports[$key], ['one', 'two', 'three'])));
    try {
        expect(fn () => $this->seed(EisCrawlerProxySeeder::class))
            ->toThrow(AuthorizationDenied::class);
        $operator->assignRole(SuperAdminRole::class);
        $this->seed(EisCrawlerProxySeeder::class);
        $auditEvents = DB::table('pxm_audit_events')->count();
        $this->seed(EisCrawlerProxySeeder::class);
        expect(DB::table('pxm_endpoints')->count())->toBe(3)
            ->and(DB::table('pxm_encrypted_secrets')->count())->toBe(3)
            ->and(DB::table('pxm_audit_events')->count())->toBe($auditEvents)
            ->and(DB::table('pxm_routes')->where('kind', 'direct')->exists())->toBeFalse()
            ->and(DB::table('pxm_routes')->where('kind', 'proxy')->where('enabled', true)->count())->toBe(3)
            ->and(DB::table('pxm_budgets')->where('mandatory', true)->where('burst', 1)->where('max_inflight', 1)->count())->toBe(6);
        $target = DB::table('prc_source_targets')->where('capability', 'listing')->sole();
        $dns = new DnsResolver(app(ConnectionScope::class),
            static fn (): array => ['127.0.0.1']);
        app()->instance(DestinationResolver::class, new DestinationPolicy($dns,
            [$target->id => ['fixture.test' => ['127.0.0.1']]], [$wire->ports[$tls ? 'tls' : 'http']]));
        $wire->respond('/csv', EisCsvFixture::body(), headers: ['Content-Type' => 'text/csv; charset=windows-1251']);
        $definition = app(PlatformRegistry::class)->get(new PlatformCode('eis'));
        $filter = new EisListingFilter(['8873921']);
        $window = (new EisListingPartitioner)->plan($filter, '2025-01-01', '2025-01-01')->windows[0];
        $request = new ListingRequest('fz44', $filter, $window->cursor);
        foreach (DB::table('pxm_routes')->orderBy('id')->get() as $index => $route) {
            // Pin a single member so the test exercises every encrypted endpoint.
            Auth::onceUsingId($operator->id);
            $profile = Uuid::random();
            app(CatalogCommands::class)->upsertProfile(new UpsertRouteProfileCommand(
                $profile, TenantKey::system(), 'fixture.single.'.$index,
                [new Uuid($route->id)], 'uniform_random',
                new CatalogMutationActor((string) $operator->id, 'fixture route', 0, 'single-'.$index, 'proxyma:2')));
            Auth::forgetGuards();
            if ($index > 0) {
                DB::table('pxm_budgets')->update([
                    'tat' => DB::raw("CASE WHEN tat > '-infinity'::timestamptz THEN tat - interval '31 seconds' ELSE tat END"),
                    'send_tat' => DB::raw("CASE WHEN send_tat > '-infinity'::timestamptz THEN send_tat - interval '31 seconds' ELSE send_tat END"),
                    'cooldown_until' => DB::raw("CASE WHEN cooldown_until > '-infinity'::timestamptz THEN cooldown_until - interval '31 seconds' ELSE cooldown_until END"),
                ]);
                DB::table('pxm_probe_claims')->update([
                    'created_at' => DB::raw("created_at - interval '31 seconds'"),
                    'expires_at' => DB::raw("expires_at - interval '31 seconds'"),
                ]);
            }
            $result = app(AcquisitionDiagnostic::class)->fetch(
                $definition, $target->platform_id, $request, app(ProfileResolver::class)
                    ->profile(new ProcessUuid($profile->value)),
                ContentHash::of('archive-fixture'), $wire->policy());
            expect($result->value)->toBeInstanceOf(ListingFetched::class)
                ->and(DB::table('pxm_profile_health')->where('profile_id', $profile->value)->value('state'))->toBe('closed');
        }
        expect(collect($wire->receipts())->where('kind', 'socks')->pluck('port')->unique()->count())->toBe(3)
            ->and(collect($wire->receipts())->where('kind', 'http')->count())->toBe(3);
        $applied = DB::table('pxm_reservations as r')->join('pxm_budgets as b', 'b.id', '=', 'r.budget_id')
            ->join('pxm_permits as p', 'p.id', '=', 'r.permit_id')->whereNotNull('p.authorized_at')
            ->get(['p.id', 'b.scope_key'])->groupBy('id');
        expect($applied)->toHaveCount(3);
        foreach ($applied as $scopes) {
            $kinds = $scopes->pluck('scope_key')->map(fn (string $key): string => explode(':', $key, 2)[0])->all();
            expect($kinds)->toContain('origin', 'egress-origin', 'route-origin', 'probe');
        }
        $targetId = DB::table('prc_proxyma_target_links')->where('source_target_id', $target->id)->sole()->target_id;
        $deadline = DB::selectOne("SELECT clock_timestamp() + interval '15 minutes' AS until")->until;
        DB::table('pxm_target_health')->where('target_id', $targetId)->update([
            'state' => 'open', 'availability' => 'unavailable', 'open_until' => $deadline,
        ]);
        $before = DB::table('pxm_attempts')->count();
        $waiting = app(AcquisitionDiagnostic::class)->fetch($definition, $target->platform_id, $request,
            app(ProfileResolver::class)->profile(new ProcessUuid($profile->value)),
            ContentHash::of('archive-wait'), $wire->policy())->value;
        expect($waiting)->toBeInstanceOf(FetchDeferred::class)
            ->and($waiting->reason)->toBe(NetworkDeferralReason::TargetCooldown)
            ->and($waiting->retryAt->value)->toEqual(new DateTimeImmutable($deadline))
            ->and(DB::table('pxm_attempts')->count())->toBe($before);
        $due = ['state' => 'open', 'open_until' => DB::raw("clock_timestamp() - interval '1 second'")];
        DB::table('pxm_target_health')->where('target_id', $targetId)->update($due);
        DB::table('pxm_route_target_health')->where('target_id', $targetId)->where('route_id', '!=', $route->id)->update($due);
        $pool = DB::table('pxm_route_profiles')->where('profile_key', 'eis-listing')->sole();
        $claimsBefore = DB::table('pxm_probe_claims')->count();
        app(AcquisitionDiagnostic::class)->fetch($definition, $target->platform_id, $request,
            app(ProfileResolver::class)->profile(new ProcessUuid($pool->id)), ContentHash::of('archive-target-recovery'), $wire->policy());
        expect(DB::table('pxm_probe_claims')->count())->toBe($claimsBefore + 1)
            ->and(DB::table('pxm_probe_claims')->orderByDesc('created_at')->value('route_id'))->toBe($route->id);
    } finally {
        $wire->stop();
        $environment->clear('EIS_PROXY_SEED_OPERATOR');
        $environment->clear('EIS_PROXY_SEED_GENERATION');
        $environment->clear('DEFAULT_PROXY_URLS');
    }
})->with(['HTTP' => false, 'HTTPS' => true]);
