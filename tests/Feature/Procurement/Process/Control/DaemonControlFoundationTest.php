<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Enums\Procurement\Process\Outcomes\ClaimStatus;
use App\Repositories\Procurement\Ai\Execution\ExtractionQueueGroup;
use App\Repositories\Procurement\Process\Authority\DaemonHeartbeatRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Daemons\DaemonLoop;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Diagnostics\StageQueueInspector;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use BrowseHub\Database\SchemaTables;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

test('DaemonPolicy предоставляет Equal Jitter для backoff и ±10% jitter для maxRuntime без поломки детерминированного backoffMs', function (): void {
    $policy = new DaemonPolicy(app('config'));

    for ($failure = 1; $failure <= 8; $failure++) {
        $cap = $policy->backoffMs($failure);
        $half = max(1, intdiv($cap, 2));
        for ($i = 0; $i < 20; $i++) {
            $jittered = $policy->backoffJitteredMs($failure);
            expect($jittered)->toBeGreaterThanOrEqual($half)->toBeLessThanOrEqual($cap);
        }
    }

    $minRuntime = $policy->maxRuntimeSeconds - intdiv($policy->maxRuntimeSeconds, 10);
    $maxRuntime = $policy->maxRuntimeSeconds + intdiv($policy->maxRuntimeSeconds, 10);
    for ($i = 0; $i < 20; $i++) {
        $runtime = $policy->maxRuntimeJitteredSeconds();
        expect($runtime)->toBeGreaterThanOrEqual($minRuntime)->toBeLessThanOrEqual($maxRuntime);
    }
});

test('DaemonLoop отправляет SOCK_DGRAM события супервизору при заданном AGELTO_SUPERVISOR_SOCK и не падает при отсутствии сокета', function (): void {
    $sockPath = sys_get_temp_dir().'/agelto-sup-'.bin2hex(random_bytes(6)).'.sock';
    @unlink($sockPath);

    $server = @stream_socket_server('udg://'.$sockPath, $errno, $errstr, STREAM_SERVER_BIND);
    expect($server)->not->toBeFalse();
    stream_set_blocking($server, false);

    $previousSock = getenv('AGELTO_SUPERVISOR_SOCK');
    $previousRole = getenv('AGELTO_SUPERVISOR_ROLE');
    putenv('AGELTO_SUPERVISOR_SOCK='.$sockPath);
    putenv('AGELTO_SUPERVISOR_ROLE=reconcile-fast');

    try {
        $clock = app(ProcessClock::class);
        $daemon = new class implements ProcessDaemon
        {
            public int $ticks = 0;

            public function kind(): DaemonKind
            {
                return DaemonKind::Reconcile;
            }

            public function tick(?Closure $heartbeat = null): DaemonTick
            {
                $this->ticks++;

                return new DaemonTick(1);
            }

            public function delayMs(DaemonTick $last): int
            {
                return 0;
            }
        };

        $loop = new DaemonLoop(
            clock: $clock,
            heartbeats: app(DaemonHeartbeatRepository::class),
            policy: new DaemonPolicy(app('config'), maxTicks: 1),
            memoryUsage: static fn (): int => 0,
        );

        $instance = LedgerFixtures::uuid();
        expect($loop->run($daemon, $instance, static fn (): bool => false))->toBe(DaemonLoop::STOP_MAX_TICKS);

        $events = [];
        for ($i = 0; $i < 10; $i++) {
            $pkt = @stream_socket_recvfrom($server, 4096);
            if (! is_string($pkt) || $pkt === '') {
                break;
            }
            $decoded = json_decode($pkt, true, 16, JSON_THROW_ON_ERROR);
            expect($decoded['daemon'])->toBe('reconcile-fast')
                ->and($decoded['instance_id'])->toBe($instance->value)
                ->and($decoded['pid'])->toBeInt()->toBeGreaterThan(0);
            $events[] = $decoded['event'];
        }
        expect($events)->toBe(['ready', 'tick_start', 'tick_done', 'stopping']);

        // Fail-open when supervisor socket disappears.
        @fclose($server);
        $server = false;
        @unlink($sockPath);
        expect($loop->run($daemon, LedgerFixtures::uuid(), static fn (): bool => false))->toBe(DaemonLoop::STOP_MAX_TICKS);
    } finally {
        if ($previousSock === false) {
            putenv('AGELTO_SUPERVISOR_SOCK');
        } else {
            putenv('AGELTO_SUPERVISOR_SOCK='.$previousSock);
        }
        if ($previousRole === false) {
            putenv('AGELTO_SUPERVISOR_ROLE');
        } else {
            putenv('AGELTO_SUPERVISOR_ROLE='.$previousRole);
        }
        if (is_resource($server)) {
            @fclose($server);
        }
        @unlink($sockPath);
    }
});

test('DaemonReadiness::alive и --alive отличают Degraded (alive=0) от Down (alive=1), сохраняя --health=1 на Degraded', function (): void {
    $heartbeats = app(DaemonHeartbeatRepository::class);
    $readiness = app(DaemonReadiness::class);

    $this->artisan('process:daemon', ['daemon' => 'relay', '--alive' => true])
        ->expectsOutput('relay: down')
        ->assertExitCode(1);
    expect($readiness->isAlive(DaemonKind::Relay))->toBeFalse()
        ->and($readiness->alive())->toBeFalse();

    $instances = [];
    foreach (DaemonKind::activeKinds() as $kind) {
        $id = LedgerFixtures::uuid();
        $instances[$kind->value] = $id;
        $heartbeats->register($id, $kind);
    }
    expect($readiness->alive())->toBeTrue();

    $heartbeats->beat($instances['relay'], 'outbox_quarantined');
    expect($readiness->of(DaemonKind::Relay))->toBe(DaemonHealth::Degraded)
        ->and($readiness->isAlive(DaemonKind::Relay))->toBeTrue()
        ->and($readiness->alive())->toBeTrue()
        ->and($readiness->ready())->toBeFalse();

    $this->artisan('process:daemon', ['daemon' => 'relay', '--alive' => true])
        ->expectsOutput('relay: degraded')
        ->assertExitCode(0);
    $this->artisan('process:daemon', ['daemon' => 'relay', '--health' => true])
        ->expectsOutput('relay: degraded')
        ->assertExitCode(1);
});

test('CapacityWait не создаёт избыточных transitions, projection outbox сообщений и projection receipts', function (): void {
    ExecutionFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 5, 'max_running' => 1, 'low_watermark' => 4, 'refill_max' => 5],
        'acquisition.listing' => ['max_outstanding' => 5, 'max_running' => 1, 'low_watermark' => 4, 'refill_max' => 5],
    ]);
    $workA = ExecutionFixtures::listingWork();
    $workB = ExecutionFixtures::listingWork();
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(2);

    $works = app(WorkStoreRepository::class);
    expect($works->claim($workA, ExecutionFixtures::delivery($workA))->status)->toBe(ClaimStatus::Claimed);

    $projectionOutboxBefore = DB::table('prc_process_outbox')->where('kind', 'projection')->count();
    expect($works->claim($workB, new DeliveryGeneration(1))->status)->toBe(ClaimStatus::CapacityWait);

    expect(DB::table('prc_process_transitions')
        ->where('work_id', $workB->value->value)
        ->where('reason_code', 'capacity_wait')
        ->exists())->toBeFalse()
        ->and(DB::table('prc_process_outbox')->where('kind', 'projection')->count())->toBe($projectionOutboxBefore)
        ->and(DB::table('prc_process_outbox')->where('dedup_key', 'wake:'.$workB->value->value.':2')->exists())->toBeTrue();
});

test('process:diagnostics --json выводит валидный JSON без отправки Telegram-уведомления', function (): void {
    Http::fake();
    ['work' => $work] = ProjectionFixtures::workInRun();
    $stale = ProjectionFixtures::transition($work, 'ready');
    DB::table('prc_process_outbox')
        ->where('dedup_key', 'project:'.$stale->value)
        ->update(['available_at' => DB::raw("clock_timestamp() - interval '20 minutes'")]);

    expect(Artisan::call('process:diagnostics', ['--json' => true]))->toBe(0);
    $decoded = json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR);

    expect($decoded['status'])->toBe('alert')
        ->and($decoded['count'])->toBeGreaterThanOrEqual(1)
        ->and($decoded['findings'])->toHaveKey('stale_outbox')
        ->and($decoded)->toHaveKeys(['stage_queues', 'desktop_queue']);
    Http::assertNothingSent();
});

test('O1: process:diagnostics --json идемпотентен в режиме чтения, различает waiting_remote_job/storage_unavailable и разбивает desktop_queue по task_kind', function (): void {
    Http::fake();
    ['work' => $work] = ProjectionFixtures::workInRun();
    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'state' => 'deferred',
        'reason_code' => 'waiting_remote_job',
        'due_at' => DB::raw("clock_timestamp() + interval '5 minutes'"),
    ]);

    ['work' => $termWork] = ProjectionFixtures::workInRun();
    DB::table('prc_process_work')->where('id', $termWork->value->value)->update([
        'state' => 'cancelled',
        'reason_code' => 'operator_cancel',
    ]);
    $termTaskId = (string) Str::uuid();
    DB::table(SchemaTables::table('tasks'))->insert([
        'id' => $termTaskId,
        'consumer_key' => 'agelto:detail_part',
        'consumer_ref' => $termWork->value->value,
        'idempotency_key' => $termWork->value->value,
        'operation_kind' => 'fetch_text',
        'namespace' => 'eis',
        'target_url' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=1',
        'route_pool_key' => 'eis.audit',
        'allow_html' => true,
        'max_bytes' => 1048576,
        'status' => 'pending',
        'attempts' => 0,
        'created_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
        'updated_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
    ]);
    DB::table('prc_browsehub_task_links')->insert([
        'task_id' => $termTaskId,
        'work_id' => $termWork->value->value,
        'document_id' => null,
        'task_kind' => 'detail_part',
        'is_active' => true,
        'created_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
        'updated_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
    ]);

    expect(Artisan::call('process:diagnostics', ['--json' => true]))->toBe(0);
    $first = json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR);
    expect(Artisan::call('process:diagnostics', ['--json' => true]))->toBe(0);
    $second = json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR);

    expect($first['desktop_queue']['by_kind'])->toHaveKeys(['document', 'listing_csv', 'detail_part'])
        ->and($first['desktop_queue']['by_kind']['document']['pending'])->toBe(0)
        ->and($first['desktop_queue']['by_kind']['detail_part']['pending'])->toBe(1)
        ->and($first['desktop_queue']['by_kind']['detail_part']['terminal_owner_active'])->toBe(1)
        ->and($first['desktop_queue']['terminal_owner_active'])->toBe(1)
        ->and($first['findings'])->toHaveKey('desktop_terminal_owner_tasks')
        ->and($first['stage_queues']['listing']['status'])->toBe('waiting_remote_job')
        ->and($first['stage_queues']['listing']['waiting_remote_job_count'])->toBe(1)
        ->and($second['status'])->toBe($first['status'])
        ->and($second['desktop_queue']['terminal_owner_active'])->toBe(1);
    Http::assertNothingSent();
});

test('process:health-report --json включает sli.llm_health с актуальными счётчиками unknown и async ops', function (): void {
    $providerId = DB::table('llm_providers')->insertGetId([
        'code' => strtolower('p1-'.Str::random(6)),
        'driver' => 'agenthub',
        'transport_kind' => 'agenthub_gateway',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $accountId = 'acc-'.Str::random(6);
    $periodId = (string) Str::uuid();
    $logicalId = (string) Str::uuid();
    $physicalUnknownId = (string) Str::uuid();
    $physicalAsyncId = (string) Str::uuid();
    $resUnknownId = (string) Str::uuid();
    $resAsyncId = (string) Str::uuid();

    DB::table('llm_budget_accounts')->insert([
        'account_id' => $accountId, 'currency' => 'USD', 'hard_exposure_cap' => 100.0,
        'unknown_count_threshold' => 10, 'policy_actor' => 'test', 'policy_reason' => 'test',
    ]);
    DB::table('llm_budget_periods')->insert([
        'id' => $periodId, 'account_id' => $accountId, 'currency' => 'USD',
        'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(),
        'cap' => 1000.0, 'spent' => 0, 'reserved' => 0,
    ]);
    DB::table('llm_provider_requests')->insert([
        'logical_request_id' => $logicalId,
        'logical_key' => DB::raw("decode(repeat('aa', 32), 'hex')"),
        'recipe_hash' => DB::raw("decode(repeat('bb', 32), 'hex')"),
        'input_hash' => DB::raw("decode(repeat('cc', 32), 'hex')"),
        'purpose' => 'generate',
        'semantic_reask_ordinal' => 0,
        'replay_intent_id' => (string) Str::uuid(),
        'state' => 'sending',
        'request_epoch' => 1,
        'consumer_correlation_id' => 'corr-1',
        'context_json' => '{}',
        'context_schema_version' => 1,
        'max_physical_attempts' => 3,
    ]);
    DB::transaction(function () use ($providerId, $accountId, $periodId, $logicalId, $physicalUnknownId, $physicalAsyncId, $resUnknownId, $resAsyncId): void {
        DB::table('llm_provider_calls')->insert([
            [
                'physical_call_id' => $physicalUnknownId, 'logical_request_id' => $logicalId, 'ordinal' => 1,
                'provider_id' => $providerId, 'account_id' => $accountId, 'api_surface' => 'agenthub',
                'model' => 'gemini-2.5-pro', 'request_epoch' => 1, 'owner_attempt_id' => (string) Str::uuid(),
                'owner_work_generation' => 1, 'send_authorization_token' => (string) Str::uuid(),
                'send_claimed_at' => now(), 'usage_status' => 'unknown', 'cost_estimate' => 1.0,
                'receipt_id' => (string) Str::uuid(), 'receipt_state' => 'unknown', 'outcome' => 'unknown',
                'receipt_upload_key' => 'r1-'.Str::uuid(), 'receipt_disk' => 'local',
                'reservation_id' => $resUnknownId, 'wire_fingerprint' => DB::raw("decode(repeat('11', 32), 'hex')"),
            ],
            [
                'physical_call_id' => $physicalAsyncId, 'logical_request_id' => $logicalId, 'ordinal' => 2,
                'provider_id' => $providerId, 'account_id' => $accountId, 'api_surface' => 'agenthub',
                'model' => 'gemini-2.5-pro', 'request_epoch' => 1, 'owner_attempt_id' => (string) Str::uuid(),
                'owner_work_generation' => 1, 'send_authorization_token' => (string) Str::uuid(),
                'send_claimed_at' => now(), 'usage_status' => 'unknown', 'cost_estimate' => 1.0,
                'receipt_id' => (string) Str::uuid(), 'receipt_state' => 'pending', 'outcome' => null,
                'receipt_upload_key' => 'r2-'.Str::uuid(), 'receipt_disk' => 'local',
                'reservation_id' => $resAsyncId, 'wire_fingerprint' => DB::raw("decode(repeat('22', 32), 'hex')"),
            ],
        ]);
        DB::table('llm_budget_reservations')->insert([
            [
                'id' => $resUnknownId, 'operation_id' => $physicalUnknownId, 'period_id' => $periodId,
                'upper_bound' => 1.0, 'state' => 'reserved', 'pricing_snapshot' => '{}', 'pricing_snapshot_schema_version' => 1,
            ],
            [
                'id' => $resAsyncId, 'operation_id' => $physicalAsyncId, 'period_id' => $periodId,
                'upper_bound' => 1.0, 'state' => 'reserved', 'pricing_snapshot' => '{}', 'pricing_snapshot_schema_version' => 1,
            ],
        ]);
    });
    DB::table('llm_async_operations')->insert([
        'physical_call_id' => $physicalAsyncId, 'connection_id' => 'conn1', 'idempotency_key' => 'async-'.Str::uuid(),
        'request_sha256' => DB::raw("decode(repeat('33', 32), 'hex')"),
        'remote_status' => AsyncOperationStatus::Queued->value,
        'deadline_at' => now()->addMinutes(5),
        'last_error_code' => 'registration_pending',
    ]);

    expect(Artisan::call('process:health-report', ['--json' => true]))->toBe(0);
    $report = json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR);

    expect($report['sli']['llm_health'])->toBe([
        'unknown_calls' => 1,
        'active_async_ops' => 1,
        'registration_pending_ops' => 1,
        'recovery_expired_ops' => 0,
    ]);
});

test('config/cache.php ограничивает RateLimiter не-LRU store readiness при Redis cache', function (): void {
    $cacheConfig = require config_path('cache.php');

    expect($cacheConfig['limiter'])->toBe('array');

    putenv('CACHE_STORE=redis');
    putenv('CACHE_LIMITER_STORE');
    $prevEnv = $_ENV['CACHE_STORE'] ?? null;
    $prevServer = $_SERVER['CACHE_STORE'] ?? null;
    $prevLimiterEnv = $_ENV['CACHE_LIMITER_STORE'] ?? null;
    $prevLimiterServer = $_SERVER['CACHE_LIMITER_STORE'] ?? null;
    $_ENV['CACHE_STORE'] = 'redis';
    $_SERVER['CACHE_STORE'] = 'redis';
    unset($_ENV['CACHE_LIMITER_STORE'], $_SERVER['CACHE_LIMITER_STORE']);

    try {
        $prodConfig = require config_path('cache.php');
        expect($prodConfig['limiter'])->toBe('readiness');
    } finally {
        putenv('CACHE_STORE=array');
        putenv('CACHE_LIMITER_STORE=array');
        if ($prevEnv === null) {
            unset($_ENV['CACHE_STORE']);
        } else {
            $_ENV['CACHE_STORE'] = $prevEnv;
        }
        if ($prevServer === null) {
            unset($_SERVER['CACHE_STORE']);
        } else {
            $_SERVER['CACHE_STORE'] = $prevServer;
        }
        if ($prevLimiterEnv === null) {
            unset($_ENV['CACHE_LIMITER_STORE']);
        } else {
            $_ENV['CACHE_LIMITER_STORE'] = $prevLimiterEnv;
        }
        if ($prevLimiterServer === null) {
            unset($_SERVER['CACHE_LIMITER_STORE']);
        } else {
            $_SERVER['CACHE_LIMITER_STORE'] = $prevLimiterServer;
        }
    }
});

test('Desktop API отклоняет JSON с глубиной > 16 уровней с кодом 422', function (): void {
    $nested = 'leaf';
    for ($i = 0; $i < 18; $i++) {
        $nested = ['n' => $nested];
    }

    $response = $this->postJson('/api/desktop/v1/ack', ['payload' => $nested]);
    $response->assertStatus(422)
        ->assertJson(['error' => 'Invalid or excessively nested JSON payload.']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    // Valid shallow JSON passes depth guard and hits auth (401 without token).
    $this->postJson('/api/desktop/v1/ack', ['profile_name' => 'p-1', 'status' => 'applied'])
        ->assertStatus(401);
});

test('process:diagnostics сохраняет отчёт при сбое Horizon без повторного чтения очереди', function (): void {
    Http::fake();
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andThrow(new RuntimeException('Horizon temporarily offline'));
    $this->instance(SupervisorRepository::class, $supervisors);
    $heartbeats = app(DaemonHeartbeatRepository::class);
    $heartbeats->register(LedgerFixtures::uuid(), DaemonKind::Relay, 'redis_publish_failed');

    expect(Artisan::call('process:diagnostics', ['--json' => true]))->toBe(0);
    $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
    expect($report['status'])->toBe('alert')
        ->and($report['findings']['stage_queues'])->toContain('RuntimeException')
        ->and($report['findings']['daemon_unhealthy'])->toContain('relay=degraded', 'redis_publish_failed', 'feed=down')
        ->and($report['stage_queues'])->toBeNull()
        ->and($report['desktop_queue'])->toHaveKey('by_kind');
    Http::assertNothingSent();
});

test('process:diagnostics читает показатели каждой очереди один раз на отчёт', function (): void {
    Http::fake();
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([]);
    $this->instance(SupervisorRepository::class, $supervisors);
    $stages = $desktop = 0;
    DB::listen(static function (QueryExecuted $query) use (&$stages, &$desktop): void {
        if (str_contains($query->sql, 'AS oldest_due_age_seconds')) {
            $stages++;
        }
        if (str_contains($query->sql, 'AS avg_claims_completed')) {
            $desktop++;
        }
    });

    expect(Artisan::call('process:diagnostics', ['--json' => true]))->toBe(0)
        ->and([$stages, $desktop])->toBe([1, 1]);
    Http::assertNothingSent();
});

test('диагностика не засчитывает время ожидания удалённого результата как простой готовой работы', function (): void {
    $work = ExecutionFixtures::listingWork();
    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'state' => 'deferred', 'reason_code' => 'waiting_remote_job',
        'created_at' => DB::raw("clock_timestamp() - interval '1 day'"),
        'due_at' => DB::raw("clock_timestamp() - interval '1 second'"),
    ]);
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->twice()->andReturn([
        (object) ['status' => 'running', 'processes' => ['process_long:process-listing' => 1]],
    ]);
    $this->instance(SupervisorRepository::class, $supervisors);

    $queue = app(StageQueueInspector::class)->snapshot()['queues']['listing'];
    expect($queue['eligible_backlog'])->toBe(1)
        ->and($queue['waiting_remote_job_count'])->toBe(0)
        ->and($queue['oldest_eligible_age_seconds'])->toBeLessThan(30)
        ->and($queue['status'])->toBe('active_backlog');

    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'state' => 'admitted', 'reason_code' => null, 'due_at' => null,
        'dispatch_claim_until' => DB::raw("clock_timestamp() + interval '5 minutes'"),
        'updated_at' => DB::raw('clock_timestamp()'),
    ]);
    $admittedQueue = app(StageQueueInspector::class)->snapshot()['queues']['listing'];
    expect($admittedQueue['eligible_backlog'])->toBe(1)
        ->and($admittedQueue['oldest_eligible_age_seconds'])->toBeLessThan(30)
        ->and($admittedQueue['status'])->toBe('active_backlog');
});

test('диагностика называет конкретную очередь подтипа без воркера и не затрагивает скрининг', function (): void {
    $queues = ['process-ai', ...ExtractionQueueGroup::queues()];
    config(['process.queue_groups' => ['extraction' => ExtractionQueueGroup::class],
        'horizon.defaults.supervisor-process-ai.queue' => $queues]);
    $missing = array_pop($queues);
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([
        (object) ['status' => 'running', 'options' => ['connection' => 'process_ai'], 'processes' => array_fill_keys($queues, 1)],
    ]);
    $this->instance(SupervisorRepository::class, $supervisors);

    $snapshot = app(StageQueueInspector::class)->snapshot();
    expect($snapshot['queues']['extraction']['unconsumed_queues'])->toBe(['process_ai:'.$missing])
        ->and($snapshot['queues']['extraction']['has_active_consumer'])->toBeFalse()
        ->and($snapshot['findings']['stage_queue_extraction'])->toContain('process_ai:'.$missing)
        ->and($snapshot['findings'])->not->toHaveKey('stage_queue_screening');
});
