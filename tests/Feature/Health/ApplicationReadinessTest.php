<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Health\ReadinessCheckCode;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Repositories\Procurement\Process\Authority\DaemonHeartbeatRepository;
use App\Services\Health\ApplicationReadiness;
use App\Services\Health\PgTimeoutGuard;
use Database\Seeders\BaseSeeder;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Tests\Support\ProcessCore\LedgerFixtures;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('readiness.storage.disk', 'local');
    config()->set('cms.admin_email', 'admin@example.test');

    $this->seed(BaseSeeder::class);

    $admin = User::factory()->create(['email' => 'admin@example.test']);
    $admin->assignRole(SuperAdminRole::class);

    $masters = Mockery::mock(MasterSupervisorRepository::class);
    $masters->shouldReceive('all')->andReturn([
        (object) [
            'name' => 'core-master',
            'environment' => 'production-core',
            'pid' => 101,
            'status' => 'running',
            'supervisors' => ['core-master:supervisor-1', 'core-master:supervisor-process-ai'],
        ],
        (object) [
            'name' => 'prepare-master',
            'environment' => 'prepare',
            'pid' => 102,
            'status' => 'running',
            'supervisors' => ['prepare-master:supervisor-process-prepare'],
        ],
    ]);
    $this->instance(MasterSupervisorRepository::class, $masters);

    ApplicationReadiness::recordSchedulerHeartbeat();

    foreach (DaemonKind::activeKinds() as $kind) {
        app(DaemonHeartbeatRepository::class)->register(LedgerFixtures::uuid(), $kind);
    }
});

test('возвращает упорядоченный green readiness и убирает активные probes', function (): void {
    $results = app(ApplicationReadiness::class)->check();

    expect($results)->toHaveCount(8)
        ->and(array_column(array_map(fn ($result): array => $result->toArray(), $results), 'code'))
        ->toBe(['database', 'cache', 'storage', 'release_state', 'assets', 'horizon', 'scheduler', 'process_daemons'])
        ->and(collect($results)->reject(fn ($result): bool => $result->passed)->map(fn ($result): string => $result->code->value)->all())->toBe([])
        ->and(Storage::disk('local')->allFiles('health'))->toBe([])
        ->and(app(CacheFactory::class)->store()->get(ApplicationReadiness::SchedulerHeartbeatKey))->toBeString();
});

test('app:readiness и health каждой активной роли зелёные при настоящих свежих heartbeat', function (): void {
    $results = app(ApplicationReadiness::class)->check();

    expect(app(ApplicationReadiness::class)->isGreen())->toBeTrue();
    foreach (DaemonKind::activeKinds() as $kind) {
        $this->artisan('process:daemon', ['daemon' => $kind->value, '--health' => true])
            ->expectsOutput($kind->value.': healthy')
            ->assertExitCode(0);
    }
    $this->artisan('app:readiness', ['--format' => 'json'])
        ->expectsOutput(json_encode(array_map(fn ($result): array => $result->toArray(), $results), JSON_THROW_ON_ERROR))
        ->assertExitCode(0);
});

test('readiness приложения и CLI не скрывают отсутствующий, stale или постоянно ошибающийся daemon', function (DaemonKind $kind, string $failure): void {
    $heartbeat = DB::table('prc_process_daemon_heartbeats')->where('daemon', $kind->value);

    if ($failure === 'missing') {
        $heartbeat->delete();
    } elseif ($failure === 'stale') {
        $heartbeat->update(['last_tick_at' => DB::raw("clock_timestamp() - interval '31 seconds'")]);
    } else {
        // Обновление liveness при сохраняющейся dependency/processing ошибке не лечит readiness.
        foreach ([1, 2] as $tick) {
            $heartbeat->update(['last_tick_at' => DB::raw('clock_timestamp()'), 'last_error_code' => $failure]);
        }
    }

    $results = app(ApplicationReadiness::class)->check();
    $daemons = collect($results)->sole(fn ($result): bool => $result->code->value === 'process_daemons');
    $legacy = collect($results)->reject(fn ($result): bool => $result->code->value === 'process_daemons');
    $payload = json_encode(array_map(fn ($result): array => $result->toArray(), $results), JSON_THROW_ON_ERROR);

    expect($daemons->toArray())->toBe(['code' => 'process_daemons', 'passed' => false, 'message' => 'unavailable'])
        ->and($legacy)->toHaveCount(7)
        ->and($legacy->reject(fn ($result): bool => $result->passed)->map(fn ($result): string => $result->code->value)->all())->toBe([])
        ->and(app(ApplicationReadiness::class)->isGreen())->toBeFalse()
        ->and($payload)->not->toContain('last_error_code', 'redis_publish_failed', 'tick_failed');

    $this->artisan('process:daemon', ['daemon' => $kind->value, '--health' => true])
        ->expectsOutput($kind->value.': '.(in_array($failure, ['missing', 'stale'], true) ? 'down' : 'degraded'))
        ->assertExitCode(1);
    $this->artisan('app:readiness', ['--format' => 'json'])->expectsOutput($payload)->assertExitCode(1);
})->with([DaemonKind::Relay, DaemonKind::Reconcile, DaemonKind::Feed, DaemonKind::Project])
    ->with(['missing', 'stale', 'redis_publish_failed', 'tick_failed']);

test('активированный projector входит в readiness: degraded по неизвестному codec и stale делают её красной', function (): void {
    $readiness = app(ApplicationReadiness::class);
    expect($readiness->isGreen())->toBeTrue();

    $project = DB::table('prc_process_daemon_heartbeats')->where('daemon', 'project')->value('instance_id');
    app(DaemonHeartbeatRepository::class)->beat(new ProcessUuid((string) $project), 'projection_codec_unknown');
    expect($readiness->isGreen())->toBeFalse();
    $this->artisan('process:daemon', ['daemon' => 'project', '--health' => true])
        ->expectsOutput('project: degraded')
        ->assertExitCode(1);

    DB::table('prc_process_daemon_heartbeats')->where('instance_id', $project)
        ->update(['last_tick_at' => DB::raw("clock_timestamp() - interval '31 seconds'"), 'last_error_code' => null]);
    expect($readiness->isGreen())->toBeFalse();
    $this->artisan('process:daemon', ['daemon' => 'project', '--health' => true])
        ->expectsOutput('project: down')
        ->assertExitCode(1);
});

test('возвращает стабильный redacted код при stale scheduler heartbeat', function (): void {
    Cache::put(
        key: ApplicationReadiness::SchedulerHeartbeatKey,
        value: now()->subMinutes(3)->toIso8601String(),
        ttl: now()->addMinutes(10),
    );

    $scheduler = collect(app(ApplicationReadiness::class)->check())
        ->first(fn ($result): bool => $result->code->value === 'scheduler');

    expect($scheduler->passed)->toBeFalse()
        ->and($scheduler->message)->toBe('unavailable');
});

test('запись heartbeat отклоняет нетипизированный ttl', function (): void {
    config()->set('readiness.scheduler.ttl_minutes', '10');

    expect(fn () => ApplicationReadiness::recordSchedulerHeartbeat())
        ->toThrow(LogicException::class, 'должен быть положительным целым числом');
});

test('соединение pgsql фиксирует часовой пояс UTC, а ApplicationReadiness ограничивает бюджет проб по дедлайну', function (): void {
    expect(config('database.connections.pgsql.timezone'))->toBe('UTC');

    $guard = app(PgTimeoutGuard::class);
    expect(fn () => $guard->runWithPgTimeouts(hrtime(true) - 1, static function (): void {}))
        ->toThrow(RuntimeException::class, 'Database readiness deadline exceeded');

    $timeoutMs = $guard->runWithPgTimeouts(hrtime(true) + 500_000_000, static fn ($db): int => (int) $db->scalar(
        "SELECT setting FROM pg_settings WHERE name = 'statement_timeout'",
    ));
    expect($timeoutMs)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(500);
});

test('ApplicationReadiness в split-развёртывании требует одновременной работы core и prepare мастеров Horizon', function (array $mastersList, bool $expectedPassed): void {
    $masters = Mockery::mock(MasterSupervisorRepository::class);
    $masters->shouldReceive('all')->andReturn($mastersList);
    $this->instance(MasterSupervisorRepository::class, $masters);

    $horizon = collect(app(ApplicationReadiness::class)->check(only: [ReadinessCheckCode::Horizon]))
        ->sole(fn ($result): bool => $result->code === ReadinessCheckCode::Horizon);

    expect($horizon->passed)->toBe($expectedPassed);
})->with([
    'both production-core and prepare running' => [[
        (object) [
            'name' => 'core-1',
            'environment' => 'production-core',
            'status' => 'running',
            'supervisors' => ['core-1:supervisor-1', 'core-1:supervisor-process-ai'],
        ],
        (object) [
            'name' => 'prepare-1',
            'environment' => 'prepare',
            'status' => 'running',
            'supervisors' => ['prepare-1:supervisor-process-prepare'],
        ],
    ], true],
    'both local-core and prepare running' => [[
        (object) [
            'name' => 'core-local',
            'environment' => 'local-core',
            'status' => 'running',
            'supervisors' => ['core-local:supervisor-1'],
        ],
        (object) [
            'name' => 'prepare-local',
            'environment' => 'prepare',
            'status' => 'running',
            'supervisors' => ['prepare-local:supervisor-process-prepare'],
        ],
    ], true],
    'only core running without prepare' => [[
        (object) [
            'name' => 'core-only',
            'environment' => 'production-core',
            'status' => 'running',
            'supervisors' => ['core-only:supervisor-1'],
        ],
    ], false],
    'only prepare running without core' => [[
        (object) [
            'name' => 'prepare-only',
            'environment' => 'prepare',
            'status' => 'running',
            'supervisors' => ['prepare-only:supervisor-process-prepare'],
        ],
    ], false],
    'prepare paused while core running' => [[
        (object) [
            'name' => 'core-1',
            'environment' => 'production-core',
            'status' => 'running',
            'supervisors' => ['core-1:supervisor-1'],
        ],
        (object) [
            'name' => 'prepare-paused',
            'environment' => 'prepare',
            'status' => 'paused',
            'supervisors' => ['prepare-paused:supervisor-process-prepare'],
        ],
    ], false],
    'prepare running with empty supervisors' => [[
        (object) [
            'name' => 'core-1',
            'environment' => 'production-core',
            'status' => 'running',
            'supervisors' => ['core-1:supervisor-1'],
        ],
        (object) [
            'name' => 'prepare-empty',
            'environment' => 'prepare',
            'status' => 'running',
            'supervisors' => [],
        ],
    ], false],
    'core leaked prepare supervisor' => [[
        (object) [
            'name' => 'core-leaked',
            'environment' => 'production-core',
            'status' => 'running',
            'supervisors' => ['core-leaked:supervisor-1', 'core-leaked:supervisor-process-prepare'],
        ],
        (object) [
            'name' => 'prepare-1',
            'environment' => 'prepare',
            'status' => 'running',
            'supervisors' => ['prepare-1:supervisor-process-prepare'],
        ],
    ], false],
]);
