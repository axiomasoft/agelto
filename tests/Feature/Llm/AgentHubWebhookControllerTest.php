<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Llm\AsyncOperationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Llm\Async\AsyncOperationRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

function signedWebhookHeaders(string $body, string $secret, ?int $timestamp = null): array
{
    $ts = $timestamp ?? time();
    $v1 = hash_hmac('sha256', $ts.'.'.$body, $secret);

    return [
        'X-AgentHub-Signature-256' => "t={$ts},v1={$v1}",
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
    ];
}

test('валидный HMAC-SHA256 вебхук обновляет llm_async_operations, переводит deferred work в ready и публикует feeder_wake', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-agenthub-webhook-secret-hex';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $eventId = ProcessUuid::random()->value;

    $repo = app(AsyncOperationRepository::class);
    $repo->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')
        ->where('physical_call_id', $physical)
        ->update([
            'remote_job_id' => $jobId,
            'remote_status' => AsyncOperationStatus::Running->value,
            'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
        ]);

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );
    expect(ExecutionFixtures::work($work)->state)->toBe('deferred');

    $transitionsBefore = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count();
    $body = json_encode([
        'event_id' => $eventId,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);

    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => signedWebhookHeaders($body, $secret)['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body);

    $response->assertStatus(200)
        ->assertJson(['ok' => true, 'work_woken' => true]);

    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_status)->toBe('completed')
        ->and($op->webhook_received_at)->not->toBeNull()
        ->and($op->last_webhook_event_id)->toBe($eventId)
        ->and((bool) DB::scalar('SELECT next_poll_at <= clock_timestamp() FROM llm_async_operations WHERE physical_call_id = ?', [$physical]))->toBeTrue();

    $workRow = ExecutionFixtures::work($work);
    expect($workRow->state)->toBe('ready')
        ->and($workRow->due_at)->toBeNull()
        ->and($workRow->reason_code)->toBeNull();

    expect(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore + 1)
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->whereNull('published_at')->exists())->toBeTrue();

    // Повторная доставка того же event_id обрабатывается идемпотентно без повторных переходов.
    $duplicate = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => signedWebhookHeaders($body, $secret)['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body);

    $duplicate->assertStatus(200)
        ->assertJson(['duplicate' => true]);
    expect(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore + 1);
});

test('неизвестный job_id при валидной подписи возвращает 200 ignored', function (): void {
    config(['llm.credentials.agenthub_webhook_secret' => 'test-secret']);
    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => ProcessUuid::random()->value,
        'status' => 'FAILED',
    ], JSON_THROW_ON_ERROR);

    $headers = signedWebhookHeaders($body, 'test-secret');
    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $response->assertStatus(200)->assertJson(['ignored' => true]);
});

test('вебхук отклоняет отсутствующую, невалидную и просроченную подпись с кодом 401 fail-closed', function (string $case): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-strict';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, , , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'running',
    ]);

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);

    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($case === 'bad_hmac') {
        $server['HTTP_X_AGENTHUB_SIGNATURE_256'] = 't='.time().',v1='.str_repeat('a', 64);
    } elseif ($case === 'expired_old') {
        $server['HTTP_X_AGENTHUB_SIGNATURE_256'] = signedWebhookHeaders($body, $secret, time() - 301)['X-AgentHub-Signature-256'];
    } elseif ($case === 'expired_future') {
        $server['HTTP_X_AGENTHUB_SIGNATURE_256'] = signedWebhookHeaders($body, $secret, time() + 301)['X-AgentHub-Signature-256'];
    } elseif ($case === 'malformed') {
        $server['HTTP_X_AGENTHUB_SIGNATURE_256'] = 'invalid-header-format';
    } elseif ($case === 'empty_secret') {
        config(['llm.credentials.agenthub_webhook_secret' => '']);
        $server['HTTP_X_AGENTHUB_SIGNATURE_256'] = signedWebhookHeaders($body, $secret)['X-AgentHub-Signature-256'];
    }

    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], $server, $body);
    $response->assertStatus(401);

    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_status)->toBe('running')
        ->and($op->webhook_received_at)->toBeNull()
        ->and($op->last_webhook_event_id)->toBeNull();
})->with(['missing_header', 'bad_hmac', 'expired_old', 'expired_future', 'malformed', 'empty_secret']);

test('нетерминальный подписанный вебхук RUNNING или QUEUED игнорируется с HTTP 200 без пробуждения работы', function (string $status): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-non-terminal';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'queued',
        'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
    ]);

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );
    DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->delete();
    $transitionsBefore = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count();
    $dueBefore = ExecutionFixtures::work($work)->due_at;

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => $status,
    ], JSON_THROW_ON_ERROR);

    $headers = signedWebhookHeaders($body, $secret);
    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $response->assertStatus(200)->assertExactJson(['ignored' => true]);

    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_status)->toBe('queued')
        ->and($op->webhook_received_at)->toBeNull()
        ->and($op->last_webhook_event_id)->toBeNull()
        ->and(json_decode((string) $op->webhook_event_ids, true, flags: JSON_THROW_ON_ERROR))->toBe([]);

    $workRow = ExecutionFixtures::work($work);
    expect($workRow->state)->toBe('deferred')
        ->and($workRow->due_at)->toBe($dueBefore)
        ->and(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore)
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->exists())->toBeFalse();
})->with(['QUEUED', 'RUNNING']);

test('чередующаяся повторная доставка вебхуков A -> B -> retry A отбрасывает retry A без повторного пробуждения', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-multi-dedup';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $eventA = ProcessUuid::random()->value;
    $eventB = ProcessUuid::random()->value;

    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'running',
        'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
    ]);

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );
    $transitionsBefore = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count();

    $send = function (string $eventId, string $status) use ($jobId, $secret) {
        $body = json_encode([
            'event_id' => $eventId,
            'job_id' => $jobId,
            'status' => $status,
        ], JSON_THROW_ON_ERROR);
        $headers = signedWebhookHeaders($body, $secret);

        return $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
            'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    };

    $send($eventA, 'COMPLETED')->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => true]);
    $send($eventB, 'FAILED')->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => false]);
    $send($eventA, 'COMPLETED')->assertStatus(200)->assertExactJson(['duplicate' => true]);

    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_status)->toBe('completed')
        ->and($op->last_webhook_event_id)->toBe($eventB)
        ->and(json_decode((string) $op->webhook_event_ids, true, flags: JSON_THROW_ON_ERROR))->toBe([$eventA, $eventB])
        ->and(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore + 1);
});

test('гонка терминального вебхука и фиксации waiting_remote_job корректно будит работу при обоих порядках', function (string $ordering): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-race';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $eventId = ProcessUuid::random()->value;

    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'running',
        'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
    ]);

    $lane = app(ProcessPolicy::class)->parentLane(StageCode::Screening);

    // Эмулируем уже опубликованный lane-wide feeder_wake в том же 5-секундном bucket.
    DB::transaction(function () use ($lane): void {
        app(OutboxRepository::class)->enqueueFeederWake(ProcessUuid::random(), $lane);
    });
    DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->update(['published_at' => DB::raw('clock_timestamp()')]);

    $body = json_encode([
        'event_id' => $eventId,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);
    $deliverWebhook = fn () => $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $deferWork = fn () => app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );

    if ($ordering === 'webhook_before_defer') {
        $deliverWebhook()->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => false]);
        $deferWork();

        $workRow = ExecutionFixtures::work($work);
        expect($workRow->state)->toBe('deferred')
            ->and($workRow->reason_code)->toBe('waiting_remote_job')
            ->and((bool) DB::scalar('SELECT due_at <= clock_timestamp() FROM prc_process_work WHERE id = ?', [$work->value->value]))->toBeTrue();
    } else {
        $deferWork();
        $deliverWebhook()->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => true]);

        $workRow = ExecutionFixtures::work($work);
        expect($workRow->state)->toBe('ready')
            ->and($workRow->due_at)->toBeNull();
    }

    // Non-coalescing wake не поглощён опубликованным 5-секундным lane-wide feeder_wake и допускает работу через FeederDaemon.
    expect(DB::table('prc_process_outbox')
        ->where('kind', 'feeder_wake')
        ->where('dedup_key', 'like', 'feed:work:'.$work->value->value.':%')
        ->whereNull('published_at')
        ->exists())->toBeTrue();

    app(FeederDaemon::class)->tick();

    expect(ExecutionFixtures::work($work)->state)->toBe('admitted')
        ->and(DB::table('prc_process_outbox')->where('kind', 'work_wake')->where('payload->work_id', $work->value->value)->whereNull('published_at')->exists())->toBeTrue();
})->with(['webhook_before_defer', 'webhook_after_defer']);
