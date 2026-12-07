<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Llm\AsyncOperationStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Llm\Async\AsyncOperationRepository;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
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

test('терминальный remote_status не перезаписывается более поздним нетерминальным вебхуком с другим event_id', function (): void {
    $period = FinancialFixtures::reset();
    $secret = 'test-secret-terminal';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);

    [, , , , $authorized] = FinancialFixtures::authorized($period);
    $physical = $authorized->physicalCallId;
    $jobId = ProcessUuid::random()->value;
    app(AsyncOperationRepository::class)->create($physical, 'default', hash('sha256', 'req'), null, 540);
    DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
        'remote_job_id' => $jobId,
        'remote_status' => 'completed',
    ]);

    $eventId = ProcessUuid::random()->value;
    $body = json_encode([
        'event_id' => $eventId,
        'job_id' => $jobId,
        'status' => 'RUNNING',
    ], JSON_THROW_ON_ERROR);

    $headers = signedWebhookHeaders($body, $secret);
    $response = $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => $headers['X-AgentHub-Signature-256'],
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $response->assertStatus(200)->assertJson(['ok' => true]);
    $op = DB::table('llm_async_operations')->where('physical_call_id', $physical)->sole();
    expect($op->remote_status)->toBe('completed')
        ->and($op->last_webhook_event_id)->toBe($eventId);
});
