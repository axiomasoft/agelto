<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ProcessCore\AcquisitionProfileFixtures as P;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ListingFixtures;

beforeEach(fn () => ListingFixtures::bind());

test('локальный сбор сохраняет оператора и сверяет режимы при выделении работ', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'platform:eis');
    app(ProcessTransaction::class)->run(fn () => app(ControlRepository::class)->ensureScopes([
        new ScopeDefinition(ScopeKind::System, 'system', null),
        new ScopeDefinition(ScopeKind::Stage, 'monitoring', 'system'),
    ]));
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $args = ['profile' => (string) $profile->id, '--kind' => 'archive', '--command-id' => LedgerFixtures::uuid()->value,
        '--from' => '2024-01-01', '--to' => '2024-01-01', '--expect-profile-version' => (string) $profile->profile_version,
        '--collection-version' => (string) DB::table('prc_control_scopes')->where('scope_key', 'acquisition')->value('control_version')];
    $settings = app(PipelineConcurrencySettings::class);
    $before = $settings->auto_analysis_enabled;
    try {
        $settings->auto_analysis_enabled = false;
        $settings->save();
        ExecutionFixtures::setMode('monitoring', ControlMode::Paused);
        $ok = [...$args, '--user' => $operator->email];
        $this->artisan('process:run', $ok)->assertFailed();
        ExecutionFixtures::setMode('documents', ControlMode::Paused);
        $this->artisan('process:run', $args)->assertFailed();
        $this->artisan('process:run', [...$args, '--user' => (string) $analyst->id])->assertFailed();
        $this->artisan('process:run', [...$ok, '--collection-version' => '999'])->assertFailed();
        ExecutionFixtures::setMode('acquisition:stage:detail', ControlMode::Paused);
        $this->artisan('process:run', $ok)->assertFailed();
        ExecutionFixtures::setMode('acquisition:stage:detail', ControlMode::Enabled);
        $settings->auto_analysis_enabled = true;
        $settings->save();
        $this->artisan('process:run', $ok)->assertFailed();
        expect(DB::table('prc_process_runs')->count())->toBe(0);
        $settings->auto_analysis_enabled = false;
        $settings->save();
        $this->artisan('process:run', $ok)->assertSuccessful();
        $this->artisan('process:run', [...$args, '--user' => (string) $operator->id])->assertSuccessful();
        expect(DB::table('prc_process_runs')->sole()->requested_by)->toBe($operator->id)
            ->and(DB::table('prc_process_work')->count())->toBe(1);
    } finally {
        $settings->auto_analysis_enabled = $before;
        $settings->save();
    }
});

test('запуск без доверенных сертификатов площадки отклоняется до создания работ', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    config(['outbound.http.tls_bundles' => []]);
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive',
        '--from' => '2024-01-01', '--to' => '2024-01-01'])
        ->expectsOutputToContain('CA bundle unavailable')->assertFailed();
    expect(DB::table('prc_process_runs')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->count())->toBe(0);
});

test('предпросмотр года показывает профиль и окно до запуска и защищает от подмены настроек', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    $args = ['profile' => (string) $profile->id, '--kind' => 'archive', '--from' => '2024-01-01', '--to' => '2024-12-31'];
    expect(Artisan::call('process:run', [...$args, '--preview' => true]))->toBe(0);
    $preview = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($preview)->toMatchArray(['profile_id' => $profile->id, 'kind' => 'archive', 'from' => '2024-01-01',
        'to' => '2024-12-31', 'planned_windows' => 366, 'has_continuation' => false])
        ->and($preview['profile_filter']['okpd2Codes'])->toBe(['43'])
        ->and($preview['stage_route_profiles']['detail'])->toBe(['route_profile_id' => $profile->route_profile_id, 'route_policy_version' => 1])
        ->and(DB::table('prc_process_runs')->count())->toBe(0);

    $profile->update(['name' => 'обновлённый профиль']);
    $this->artisan('process:run', [...$args, '--expect-profile-version' => (string) $preview['profile_version']])->assertFailed();
    expect(DB::table('prc_process_work')->count())->toBe(0);
});

test('process run allocates archive day roots for explicit bounds without direct dispatch', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    Queue::fake();
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive',
        '--from' => '2024-01-01', '--to' => '2024-01-01'])->assertSuccessful();
    expect(DB::table('prc_crawl_runs')->sole()->listing_kind)->toBe('archive')
        ->and(P::cursors($profile))->toHaveCount(1)
        ->and(P::cursors($profile)[0]->day)->toBe('2024-01-01')
        ->and(DB::table('prc_process_run_work')->sole()->accounting_role)->toBe('required');
    Queue::assertNothingPushed();
});

test('archive launch with a sync queue cannot report success before work publication', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    config(['queue.connections.redis.driver' => 'sync']);
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive',
        '--from' => '2024-01-01', '--to' => '2024-01-01'])->assertSuccessful();
    expect(DB::table('prc_process_runs')->sole()->discovery_outcome)->toBe('collecting')
        ->and(DB::table('prc_process_work')->sole()->state)->toBe('ready')
        ->and(DB::table('prc_process_attempts')->count())->toBe(0);
});

test('process archive run resolves the profile by name', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    $profile->update(['name' => 'eis-archive-profile']);
    $this->artisan('process:run', ['profile' => 'eis-archive-profile', '--kind' => 'archive',
        '--from' => '2024-01-01', '--to' => '2024-01-01'])->assertSuccessful();
    expect(DB::table('prc_process_runs')->sole()->profile_id)->toBe($profile->id)
        ->and(P::cursors($profile)[0]->day)->toBe('2024-01-01');
});

test('process archive run rejects missing profile ids and names without a run', function (): void {
    foreach (['999999', 'no-such-archive'] as $identifier) {
        $this->artisan('process:run', ['profile' => $identifier, '--kind' => 'archive', '--from' => '2024-01-01'])
            ->expectsOutputToContain('profile not found')->assertFailed();
    }
    expect(DB::table('prc_process_runs')->count())->toBe(0)
        ->and(DB::table('prc_crawl_blocks')->count())->toBe(0);
});

test('archive launch without a start bound fails closed when the profile has no date window', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    $profile->update(['filter' => new EisSearchFilter(okpd2Codes: ['43'])]);
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive'])
        ->expectsOutputToContain('requires a start date')->assertFailed();
    expect(DB::table('prc_process_runs')->count())->toBe(0);
});

test('archive launch uses the immutable profile date window when bounds are omitted', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    $profile->update(['filter' => new EisSearchFilter(okpd2Codes: ['43'],
        publishedFrom: CarbonImmutable::parse('2025-01-01'), publishedTo: CarbonImmutable::parse('2025-12-31'))]);
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive'])->assertSuccessful();
    $days = array_map(fn ($cursor) => $cursor->day, P::cursors($profile));
    sort($days);
    expect($days)->toHaveCount(365)->and($days[0])->toBe('2025-01-01')->and($days[364])->toBe('2025-12-31');
});

test('explicit archive bounds override the profile window and preserve every declared day', function (): void {
    $profile = P::create(AcquisitionKind::Archive);
    $profile->update(['filter' => new EisSearchFilter(okpd2Codes: ['43'],
        publishedFrom: CarbonImmutable::parse('2025-01-01'), publishedTo: CarbonImmutable::parse('2025-12-31'))]);
    $this->artisan('process:run', ['profile' => (string) $profile->id, '--kind' => 'archive',
        '--from' => '2024-03-01', '--to' => '2024-03-31'])->assertSuccessful();
    $days = array_map(fn ($cursor) => $cursor->day, P::cursors($profile));
    sort($days);
    expect($days)->toHaveCount(31)->and($days[0])->toBe('2024-03-01')->and($days[30])->toBe('2024-03-31')
        ->and(DB::table('prc_process_run_work')->where('accounting_role', 'required')->count())->toBe(31);
});
