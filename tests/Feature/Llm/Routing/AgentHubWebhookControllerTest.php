<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\HandlerFaultEvidence;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWebhookController;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\WebhookBufferUnavailableException;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AgentHubReplay;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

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
    $body = AgentHubReplay::read('webhook.json');
    $jobId = AgentHubFixtures::JOB;
    $eventId = 'aaaaaaaa-1111-4111-8111-111111111111';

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

test('ранний подписанный вебхук до сохранения remote_job_id буферизуется и применяется при observe(QUEUED)', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-early-webhook';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $eventId = ProcessUuid::random()->value;

    $repo = app(AsyncOperationRepository::class);
    $repo->create($physical, 'default', hash('sha256', 'req'), null, 540);
    expect(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('remote_job_id'))->toBeNull();

    $body = json_encode([
        'event_id' => $eventId,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);

    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(202)->assertJson(['ok' => true, 'buffered' => true, 'work_woken' => false]);

    // Повторная доставка пока remote_job_id не сохранён распознаётся как duplicate.
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(200)->assertExactJson(['duplicate' => true]);

    // Submitter сохраняет 202 QUEUED ack: observe() применяет буферизованный терминальный статус и снимает задержку.
    $repo->observe($physical, new AsyncOperationAck($jobId, AsyncOperationStatus::Queued), 202, 45);

    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_job_id)->toBe($jobId)
        ->and($op->remote_status)->toBe('completed')
        ->and($op->last_webhook_event_id)->toBe($eventId)
        ->and(json_decode((string) $op->webhook_event_ids, true, flags: JSON_THROW_ON_ERROR))->toBe([$eventId])
        ->and((bool) DB::scalar('SELECT next_poll_at <= clock_timestamp() FROM llm_async_operations WHERE physical_call_id = ?', [$physical]))->toBeTrue();

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );

    $workRow = ExecutionFixtures::work($work);
    expect($workRow->state)->toBe('deferred')
        ->and($workRow->reason_code)->toBe('waiting_remote_job')
        ->and((bool) DB::scalar('SELECT due_at <= clock_timestamp() FROM prc_process_work WHERE id = ?', [$work->value->value]))->toBeTrue();

    app(FeederDaemon::class)->tick();

    expect(ExecutionFixtures::work($work)->state)->toBe('admitted');
});

test('targeted feeder_wake с work_id допускает пробуждённую работу раньше конкурирующих готовых кандидатов', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-targeted-wake';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, $window, , $authorized] = FinancialFixtures::authorized($period);

    // Создаём конкурирующую более приоритетную/раннюю работу на той же lane, что и целевая работа.
    $competitor = new WorkId(ProcessUuid::random());
    app(ProcessTransaction::class)->run(function () use ($competitor, $window): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $competitor,
            input: new ScreeningInput(
                $window->run->documentVersionId,
                LedgerFixtures::hash('competing-rep'),
                $window->run->recipe->hash,
            ),
            inputRevision: $window->run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 1,
            eventId: ProcessUuid::random(),
            projectionMessageId: ProcessUuid::random(),
        ));
    });
    DB::table('prc_process_work')->where('id', $competitor->value->value)->update([
        'created_at' => DB::raw("clock_timestamp() - interval '10 minutes'"),
    ]);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;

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

    // Ограничиваем lane до 1 слота, чтобы конкурирующая работа забрала бы слот без targeted wake.
    // Baseline sync демона применяет сохранённые настройки concurrency поверх config, поэтому
    // без них он оставляет ровно этот лимит.
    $limits = ['max_outstanding' => 1, 'max_running' => 1, 'low_watermark' => 0, 'refill_max' => 1];
    $lanes = config('process.lanes');
    foreach (['analysis', 'analysis.screening'] as $laneKey) {
        $lanes[$laneKey] = array_replace($lanes[$laneKey], $limits);
    }
    config(['process.lanes' => $lanes]);
    DB::table('prc_settings')->where('group', PipelineConcurrencySettings::group())->delete();
    DB::table('prc_process_lanes')->whereIn('lane_key', ['analysis', 'analysis.screening'])->update($limits);

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => true]);

    $wakePayload = json_decode((string) DB::table('prc_process_outbox')
        ->where('kind', 'feeder_wake')
        ->where('dedup_key', 'like', 'feed:work:'.$work->value->value.':%')
        ->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($wakePayload['work_id'] ?? null)->toBe($work->value->value);

    app(FeederDaemon::class)->tick();

    expect(ExecutionFixtures::work($work)->state)->toBe('admitted')
        ->and(ExecutionFixtures::work($competitor)->state)->toBe('ready');
});

test('терминальный вебхук во время посторонней отсрочки handler_fault не сбрасывает её due_at', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-handler-fault';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;

    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'running',
        'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
    ]);

    app(WorkFinalizer::class)->finishHandlerFault(
        $lease,
        new HandlerFaultEvidence(
            ContentHash::of('fault:v1:'.$work->value->value),
            RuntimeException::class,
        ),
    );
    DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->delete();

    $workBefore = ExecutionFixtures::work($work);
    expect($workBefore->state)->toBe('deferred')
        ->and($workBefore->reason_code)->toBe('handler_fault');
    $transitionsBefore = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count();

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(200)->assertExactJson(['ok' => true, 'work_woken' => false]);

    $workAfter = ExecutionFixtures::work($work);
    expect($workAfter->state)->toBe('deferred')
        ->and($workAfter->reason_code)->toBe('handler_fault')
        ->and($workAfter->due_at)->toBe($workBefore->due_at)
        ->and(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore)
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->exists())->toBeFalse()
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('remote_status'))->toBe('completed');
});

test('миграция переносит last_webhook_event_id и дедупликация не забывает события после > 64 доставок', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-unbounded-dedup';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $legacyEventId = ProcessUuid::random()->value;

    // Проверяем backfill миграции на строке с pre-existing last_webhook_event_id.
    $migration = require database_path('migrations/2026_12_08_100000_add_webhook_event_ids_to_llm_async_operations.php');
    $migration->down();

    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'running',
        'last_webhook_event_id' => $legacyEventId,
    ]);

    $migration->up();

    $seededIds = json_decode((string) DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('webhook_event_ids'), true, flags: JSON_THROW_ON_ERROR);
    expect($seededIds)->toBe([$legacyEventId]);

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );

    $send = function (string $eventId) use ($jobId, $secret) {
        $body = json_encode([
            'event_id' => $eventId,
            'job_id' => $jobId,
            'status' => 'COMPLETED',
        ], JSON_THROW_ON_ERROR);
        $headers = signedWebhookHeaders($body, $secret);

        return $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
            'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    };

    $events = [];
    for ($i = 0; $i < 70; $i++) {
        $id = ProcessUuid::random()->value;
        $events[] = $id;
        $send($id)->assertStatus(200)->assertJson(['ok' => true]);
    }

    // Ни до-миграционный legacyEventId, ни первое из 70 событий не должны быть вытеснены.
    $send($legacyEventId)->assertStatus(200)->assertExactJson(['duplicate' => true]);
    $send($events[0])->assertStatus(200)->assertExactJson(['duplicate' => true]);

    $storedIds = json_decode((string) DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('webhook_event_ids'), true, flags: JSON_THROW_ON_ERROR);
    expect($storedIds)->toHaveCount(71)
        ->and($storedIds)->toContain($legacyEventId)
        ->and($storedIds)->toContain($events[0])
        ->and($storedIds)->toContain($events[69]);
});

test('вебхук отклоняет тело больше 65536 байт с HTTP 413 до проверки подписи и декодирования JSON', function (): void {
    config(['llm.credentials.agenthub_webhook_secret' => 'test-secret-oversized']);
    $oversized = str_repeat('a', 65_537);
    $headers = signedWebhookHeaders($oversized, 'test-secret-oversized');

    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $oversized)->assertStatus(413)->assertJson(['error' => 'Webhook payload too large.']);

    // Даже без подписи превышение порога отсекается до проверки HMAC.
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $oversized)->assertStatus(413);
});

test('вебхук возвращает 503 с Retry-After: 5 при LockTimeoutException, RedisException и транзиентной ошибке БД', function (Closure $throwFailure): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-503';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [, , , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;

    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => AsyncOperationStatus::Running->value,
    ]);

    $failingWake = new class($throwFailure) implements AsyncOperationWake
    {
        public function __construct(private Closure $throwFailure) {}

        public function wakeForPhysicalCall(string $physicalCallId): bool
        {
            throw ($this->throwFailure)();
        }
    };

    app()->instance(AsyncOperationWake::class, $failingWake);

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);

    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $response->assertStatus(503)->assertHeader('Retry-After', '5');
})->with([
    'LockTimeoutException' => [static fn (): Throwable => new LockTimeoutException('lock busy')],
    'RedisException' => [static fn (): Throwable => new RedisException('Connection refused')],
    'WebhookBufferUnavailableException' => [static fn (): Throwable => new WebhookBufferUnavailableException('redis down')],
    'transient PDO 55P03' => [static function (): Throwable {
        $e = new PDOException('SQLSTATE[55P03]: lock timeout', 55);
        $e->errorInfo = ['55P03', 7, 'lock not available'];

        return $e;
    }],
    'transient PDO 57014' => [static function (): Throwable {
        $e = new PDOException('SQLSTATE[57014]: statement timeout', 57);
        $e->errorInfo = ['57014', 7, 'canceling statement due to statement timeout'];

        return $e;
    }],
]);

test('несогласованное соединение ControLlmOptions и default Process connection отвергается fail-closed', function (): void {
    $secret = 'test-secret-conn-mismatch';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    app()->instance(
        AgentHubWebhookController::class,
        new AgentHubWebhookController(
            operations: app(AsyncOperationRepository::class),
            wake: app(AsyncOperationWake::class),
            options: new ControLlmOptions(connection: 'other_db'),
        ),
    );

    $body = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => ProcessUuid::random()->value,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $headers = signedWebhookHeaders($body, $secret);

    $this->withoutExceptionHandling();
    expect(fn () => $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body))->toThrow(LogicException::class, 'AgentHub webhook requires ControLlm connection');
});

test('терминальный вебхук на blocked(provider_result_unknown) сдвигает provider_recovery_due_at, next_poll_at и recovery_attempts к немедленному захвату', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-agenthub-webhook-unknown-wake';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    $eventId = ProcessUuid::random()->value;

    $repo = app(AsyncOperationRepository::class);
    $repo->create($physical, 'default', hash('sha256', 'req-unknown-wake'), null, 540);
    DB::table('llm_async_operations')
        ->where('physical_call_id', $physical)
        ->update([
            'remote_job_id' => $jobId,
            'remote_status' => AsyncOperationStatus::Running->value,
            'poll_attempts' => 25,
            'next_poll_at' => DB::raw("clock_timestamp() + interval '45 minutes'"),
            'last_error_code' => 'recovery_ttl_expired',
        ]);

    app(PipelineRunStateRepository::class)->putCallInteraction(
        $physical,
        json_encode([
            'reference_file_ids' => ['11111111-1111-4111-8111-111111111111'],
            'recovery_attempts' => 5,
            'unknown_reason' => 'execution_timeout',
        ], JSON_THROW_ON_ERROR),
    );

    app(WorkFinalizer::class)->finish(
        $lease,
        new StageBlocked(BlockedReason::ProviderResultUnknown),
    );
    DB::table('prc_process_work')
        ->where('id', $work->value->value)
        ->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() + interval '45 minutes'")]);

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

    expect((bool) DB::scalar('SELECT provider_recovery_due_at <= clock_timestamp() FROM prc_process_work WHERE id = ?', [$work->value->value]))->toBeTrue()
        ->and((bool) DB::scalar('SELECT next_poll_at <= clock_timestamp() FROM llm_async_operations WHERE physical_call_id = ?', [$physical]))->toBeTrue()
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('last_error_code'))->toBeNull();

    $callState = json_decode((string) app(PipelineRunStateRepository::class)->getCallInteraction($physical), true, flags: JSON_THROW_ON_ERROR);
    expect($callState['recovery_attempts'] ?? null)->toBe(0)
        ->and($callState['reference_file_ids'] ?? null)->toBe(['11111111-1111-4111-8111-111111111111'])
        ->and($callState['unknown_reason'] ?? null)->toBe('execution_timeout');
});

test('подписанный connection_id привязывает доставку к одному подключению даже при совпадающих секретах', function (): void {
    $period = FinancialFixtures::reset();
    $vector = json_decode(file_get_contents(base_path('tests/Fixtures/agenthub-webhook.json')), true, flags: JSON_THROW_ON_ERROR);
    $sharedSecret = $vector['secret'];
    $body = $vector['body'];
    $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect(signedWebhookHeaders($body, $sharedSecret, $vector['timestamp'])['X-AgentHub-Signature-256'])->toBe($vector['signature']);
    config([
        'llm.agenthub.connections.alpha' => [
            'origin' => 'http://agenthub-alpha:8080',
            'credential_key' => 'agenthub_alpha',
            'webhook_secret_key' => 'shared_hook_secret',
            'webhook_require_signed_connection' => true,
            'budget_account' => 'agenthub-alpha',
        ],
        'llm.agenthub.connections.beta' => [
            'origin' => 'http://agenthub-beta:8080',
            'credential_key' => 'agenthub_beta',
            'webhook_secret_key' => 'shared_hook_secret',
            'webhook_require_signed_connection' => true,
            'budget_account' => 'agenthub-beta',
        ],
        'llm.credentials.shared_hook_secret' => $sharedSecret,
    ]);

    [$work, $lease, , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = $payload['job_id'];
    $eventId = $payload['event_id'];

    app(AsyncOperationRepository::class)->create($physical, 'alpha', hash('sha256', 'req-conn-bind'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => AsyncOperationStatus::Running->value,
        'next_poll_at' => DB::raw("clock_timestamp() + interval '45 seconds'"),
    ]);
    app(WorkFinalizer::class)->finish(
        $lease,
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+45 seconds'))),
    );

    $sig = signedWebhookHeaders($body, $sharedSecret)['X-AgentHub-Signature-256'];

    // Доставка события alpha на beta с тем же секретом отклоняется до любых записей и пробуждений.
    $this->call('POST', '/api/agenthub/v1/webhook?connection=beta', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $sig,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertStatus(401);

    $opAfterReject = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($opAfterReject->webhook_received_at)->toBeNull()
        ->and($opAfterReject->last_webhook_event_id)->toBeNull()
        ->and(ExecutionFixtures::work($work)->state)->toBe('deferred');

    // После отказа корректная доставка на alpha принимается штатно.
    $this->call('POST', '/api/agenthub/v1/webhook?connection=alpha', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $sig,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => true]);

    // В строгом режиме старый формат без connection_id отклоняется.
    $legacyBody = json_encode([
        'event_id' => ProcessUuid::random()->value,
        'job_id' => $jobId,
        'status' => 'COMPLETED',
    ], JSON_THROW_ON_ERROR);
    $legacySig = signedWebhookHeaders($legacyBody, $sharedSecret)['X-AgentHub-Signature-256'];
    $this->call('POST', '/api/agenthub/v1/webhook?connection=alpha', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $legacySig,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $legacyBody)->assertStatus(401);

    // В переходном режиме (webhook_require_signed_connection=false) legacy-формат допускается.
    config(['llm.agenthub.connections.alpha.webhook_require_signed_connection' => false]);
    $this->call('POST', '/api/agenthub/v1/webhook?connection=alpha', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $legacySig,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $legacyBody)->assertStatus(200);
});

test('вебхук различает неявный/явный default и отклоняет пустой, составной, массивный и невалидный connection_id', function (string $query, ?string $payloadConnection, int $expectedStatus): void {
    $secret = 'test-default-connection-secret';
    config([
        'llm.agenthub.connections.default.webhook_secret_key' => 'agenthub_webhook_secret',
        'llm.agenthub.connections.default.webhook_require_signed_connection' => false,
        'llm.credentials.agenthub_webhook_secret' => $secret,
    ]);

    $payload = [
        'event_id' => ProcessUuid::random()->value,
        'job_id' => ProcessUuid::random()->value,
        'status' => 'COMPLETED',
    ];
    if ($payloadConnection !== null) {
        $payload['connection_id'] = $payloadConnection;
    }
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $sig = signedWebhookHeaders($body, $secret)['X-AgentHub-Signature-256'];

    $this->call('POST', '/api/agenthub/v1/webhook'.$query, [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $sig,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertStatus($expectedStatus);
})->with([
    'implicit default without field' => ['', null, 200],
    'implicit default with matching field' => ['', 'default', 200],
    'explicit default with matching field' => ['?connection=default', 'default', 200],
    'duplicate' => ['?connection=other&connection=default', 'default', 401],
    'duplicate encoded key' => ['?connection=default&%63onnection=default', 'default', 401],
    'array then scalar' => ['?connection[]=other&connection=default', 'default', 401],
    'surrounding spaces' => ['?connection=%20default+', 'default', 401],
    'uppercase' => ['?connection=DEFAULT', 'default', 401],
    'long' => ['?connection='.str_repeat('d', 65), 'default', 401],
    'newline' => ['?connection=default%0A', 'default', 401],
    'empty query connection' => ['?connection=', 'default', 401],
    'composite query connection' => ['?connection=default,other', 'default', 401],
    'array query connection' => ['?connection[]=default', 'default', 401],
    'empty payload connection_id' => ['?connection=default', '', 401],
    'mismatched payload connection_id' => ['?connection=default', 'other', 401],
    'unknown query connection' => ['?connection=unknown_conn', 'unknown_conn', 401],
]);

test('вебхук проверяет подписанное подключение до статуса и не допускает подмену тела', function (): void {
    $secret = 'test-order-secret';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);
    $body = '{"connection_id":"other","status":"INVALID"}';
    $headers = ['HTTP_X_AGENTHUB_SIGNATURE_256' => signedWebhookHeaders($body, $secret)['X-AgentHub-Signature-256']];
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $body)
        ->assertStatus(401)->assertJson(['error' => 'Webhook connection mismatch.']);
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, str_replace('other', 'default', $body))
        ->assertStatus(401)->assertJson(['error' => 'Invalid webhook signature.']);
    expect(AgentHubWebhookController::requireSignedConnection('unknown'))->toBeTrue()
        ->and(AgentHubWebhookController::isValidConnectionId(str_repeat('a', 64)))->toBeTrue()
        ->and(AgentHubWebhookController::isValidConnectionId(str_repeat('a', 65)))->toBeFalse();
});
