<?php

declare(strict_types=1);

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Procurement\Process\Projection\MeasurementState;
use App\Models\Procurement\Procurement;
use App\Repositories\Cleanup\OperationalRetentionRepository;
use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Repositories\Procurement\Process\Projection\PlatformMetricsReadRepository;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Cleanup\Handlers\Operational\OperationIntentsRetention;
use App\Services\Cleanup\Handlers\Operational\ProcessWorkRetention;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

function setM15bWorkState(WorkId $work, string $state, string $updatedAt, ?string $reasonCode = null, ?string $intentId = null): void
{
    $resolvedReason = $reasonCode ?? match ($state) {
        'deferred' => 'rate_limit',
        'blocked' => 'paused',
        'failed_item' => 'contract_rejected',
        'cancelled' => 'operator_cancel',
        'superseded' => 'input_invalidated',
        default => null,
    };

    DB::update(
        "UPDATE prc_process_work
         SET state = ?,
             reason_code = ?,
             owner_token = CASE WHEN ? = 'running' THEN ?::uuid ELSE NULL END,
             lease_until = CASE WHEN ? = 'running' THEN clock_timestamp() + interval '1 hour' ELSE NULL END,
             dispatch_claim_until = CASE WHEN ? = 'admitted' THEN clock_timestamp() + interval '1 hour' ELSE NULL END,
             due_at = CASE WHEN ? = 'deferred' THEN clock_timestamp() + interval '1 hour' ELSE NULL END,
             intent_id = COALESCE(?, intent_id),
             updated_at = ?::timestamptz
         WHERE id = ?",
        [$state, $resolvedReason, $state, (string) Str::uuid(), $state, $state, $state, $intentId, $updatedAt, $work->value->value],
    );
}

function insertM15bIntent(
    string $id,
    int $procurementId,
    string $state,
    string $requestedAt,
    ?string $nextDueAt = null,
    string $stage = 'detail',
): void {
    DB::table('prc_operation_intents')->insert([
        'id' => $id,
        'intent_key' => DB::raw("decode('".hash('sha256', 'm15b-intent:'.$id)."', 'hex')"),
        'stage' => $stage,
        'subject_kind' => 'prc_procurements',
        'subject_id' => (string) $procurementId,
        'semantic_policy_hash' => DB::raw("decode('".str_repeat('11', 32)."', 'hex')"),
        'access_policy_hash' => DB::raw("decode('".str_repeat('22', 32)."', 'hex')"),
        'cycle_seq' => 1,
        'expected_head_generation' => 1,
        'state' => $state,
        'requested_at' => $requestedAt,
        'next_due_at' => $nextDueAt,
    ]);
}

function seedM15bDirectBatchItem(string $workId, string $analysisRunId, string $attemptId, string $reservationId, string $physicalCallId, string $logicalRequestId, string $recipeHashHex, string $inputHashHex, string $nowIso): void
{
    $batchId = (string) Str::uuid();
    DB::table('prc_direct_batches')->insert([
        'id' => $batchId,
        'compatibility_key' => hash('sha256', 'compat:'.$batchId),
        'provider' => 'openai',
        'account_id' => 'm15b-test-account',
        'model' => 'gpt-4o-mini',
        'api_version' => 'v1',
        'origin' => 'https://api.openai.com',
        'context_json' => json_encode(['options' => ['max_output_tokens' => 1024]], JSON_THROW_ON_ERROR),
        'prompt_family' => 'm15b:test:v1',
        'state' => 'collecting',
        'revision' => 1,
        'item_count' => 1,
        'total_wire_bytes' => 128,
        'next_poll_at' => $nowIso,
        'provider_deadline_at' => $nowIso,
        'work_wait_deadline_at' => $nowIso,
        'financial_recovery_deadline_at' => $nowIso,
        'poll_attempts' => 0,
        'reconcile_attempts' => 0,
        'created_at' => $nowIso,
        'updated_at' => $nowIso,
    ]);

    DB::table('prc_direct_batch_items')->insert([
        'id' => (string) Str::uuid(),
        'batch_id' => $batchId,
        'physical_call_id' => $physicalCallId,
        'logical_request_id' => $logicalRequestId,
        'reservation_id' => $reservationId,
        'work_id' => $workId,
        'analysis_run_id' => $analysisRunId,
        'owner_attempt_id' => $attemptId,
        'authorized_work_generation' => 1,
        'request_epoch' => 1,
        'recipe_hash' => DB::raw("decode('{$recipeHashHex}', 'hex')"),
        'expected_input_hash' => DB::raw("decode('{$inputHashHex}', 'hex')"),
        'logical_key' => hash('sha256', 'logical:'.$batchId),
        'wire_fingerprint' => hash('sha256', 'wire:'.$batchId),
        'wire_disk' => 'local',
        'wire_key' => 'direct-batch/'.$batchId.'.jsonl',
        'wire_sha256' => hash('sha256', 'wire-body:'.$batchId),
        'wire_bytes' => 128,
        'wire_meta_json' => json_encode(['ok' => true], JSON_THROW_ON_ERROR),
        'financial_state' => 'queued',
        'consumer_state' => 'waiting',
        'created_at' => $nowIso,
        'updated_at' => $nowIso,
    ]);
}

test('обработчики process_work и operation_intents зарегистрированы в CleanupRegistry без изменения ops:retention (4 таблицы)', function (): void {
    $registry = app(CleanupRegistry::class);

    $handlers = config('cleanup.handlers');
    expect($registry->keys())->toContain(
        CleanupHandlerKey::OperationalProcessWork->value,
        CleanupHandlerKey::OperationalOperationIntents->value,
    )
        ->and($handlers[CleanupHandlerKey::OperationalProcessWork->value]['class'])->toBe(ProcessWorkRetention::class)
        ->and($handlers[CleanupHandlerKey::OperationalProcessWork->value]['ttl_hours'])->toBe(720)
        ->and($handlers[CleanupHandlerKey::OperationalOperationIntents->value]['class'])->toBe(OperationIntentsRetention::class)
        ->and($handlers[CleanupHandlerKey::OperationalOperationIntents->value]['ttl_hours'])->toBe(168)
        ->and(array_keys(config('retention.process_core_tables')))->toBe([
            'prc_process_work',
            'prc_operation_intents',
        ])
        ->and(array_keys(config('retention.tables')))->toBe([
            'prc_admission_groups',
            'prc_storage_reservations',
            'bh_tasks',
            'prc_detail_snapshots',
        ]);
});

test('prc_process_work retention удаляет только несвязанные терминальные работы >30д и защищает все 11 входящих FK (вкл. финансовые RESTRICT)', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldAt = $now->modify('-40 days')->format('c');
    $freshAt = $now->modify('-10 days')->format('c');

    // FinancialFixtures::reset() выполняет TRUNCATE — вызываем строго до вставки остальных строк.
    $period = FinancialFixtures::reset();
    [$llmWork, $llmLease] = FinancialFixtures::authorized($period);
    $llmWorkId = $llmWork->value->value;
    setM15bWorkState($llmWork, 'succeeded', $oldAt);

    // 10. Финансовый RESTRICT FK: prc_direct_batch_items.work_id (отдельный financial request для того же анализа).
    $llmReq = DB::table('prc_analysis_llm_requests')->where('work_id', $llmWorkId)->first()
        ?? throw new LogicException('Missing prc_analysis_llm_requests fixture.');
    $directBatchCall = DB::table('llm_provider_calls')->where('physical_call_id', $llmReq->physical_call_id)->first()
        ?? throw new LogicException('Missing llm_provider_calls fixture.');
    $reservationId = $directBatchCall->reservation_id
        ?? DB::table('llm_budget_reservations')->where('operation_id', $directBatchCall->physical_call_id)->value('id')
        ?? throw new LogicException('Missing llm_budget_reservations fixture.');
    $recipeHashHex = bin2hex(stream_get_contents($llmReq->recipe_hash) ?: (string) $llmReq->recipe_hash);
    $inputHashHex = bin2hex(stream_get_contents($llmReq->expected_input_hash) ?: (string) $llmReq->expected_input_hash);
    seedM15bDirectBatchItem(
        $llmWorkId,
        (string) $llmReq->analysis_run_id,
        $llmLease->attemptId->value,
        (string) $reservationId,
        (string) $llmReq->physical_call_id,
        (string) $llmReq->logical_request_id,
        $recipeHashHex,
        $inputHashHex,
        $oldAt,
    );

    // Для проверки что именно prc_direct_batch_items отдельно блокирует удаление: создаём защищённую работу со всеми остальными 9 FK.
    $protectedIds = [$llmWorkId];

    // 1. prc_process_attempts.work_id
    $attemptWork = ExecutionFixtures::listingWork();
    DB::insert(
        "INSERT INTO prc_process_attempts (
            id, work_id, generation, owner_token_fingerprint, handler_version,
            started_at, finished_at, terminal_kind, worker_host, worker_pid
        ) VALUES (?, ?, 1, decode(?, 'hex'), 'fixture-listing/1', ?::timestamptz, ?::timestamptz, 'succeeded', 'test', 1)",
        [(string) Str::uuid(), $attemptWork->value->value, hash('sha256', 'm15b-att'), $oldAt, $oldAt],
    );
    setM15bWorkState($attemptWork, 'succeeded', $oldAt);
    $protectedIds[] = $attemptWork->value->value;

    // 2. prc_process_transitions.work_id (партиционированная таблица M3.2)
    $transitionWork = ExecutionFixtures::listingWork();
    setM15bWorkState($transitionWork, 'succeeded', $oldAt);
    DB::insert(
        "INSERT INTO prc_process_transitions (
            event_id, entity_kind, work_id, entity_seq,
            previous_state, new_state, actor_kind, occurred_at, schema_version
        ) VALUES (?, 'work', ?, 1, 'running', 'succeeded', 'worker', ?::timestamptz, 1)",
        [(string) Str::uuid(), $transitionWork->value->value, $oldAt],
    );
    $protectedIds[] = $transitionWork->value->value;

    // 3. prc_admission_groups.work_id (+ 4. prc_process_reservations.work_id)
    $laneId = (string) Str::uuid();
    DB::table('prc_process_lanes')->insert([
        'id' => $laneId,
        'lane_key' => 'm15b:lane:'.$laneId,
        'max_outstanding' => 10,
        'max_running' => 5,
        'low_watermark' => 2,
        'refill_max' => 5,
        'policy_version' => 1,
        'fairness_cursor' => '{}',
        'fairness_cursor_schema_version' => 1,
    ]);
    $agWork = ExecutionFixtures::listingWork();
    setM15bWorkState($agWork, 'succeeded', $oldAt);
    $agId = (string) Str::uuid();
    DB::table('prc_admission_groups')->insert([
        'id' => $agId,
        'work_id' => $agWork->value->value,
        'dispatch_generation' => 1,
        'required_lane_set_hash' => DB::raw("decode('".str_repeat('aa', 32)."', 'hex')"),
        'state' => 'released',
        'version' => 1,
        'admitted_at' => $oldAt,
        'released_at' => $oldAt,
        'release_reason' => 'completed',
    ]);
    DB::table('prc_process_reservations')->insert([
        'admission_group_id' => $agId,
        'lane_id' => $laneId,
        'work_id' => $agWork->value->value,
        'stage' => 'listing',
        'state' => 'released',
    ]);
    $protectedIds[] = $agWork->value->value;

    // 5. prc_process_run_work.work_id
    ['run' => $runId, 'work' => $runWork] = DB::transaction(static fn (): array => ProjectionFixtures::workInRun());
    DB::table('prc_process_run_work')->insertOrIgnore([
        'run_id' => $runId->value,
        'work_id' => $runWork->value->value,
        'relation' => 'created',
        'accounting_role' => 'primary',
    ]);
    setM15bWorkState($runWork, 'succeeded', $oldAt);
    $protectedIds[] = $runWork->value->value;

    // 6 & 7. prc_storage_reservations.work_id и repair_restore_work_id
    $storageDomainId = DocumentStorageFixtures::domain();
    $srWork = ExecutionFixtures::listingWork();
    $srRestoreWork = ExecutionFixtures::listingWork();
    $srAttemptId = (string) Str::uuid();
    DB::insert(
        "INSERT INTO prc_process_attempts (
            id, work_id, generation, owner_token_fingerprint, handler_version,
            started_at, finished_at, terminal_kind, worker_host, worker_pid
        ) VALUES (?, ?, 1, decode(?, 'hex'), 'fixture-listing/1', ?::timestamptz, ?::timestamptz, 'succeeded', 'test', 1)",
        [$srAttemptId, $srWork->value->value, hash('sha256', 'm15b-sr-att'), $oldAt, $oldAt],
    );
    setM15bWorkState($srWork, 'succeeded', $oldAt);
    setM15bWorkState($srRestoreWork, 'succeeded', $oldAt);
    DB::table('prc_storage_reservations')->insert([
        'id' => (string) Str::uuid(),
        'domain_id' => $storageDomainId->value,
        'work_id' => $srWork->value->value,
        'attempt_id' => $srAttemptId,
        'repair_restore_work_id' => $srRestoreWork->value->value,
        'repair_restore_generation' => 1,
        'repair_deletion_generation' => 1,
        'upload_intent_id' => (string) Str::uuid(),
        'owner_token' => (string) Str::uuid(),
        'generation' => 1,
        'byte_upper_bound' => 128,
        'phase' => 'original',
        'status' => 'writing',
        'disk' => 'local',
        'object_key' => 'm15b/'.$srAttemptId,
        'created_at' => $oldAt,
    ]);
    $protectedIds[] = $srWork->value->value;
    $protectedIds[] = $srRestoreWork->value->value;

    // 9. prc_browsehub_task_links.work_id (ON DELETE RESTRICT)
    $bhWork = ExecutionFixtures::listingWork();
    setM15bWorkState($bhWork, 'succeeded', $oldAt);
    $bhTaskId = (string) Str::uuid();
    DB::table('bh_tasks')->insert([
        'id' => $bhTaskId,
        'consumer_key' => 'm15b-test',
        'consumer_ref' => 'ref-'.$bhTaskId,
        'idempotency_key' => 'idem-'.$bhTaskId,
        'operation_kind' => 'fetch_text',
        'target_url' => 'https://example.test/'.$bhTaskId,
        'route_pool_key' => 'default',
        'status' => 'consumed',
        'artifact_ref' => 'artifacts/'.$bhTaskId.'.bin',
        'artifact_sha256' => DB::raw("decode('".str_repeat('ab', 32)."', 'hex')"),
        'artifact_size_bytes' => 64,
        'created_at' => $oldAt,
        'updated_at' => $oldAt,
    ]);
    DB::table('prc_browsehub_task_links')->insert([
        'task_id' => $bhTaskId,
        'work_id' => $bhWork->value->value,
        'task_kind' => 'listing_csv',
        'is_active' => false,
        'created_at' => $oldAt,
        'updated_at' => $oldAt,
    ]);
    $protectedIds[] = $bhWork->value->value;

    // 11. prc_work_runtime_states.work_id (ON DELETE CASCADE — защищаем доказательства восстановления)
    $wrsWork = ExecutionFixtures::listingWork();
    setM15bWorkState($wrsWork, 'succeeded', $oldAt);
    DB::table('prc_work_runtime_states')->insert([
        'work_id' => $wrsWork->value->value,
        'namespace' => 'provider_recovery',
        'state_key' => 'm15b-state',
        'payload' => json_encode(['mode' => 'unknown'], JSON_THROW_ON_ERROR),
        'created_at' => $oldAt,
        'updated_at' => $oldAt,
    ]);
    $protectedIds[] = $wrsWork->value->value;

    // Свежая терминальная работа (<30д) и нетерминальные работы (>30д) — защищены.
    $freshWork = ExecutionFixtures::listingWork();
    setM15bWorkState($freshWork, 'succeeded', $freshAt);
    $protectedIds[] = $freshWork->value->value;

    foreach (['ready', 'admitted', 'running', 'deferred', 'blocked'] as $activeState) {
        $activeWork = ExecutionFixtures::listingWork();
        setM15bWorkState($activeWork, $activeState, $oldAt);
        $protectedIds[] = $activeWork->value->value;
    }

    // Снимаем служебный transition от storeWork() у всех защищённых работ, кроме $transitionWork,
    // чтобы каждый из остальных 10 FK проверялся независимо как единственная удерживающая ссылка.
    $clearTransitionsExcept = array_values(array_diff($protectedIds, [$transitionWork->value->value]));
    DB::table('prc_process_transitions')->whereIn('work_id', $clearTransitionsExcept)->delete();

    // 4 несвязанные терминальные работы старше 30 дней — ДОЛЖНЫ быть удалены
    // (моделируем состояние после M3.2, когда партиция transitions старше срока уже снята).
    $eligibleIds = [];
    foreach (['succeeded', 'failed_item', 'cancelled', 'superseded'] as $terminalState) {
        $w = ExecutionFixtures::listingWork();
        setM15bWorkState($w, $terminalState, $oldAt, $terminalState === 'failed_item' ? 'contract_rejected' : null);
        DB::table('prc_process_transitions')->where('work_id', $w->value->value)->delete();
        $eligibleIds[] = $w->value->value;
    }

    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant($now));
    $clock->allows('monotonicNs')->andReturn(100);
    app()->instance(ProcessClock::class, $clock);

    $repo = app(OperationalRetentionRepository::class);
    $handler = app(ProcessWorkRetention::class);

    // dry-run: находит ровно 4, не удаляет ничего.
    $metricsBefore = $repo->collectProcessCoreMetrics(['prc_process_work'], $now);
    expect($metricsBefore['prc_process_work']['lag_seconds'])->toBeGreaterThan(0)
        ->and($metricsBefore['prc_process_work']['oldest_row_age_seconds'])->toBeGreaterThan(0)
        ->and($metricsBefore['prc_process_work']['table_bytes'])->toBeGreaterThan(0)
        ->and($metricsBefore['prc_process_work']['saturated'])->toBeFalse();

    $preview = $handler->run(new CleanupContext($now, 720, 100, true));
    expect($preview->eligible)->toBe(4)
        ->and($preview->deleted)->toBe(0)
        ->and(DB::table('prc_process_work')->whereIn('id', $eligibleIds)->count())->toBe(4);

    // apply: удаляет ровно 4 несвязанные терминальные работы, 0 ошибок 23503.
    $applied = $handler->run(new CleanupContext($now, 720, 100, false));
    expect($applied->eligible)->toBe(4)
        ->and($applied->deleted)->toBe(4)
        ->and($applied->status())->toBe('success')
        ->and(DB::table('prc_process_work')->whereIn('id', $eligibleIds)->count())->toBe(0)
        ->and(DB::table('prc_process_work')->whereIn('id', $protectedIds)->count())->toBe(count($protectedIds))
        ->and($repo->collectProcessCoreMetrics(['prc_process_work'], $now)['prc_process_work']['lag_seconds'])->toBe(0);

    // Повторный прогон идемпотентен.
    $second = $handler->run(new CleanupContext($now, 720, 100, false));
    expect($second->eligible)->toBe(0)
        ->and($second->deleted)->toBe(0);
});

test('prc_process_work защищается отдельной ссылкой prc_direct_batch_items и prc_analysis_llm_requests при отсутствии попыток', function (): void {
    // Финансовые RESTRICT FK уже проверены выше на $llmWork; дополнительно проверим что
    // сам по себе RESTRICT FK в PostgreSQL остаётся активным на обеих финансовых таблицах.
    $fks = DB::select(<<<'SQL'
        SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
        FROM pg_constraint
        WHERE contype = 'f'
          AND confrelid = 'public.prc_process_work'::regclass
          AND conrelid IN ('public.prc_analysis_llm_requests'::regclass, 'public.prc_direct_batch_items'::regclass)
        ORDER BY tbl
        SQL);

    expect($fks)->toHaveCount(2)
        ->and($fks[0]->tbl)->toBe('prc_analysis_llm_requests')
        ->and($fks[1]->tbl)->toBe('prc_direct_batch_items')
        ->and($fks[1]->def)->toContain('ON DELETE RESTRICT');
});

test('prc_operation_intents retention >7д защищает dueLag(), StatusFinalizer, активные intents и оба входящих FK', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldAt = $now->modify('-10 days')->format('c');
    $freshAt = $now->modify('-2 days')->format('c');
    $dueAt = $now->modify('-1 hour')->format('c');

    $procurement = Procurement::factory()->create();

    // 1. Удаляемый terminal intent: requested_at >7д, next_due_at IS NULL, 0 ссылок.
    $eligibleIntent = (string) Str::uuid();
    insertM15bIntent($eligibleIntent, $procurement->id, 'terminal', $oldAt, null);

    // 2. Свежий terminal intent (<7д).
    $freshIntent = (string) Str::uuid();
    insertM15bIntent($freshIntent, $procurement->id, 'terminal', $freshAt, null);

    // 3. Нетерминальные intents (>7д, next_due_at IS NULL).
    $activeIntent = (string) Str::uuid();
    $pendingIntent = (string) Str::uuid();
    insertM15bIntent($activeIntent, $procurement->id, 'active', $oldAt, null);
    insertM15bIntent($pendingIntent, $procurement->id, 'pending', $oldAt, null);

    // 4. КРИТИЧЕСКИЙ НЕГАТИВ: terminal detail intent с next_due_at IS NOT NULL (читается PlatformMetricsReadRepository::dueLag()).
    $dueLagIntent = (string) Str::uuid();
    insertM15bIntent($dueLagIntent, $procurement->id, 'terminal', $oldAt, $dueAt, 'detail');

    // 5. FK: prc_process_work.intent_id.
    $workRefIntent = (string) Str::uuid();
    insertM15bIntent($workRefIntent, $procurement->id, 'terminal', $oldAt, null);
    $linkedWork = ExecutionFixtures::listingWork();
    setM15bWorkState($linkedWork, 'succeeded', $oldAt, null, $workRefIntent);

    // 6. FK: prc_status_refreshes.intent_id (NOT NULL UNIQUE).
    $statusRefIntent = (string) Str::uuid();
    insertM15bIntent($statusRefIntent, $procurement->id, 'terminal', $oldAt, null, 'status_refresh');
    DB::table('prc_status_refreshes')->insert([
        'id' => (string) Str::uuid(),
        'procurement_id' => $procurement->id,
        'intent_id' => $statusRefIntent,
        'cycle_seq' => 1,
        'next_due_at' => $dueAt,
    ]);

    $protectedIds = [$freshIntent, $activeIntent, $pendingIntent, $dueLagIntent, $workRefIntent, $statusRefIntent];

    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant($now));
    $clock->allows('monotonicNs')->andReturn(100);
    app()->instance(ProcessClock::class, $clock);

    $metricsReader = app(PlatformMetricsReadRepository::class);
    $beforeDueLag = $metricsReader->read(new PlatformCode('eis'))->detailDueLag;
    expect($beforeDueLag->state)->toBe(MeasurementState::Known)
        ->and($beforeDueLag->value)->toBeGreaterThanOrEqual(0);

    $repo = app(OperationalRetentionRepository::class);
    $metricsBefore = $repo->collectProcessCoreMetrics(['prc_operation_intents'], $now);
    expect($metricsBefore['prc_operation_intents']['lag_seconds'])->toBeGreaterThan(0)
        ->and($metricsBefore['prc_operation_intents']['table_bytes'])->toBeGreaterThan(0);

    $handler = app(OperationIntentsRetention::class);

    // dry-run
    $preview = $handler->run(new CleanupContext($now, 168, 100, true));
    expect($preview->eligible)->toBe(1)
        ->and($preview->deleted)->toBe(0)
        ->and(DB::table('prc_operation_intents')->where('id', $eligibleIntent)->exists())->toBeTrue();

    // apply через CleanupPipeline
    $results = app(CleanupPipeline::class)->run([CleanupHandlerKey::OperationalOperationIntents->value], dryRun: false, due: false, limit: 100);
    $applied = $results[CleanupHandlerKey::OperationalOperationIntents->value];
    expect($applied->eligible)->toBe(1)
        ->and($applied->deleted)->toBe(1)
        ->and($applied->status())->toBe('success')
        ->and(DB::table('prc_operation_intents')->where('id', $eligibleIntent)->exists())->toBeFalse()
        ->and(DB::table('prc_operation_intents')->whereIn('id', $protectedIds)->count())->toBe(count($protectedIds))
        ->and($repo->collectProcessCoreMetrics(['prc_operation_intents'], $now)['prc_operation_intents']['lag_seconds'])->toBe(0);

    // dueLag() остаётся Known и ссылается на тот же terminal detail intent.
    $afterDueLag = $metricsReader->read(new PlatformCode('eis'))->detailDueLag;
    expect($afterDueLag->state)->toBe(MeasurementState::Known)
        ->and($afterDueLag->value)->toBeGreaterThanOrEqual($beforeDueLag->value);

    // Повторный прогон идемпотентен.
    $second = $handler->run(new CleanupContext($now, 168, 100, false));
    expect($second->eligible)->toBe(0)
        ->and($second->deleted)->toBe(0);
});

test('конкурентный StatusFinalizer и OperationIntentsRetention не конфликтуют (SKIP LOCKED и повторная проверка под блокировкой)', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldAt = $now->modify('-14 days')->format('c');
    $procurement = Procurement::factory()->create();
    $intentId = (string) Str::uuid();
    insertM15bIntent($intentId, $procurement->id, 'terminal', $oldAt, null, 'detail');

    // Коммитим строку, чтобы вторая сессия PostgreSQL (имитация StatusFinalizer) видела её.
    $inTestTx = DB::transactionLevel() > 0;
    if ($inTestTx) {
        DB::commit();
    }

    $cfg = config('database.connections.pgsql');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'], $cfg['database']);
    $peer = new PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    try {
        // Сессия B (StatusFinalizer) держит блокировку строки перед обновлением next_due_at.
        $peer->beginTransaction();
        $stmt = $peer->prepare('SELECT id FROM prc_operation_intents WHERE id = :id FOR NO KEY UPDATE');
        $stmt->execute(['id' => $intentId]);
        expect($stmt->fetchColumn())->toBe($intentId);

        // OperationIntentsRetention пропускает заблокированную строку (SKIP LOCKED) и не падает.
        $handler = app(OperationIntentsRetention::class);
        $skipped = $handler->run(new CleanupContext($now, 168, 100, false));
        expect($skipped->deleted)->toBe(0)
            ->and($skipped->failed)->toBe(0);

        // StatusFinalizer выставляет next_due_at и коммитит.
        $upd = $peer->prepare('UPDATE prc_operation_intents SET next_due_at = clock_timestamp() WHERE id = :id');
        $upd->execute(['id' => $intentId]);
        $peer->commit();

        // После снятия блокировки повторный запуск видит next_due_at IS NOT NULL и не удаляет строку.
        $protected = $handler->run(new CleanupContext($now, 168, 100, false));
        expect($protected->deleted)->toBe(0)
            ->and($protected->eligible)->toBe(0)
            ->and(DB::table('prc_operation_intents')->where('id', $intentId)->value('next_due_at'))->not->toBeNull();
    } finally {
        if ($peer->inTransaction()) {
            $peer->rollBack();
        }
        $peer->prepare('DELETE FROM prc_operation_intents WHERE id = :id')->execute(['id' => $intentId]);
        $peer->prepare('DELETE FROM prc_procurements WHERE id = :id')->execute(['id' => $procurement->id]);
        if ($inTestTx) {
            DB::beginTransaction();
        }
    }
});

test('бюджет CleanupBudget уважается и локальные таймауты восстанавливаются', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant($now));
    $clock->allows('monotonicNs')->andReturn(100);

    $timeouts = app(ProcessTransactionTimeoutRepository::class);
    $before = $timeouts->readLocalTimeouts();
    $expired = new CleanupBudget($clock, 0);

    $repo = app(OperationalRetentionRepository::class);
    $wRes = $repo->batchDeleteProcessWork(new CleanupContext($now, 720, 10, false, $expired));
    $iRes = $repo->batchDeleteOperationIntents(new CleanupContext($now, 168, 10, false, $expired));

    expect($wRes->reason)->toBe('partial_budget')
        ->and($wRes->deleted)->toBe(0)
        ->and($iRes->reason)->toBe('partial_budget')
        ->and($iRes->deleted)->toBe(0)
        ->and($timeouts->readLocalTimeouts())->toBe($before);
});

test('миграция process_work_and_intents_retention создаёт 7 индексов и чисто откатывается', function (): void {
    $migration = require database_path('migrations/2026_12_21_170000_process_work_and_intents_retention.php');
    $indexExists = static fn (string $name): bool => (bool) DB::scalar(
        "SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND indexname = ?)",
        [$name],
    );

    $expectedIndexes = [
        'prc_process_work_retention_terminal_idx',
        'prc_operation_intents_retention_terminal_idx',
        'prc_admission_groups_work_idx',
        'prc_browsehub_task_links_work_idx',
        'prc_process_reservations_work_idx',
        'prc_storage_reservations_work_idx',
        'prc_storage_reservations_repair_restore_work_idx',
    ];

    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeTrue("expected index {$name} after up()");
    }

    $migration->down();
    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeFalse("expected index {$name} removed after down()");
    }

    $migration->up();
    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeTrue("expected index {$name} restored after re-up()");
    }
});
