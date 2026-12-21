<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Support\Telemetry\TraceId;
use ControLlm\Infrastructure\Eloquent\Provider;
use Database\Factories\Llm\ProviderFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function insertChainTestRun(string $runId, string $traceId, ?string $parentWorkId = null, ?string $sourceTraceId = null): void
{
    $snapshot = ['trace_id' => $traceId];
    if ($parentWorkId !== null) {
        $snapshot['parent_work_id'] = $parentWorkId;
    }
    if ($sourceTraceId !== null) {
        $snapshot['source_trace_id'] = $sourceTraceId;
    }

    $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
    DB::insert(
        "INSERT INTO prc_process_runs
            (id, kind, trigger_key, profile_id, configuration_snapshot, configuration_schema_version, configuration_hash, requested_at, discovery_outcome)
         VALUES (?, 'manual', NULL, NULL, ?::jsonb, 1, decode(?, 'hex'), clock_timestamp(), 'collecting')",
        [$runId, $json, hash('sha256', $json)],
    );
}

function insertChainTestWork(array $attributes): string
{
    $id = $attributes['id'] ?? Str::lower((string) Str::uuid());
    $stage = $attributes['stage'];
    $state = $attributes['state'];
    $reasonCode = $attributes['reason_code'] ?? null;
    $dueAt = $state === 'deferred' ? '2026-12-15 15:00:00+00' : null;
    $quarantineTier = $attributes['quarantine_tier'] ?? null;
    $quarantinedAt = $quarantineTier !== null ? '2026-12-15 14:00:00+00' : null;

    DB::insert(
        "INSERT INTO prc_process_work (
            id, stage, work_key, work_identity, work_identity_schema_version,
            input_revision, input_hash, input_payload, input_schema_version,
            state, reason_code, due_at,
            last_error_code, quarantine_tier, quarantined_at,
            platform_id, cohort_key, origin_run_id,
            crawl_block_id, procurement_id, document_id, document_version_id,
            analysis_window_id, analysis_run_id,
            execution_attempts, item_failures, consecutive_deferrals,
            created_at, updated_at
        ) VALUES (
            ?, ?, decode(?, 'hex'), ?::jsonb, 1,
            1, decode(?, 'hex'), '{}'::jsonb, 1,
            ?, ?, ?::timestamptz,
            ?, ?, ?::timestamptz,
            ?, 'default', ?,
            ?, ?, ?, ?,
            ?, ?,
            ?, ?, ?,
            ?::timestamptz, ?::timestamptz
        )",
        [
            $id,
            $stage,
            hash('sha256', 'work_key:'.$id),
            json_encode(['work_id' => $id, 'stage' => $stage], JSON_THROW_ON_ERROR),
            hash('sha256', 'input:'.$id),
            $state,
            $reasonCode,
            $dueAt,
            $attributes['last_error_code'] ?? null,
            $quarantineTier,
            $quarantinedAt,
            $attributes['platform_id'] ?? null,
            $attributes['origin_run_id'] ?? null,
            $attributes['crawl_block_id'] ?? null,
            $attributes['procurement_id'] ?? null,
            $attributes['document_id'] ?? null,
            $attributes['document_version_id'] ?? null,
            $attributes['analysis_window_id'] ?? null,
            $attributes['analysis_run_id'] ?? null,
            $attributes['execution_attempts'] ?? 1,
            $attributes['item_failures'] ?? 0,
            $attributes['consecutive_deferrals'] ?? 0,
            $attributes['created_at'] ?? '2026-12-15 14:00:00+00',
            $attributes['updated_at'] ?? '2026-12-15 14:05:00+00',
        ],
    );

    return $id;
}

function insertChainTestAttempt(string $workId, array $attributes = []): string
{
    $attemptId = $attributes['id'] ?? Str::lower((string) Str::uuid());
    $failureContext = $attributes['failure_context'] ?? null;
    $schemaVersion = $failureContext !== null ? 1 : null;

    DB::insert(
        "INSERT INTO prc_process_attempts (
            id, work_id, generation, owner_token_fingerprint, handler_version,
            started_at, finished_at, terminal_kind,
            failure_class, error_code, error_summary,
            failure_context, failure_context_schema_version,
            worker_host, worker_pid
        ) VALUES (
            ?, ?, ?, decode(?, 'hex'), 'test/1',
            ?::timestamptz, ?::timestamptz, ?,
            ?, ?, ?,
            ?::jsonb, ?,
            'test-host', 4242
        )",
        [
            $attemptId,
            $workId,
            $attributes['generation'] ?? 1,
            hash('sha256', 'tok:'.$attemptId),
            $attributes['started_at'] ?? '2026-12-15 14:01:00+00',
            $attributes['finished_at'] ?? '2026-12-15 14:02:00+00',
            $attributes['terminal_kind'] ?? 'blocked',
            $attributes['failure_class'] ?? null,
            $attributes['error_code'] ?? null,
            $attributes['error_summary'] ?? null,
            $failureContext !== null ? json_encode($failureContext, JSON_THROW_ON_ERROR) : null,
            $schemaVersion,
        ],
    );

    return $attemptId;
}

function insertChainTestBrowseHubTask(string $workId, int $documentId, array $attributes): string
{
    $taskId = $attributes['task_id'] ?? Str::lower((string) Str::uuid());
    $isActive = $attributes['is_active'] ?? true;
    $status = $attributes['status'] ?? 'pending';
    $traceId = $attributes['trace_id'] ?? TraceId::generate();
    $artifactRef = in_array($status, ['uploaded', 'consumed'], true) ? 'blob:'.$taskId : null;
    $artifactHashHex = in_array($status, ['uploaded', 'consumed'], true) ? hash('sha256', 'blob:'.$taskId) : null;
    $artifactSize = in_array($status, ['uploaded', 'consumed'], true) ? 1024 : null;

    DB::insert(
        "INSERT INTO bh_tasks (
            id, consumer_key, consumer_ref, idempotency_key, operation_kind, namespace,
            target_url, route_pool_key, context_payload,
            status, transport_tier, attempts,
            artifact_ref, artifact_sha256, artifact_size_bytes,
            error_code, error_detail, created_at, updated_at
        ) VALUES (
            ?, 'agelto:document', ?, ?, 'fetch_binary', 'eis',
            'https://example.invalid/doc.pdf', 'eis:download', ?::jsonb,
            ?, ?, ?,
            ?, decode(?, 'hex'), ?,
            ?, ?, ?::timestamptz, ?::timestamptz
        )",
        [
            $taskId,
            $workId,
            $isActive ? $workId : $workId.':'.$taskId,
            json_encode(['trace_id' => $traceId], JSON_THROW_ON_ERROR),
            $status,
            $attributes['transport_tier'] ?? null,
            $attributes['attempts'] ?? 1,
            $artifactRef,
            $artifactHashHex,
            $artifactSize,
            $attributes['error_code'] ?? null,
            $attributes['error_detail'] ?? null,
            $attributes['created_at'] ?? '2026-12-15 14:00:10+00',
            $attributes['updated_at'] ?? '2026-12-15 14:00:20+00',
        ],
    );

    DB::insert(
        "INSERT INTO prc_browsehub_task_links (task_id, work_id, document_id, task_kind, is_active, created_at, updated_at)
         VALUES (?, ?, ?, 'document', ?, ?::timestamptz, ?::timestamptz)",
        [
            $taskId,
            $workId,
            $documentId,
            $isActive,
            $attributes['created_at'] ?? '2026-12-15 14:00:10+00',
            $attributes['updated_at'] ?? '2026-12-15 14:00:20+00',
        ],
    );

    return $taskId;
}

function insertChainTestLlmCall(string $attemptId, Provider $provider, array $attributes = []): string
{
    $logicalId = Str::lower((string) Str::uuid());
    $physicalId = Str::lower((string) Str::uuid());
    $reservationId = Str::lower((string) Str::uuid());
    $receiptId = Str::lower((string) Str::uuid());
    $periodId = Str::lower((string) Str::uuid());
    $accountId = 'acc-'.substr($logicalId, 0, 8);

    DB::transaction(static function () use ($logicalId, $physicalId, $reservationId, $receiptId, $periodId, $accountId, $attemptId, $provider, $attributes): void {
        DB::insert(
            "INSERT INTO llm_budget_accounts (account_id, currency, policy_actor, policy_reason)
             VALUES (?, 'USD', 'test', 'chain-diagnostics')",
            [$accountId],
        );
        DB::insert(
            "INSERT INTO llm_budget_periods (id, account_id, currency, period_start, period_end, cap, spent, reserved)
             VALUES (?, ?, 'USD', '2026-12-01 00:00:00+00', '2026-12-31 23:59:59+00', 100.0, 0, 0)",
            [$periodId, $accountId],
        );
        DB::insert(
            "INSERT INTO llm_provider_requests
                (logical_request_id, logical_key, recipe_hash, input_hash, purpose, semantic_reask_ordinal, replay_intent_id, state, request_epoch, consumer_correlation_id, context_json, context_schema_version, max_physical_attempts)
             VALUES (?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), 'extract', 0, ?, 'failed', 1, ?, '{}'::jsonb, 1, 3)",
            [
                $logicalId,
                hash('sha256', 'logical:'.$logicalId),
                hash('sha256', 'recipe:'.$logicalId),
                hash('sha256', 'input:'.$logicalId),
                Str::lower((string) Str::uuid()),
                'corr:'.$logicalId,
            ],
        );
        DB::insert(
            "INSERT INTO llm_provider_calls (
                physical_call_id, logical_request_id, ordinal, provider_id, account_id, api_surface, model,
                request_epoch, owner_attempt_id, owner_work_generation, send_authorization_token,
                send_claimed_at, sent_at, response_at, http_status, finish_reason,
                usage_status, cost_estimate, cost_actual,
                receipt_id, receipt_state, receipt_upload_key, receipt_disk, reservation_id,
                outcome, failure_code, timeout_phase, charge_evidence
            ) VALUES (
                ?, ?, 1, ?, ?, ?, ?,
                1, ?, 1, ?,
                '2026-12-15 14:01:05+00', '2026-12-15 14:01:06+00', '2026-12-15 14:01:07+00', ?, ?,
                'known', 0, 0,
                ?, 'pending', ?, 'local', ?,
                ?, ?, ?, ?
            )",
            [
                $physicalId,
                $logicalId,
                $provider->id,
                $accountId,
                $attributes['api_surface'] ?? 'v1',
                $attributes['model'] ?? 'gemini-2.5-pro',
                $attemptId,
                Str::lower((string) Str::uuid()),
                $attributes['http_status'] ?? 429,
                $attributes['finish_reason'] ?? null,
                $receiptId,
                'llm/receipts/'.$physicalId.'/response',
                $reservationId,
                $attributes['outcome'] ?? 'denied',
                $attributes['failure_code'] ?? 'provider_budget',
                $attributes['timeout_phase'] ?? null,
                $attributes['charge_evidence'] ?? 'none',
            ],
        );
        DB::insert(
            "INSERT INTO llm_budget_reservations
                (id, operation_id, period_id, upper_bound, state, settled_amount, pricing_snapshot, pricing_snapshot_schema_version)
             VALUES (?, ?, ?, 0, 'released', NULL, '{}'::jsonb, 1)",
            [$reservationId, $physicalId, $periodId],
        );
    });

    return $physicalId;
}

test('process:diagnose строит полную графовую цепочку закупки, выделяет первопричину и санитизирует failure_context', function (): void {
    $platform = Platform::factory()->create(['code' => 'eis']);
    $procurement = Procurement::factory()->create(['platform_id' => $platform->id]);
    $doc1 = Document::factory()->create(['platform_id' => $platform->id, 'procurement_id' => $procurement->id]);
    $doc2 = Document::factory()->create(['platform_id' => $platform->id, 'procurement_id' => $procurement->id]);
    $ver1 = DocumentVersion::factory()->create(['document_id' => $doc1->id]);
    $rep1 = DocumentRepresentation::factory()->create(['document_version_id' => $ver1->id]);
    $provider = ProviderFactory::new()->create();

    $traceId = TraceId::generate();
    $crawlRunId = Str::lower((string) Str::uuid());
    $crawlId = Str::lower((string) Str::uuid());
    $crawlBlockId = Str::lower((string) Str::uuid());
    $downstreamRunId = Str::lower((string) Str::uuid());
    $analysisRunId = Str::lower((string) Str::uuid());
    $window1Id = Str::lower((string) Str::uuid());
    $window2Id = Str::lower((string) Str::uuid());

    insertChainTestRun($crawlRunId, $traceId);

    DB::insert(
        "INSERT INTO prc_crawl_runs (id, process_run_id, listing_kind, filter_payload, filter_schema_version, filter_hash, access_policy_hash, adapter_version)
         VALUES (?, ?, 'fresh', '{}'::jsonb, 1, decode(?, 'hex'), decode(?, 'hex'), 'eis/1')",
        [$crawlId, $crawlRunId, ContentHash::of('filter')->hex, ContentHash::of('access')->hex],
    );
    DB::insert(
        "INSERT INTO prc_crawl_blocks (id, crawl_run_id, block_key, partition_payload, partition_schema_version, filter_hash)
         VALUES (?, ?, 'page:1', '{}'::jsonb, 1, decode(?, 'hex'))",
        [$crawlBlockId, $crawlId, ContentHash::of('filter')->hex],
    );

    $recipe1Hash = ContentHash::of('recipe-1')->hex;
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), '{}'::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipe1Hash],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs
            (id, document_version_id, representation_id, representation_hash, recipe_schema_version, recipe_hash, generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status, run_role, input_mode)
         SELECT ?, r.document_version_id, r.id, r.content_hash, 1, decode(?, 'hex'), 1, 1, 1, 'initial', 'pending', 'default', 'windowed_structured'
         FROM prc_document_representations r WHERE r.id = ?",
        [$analysisRunId, $recipe1Hash, $rep1->id],
    );

    foreach ([
        [$window1Id, 'p001-010', 'waiting_remote_job'],
        [$window2Id, 'p011-020', 'blocked'],
    ] as [$wId, $wKey, $wState]) {
        DB::insert(
            "INSERT INTO prc_analysis_windows
                (id, run_id, window_key, input_hash, input_range, input_range_schema_version, expected_coverage, expected_coverage_schema_version, state, checkpoint_version)
             VALUES (?, ?, ?, decode(?, 'hex'), '{\"start\":1,\"end\":10}'::jsonb, 1, '{}'::jsonb, 1, ?, 0)",
            [$wId, $analysisRunId, $wKey, hash('sha256', $wKey), $wState],
        );
    }

    // 1. Listing -> Detail (общий crawlRunId)
    $listingId = insertChainTestWork([
        'stage' => 'listing',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $crawlRunId,
        'crawl_block_id' => $crawlBlockId,
        'created_at' => '2026-12-15 14:00:00+00',
    ]);
    $detailId = insertChainTestWork([
        'stage' => 'detail',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $crawlRunId,
        'procurement_id' => $procurement->id,
        'created_at' => '2026-12-15 14:00:05+00',
    ]);

    insertChainTestRun($downstreamRunId, $traceId, $detailId);

    // 2. Doc 1: download (historical + active BrowseHub tasks) -> prepare -> screening -> 2 extraction windows -> publication (cancelled)
    $download1Id = insertChainTestWork([
        'stage' => 'download',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'document_id' => $doc1->id,
        'created_at' => '2026-12-15 14:00:10+00',
    ]);
    $historicalTaskId = insertChainTestBrowseHubTask($download1Id, $doc1->id, [
        'is_active' => false,
        'status' => 'failed',
        'transport_tier' => 'browser_fetch',
        'attempts' => 2,
        'error_code' => 'http_429',
        'error_detail' => 'Rate limited at https://user:secret@zakupki.gov.ru/dl?token=secret-tok',
        'trace_id' => $traceId,
        'created_at' => '2026-12-15 14:00:11+00',
    ]);
    $activeTaskId = insertChainTestBrowseHubTask($download1Id, $doc1->id, [
        'is_active' => true,
        'status' => 'consumed',
        'transport_tier' => 'session_broker',
        'attempts' => 1,
        'trace_id' => $traceId,
        'created_at' => '2026-12-15 14:00:15+00',
    ]);

    $prepare1Id = insertChainTestWork([
        'stage' => 'prepare',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'document_version_id' => $ver1->id,
        'created_at' => '2026-12-15 14:00:20+00',
    ]);
    $screening1Id = insertChainTestWork([
        'stage' => 'screening',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'document_version_id' => $ver1->id,
        'created_at' => '2026-12-15 14:00:30+00',
    ]);
    $extractionWaitId = insertChainTestWork([
        'stage' => 'extraction',
        'state' => 'deferred',
        'reason_code' => 'waiting_remote_job',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'analysis_window_id' => $window1Id,
        'created_at' => '2026-12-15 14:00:40+00',
    ]);
    $extractionFailId = insertChainTestWork([
        'stage' => 'extraction',
        'state' => 'blocked',
        'reason_code' => 'provider_budget',
        'last_error_code' => 'provider_budget',
        'quarantine_tier' => 'auto_retry_exhausted',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'analysis_window_id' => $window2Id,
        'created_at' => '2026-12-15 14:00:50+00',
    ]);
    $failedAttemptId = insertChainTestAttempt($extractionFailId, [
        'terminal_kind' => 'blocked',
        'failure_class' => 'auto_retry_exhausted',
        'error_code' => 'provider_budget',
        'error_summary' => 'provider_budget — Проверить квоту https://bot:123456:ABC-DEF@api.example.com/v1?api_key=secret-value',
        'failure_context' => [
            'attempt_id' => 'should-stay',
            'failure_code' => 'llm.provider_budget',
            'failure_node' => 'llm',
            'failure_recovery' => 'retry_after_pause',
            'next_action' => 'Пополнить лимит аккаунта (https://user:pass@billing.internal/pay?token=abc)',
            'raw_body' => 'SECRET_HTML_PAYLOAD_MUST_NOT_LEAK',
            'prompt' => 'SECRET_PROMPT_MUST_NOT_LEAK',
            'response' => 'SECRET_MODEL_OUTPUT_MUST_NOT_LEAK',
            'api_key' => 'sk-ant-secret-9999',
            'provider' => [
                'http_status' => 429,
                'failure_code' => 'provider_budget',
                'raw_response' => 'MUST_BE_DROPPED',
            ],
        ],
    ]);
    DB::update('UPDATE prc_process_work SET last_failure_attempt_id = ? WHERE id = ?', [$failedAttemptId, $extractionFailId]);
    $llmCallId = insertChainTestLlmCall($failedAttemptId, $provider, [
        'model' => 'gemini-2.5-pro',
        'api_surface' => 'v1',
        'http_status' => 429,
        'outcome' => 'denied',
        'failure_code' => 'provider_budget',
        'charge_evidence' => 'none',
    ]);

    $publicationId = insertChainTestWork([
        'stage' => 'publication',
        'state' => 'cancelled',
        'reason_code' => 'run_cancelled',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'analysis_run_id' => $analysisRunId,
        'created_at' => '2026-12-15 14:01:00+00',
    ]);

    // 3. Doc 2: download paused (operational wait, не попадает в root_causes)
    $download2Id = insertChainTestWork([
        'stage' => 'download',
        'state' => 'blocked',
        'reason_code' => 'paused',
        'platform_id' => $platform->id,
        'origin_run_id' => $downstreamRunId,
        'document_id' => $doc2->id,
        'created_at' => '2026-12-15 14:00:12+00',
    ]);

    // Проверка по --chain --procurement-id и --json (с фильтром по platform)
    $exit = Artisan::call('process:diagnose', [
        'platform' => 'eis',
        '--chain' => true,
        '--procurement-id' => (string) $procurement->id,
        '--json' => true,
    ]);
    expect($exit)->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report['primary_trace_id'])->toBe($traceId)
        ->and($report['trace_ids'])->toBe([$traceId])
        ->and($report['works_count'])->toBe(9);

    $nodesById = [];
    foreach ($report['nodes'] as $node) {
        $nodesById[$node['work_id']] = $node;
    }

    // Логический порядок стадий: listing -> detail -> download -> prepare -> screening -> extraction -> publication
    expect(array_column($report['nodes'], 'stage'))->toBe([
        'listing',
        'detail',
        'download',
        'download',
        'prepare',
        'screening',
        'extraction',
        'extraction',
        'publication',
    ]);

    // Проверка дерева и BrowseHub (включая историческую is_active=false и активную is_active=true)
    expect($nodesById[$detailId]['parent_work_id'])->toBe($listingId)
        ->and($nodesById[$download1Id]['parent_work_id'])->toBe($detailId)
        ->and($nodesById[$download2Id]['parent_work_id'])->toBe($detailId)
        ->and($nodesById[$prepare1Id]['parent_work_id'])->toBe($download1Id)
        ->and($nodesById[$screening1Id]['parent_work_id'])->toBe($prepare1Id)
        ->and($nodesById[$extractionWaitId]['parent_work_id'])->toBe($screening1Id)
        ->and($nodesById[$extractionFailId]['parent_work_id'])->toBe($screening1Id)
        ->and($nodesById[$download1Id]['browsehub_tasks'])->toHaveCount(2)
        ->and(array_column($nodesById[$download1Id]['browsehub_tasks'], 'task_id'))->toBe([$historicalTaskId, $activeTaskId])
        ->and($nodesById[$download1Id]['browsehub_tasks'][0]['is_active'])->toBeFalse()
        ->and($nodesById[$download1Id]['browsehub_tasks'][0]['failure_code'])->toBe('desktop_worker.http_429')
        ->and($nodesById[$download1Id]['browsehub_tasks'][0]['error_detail'])->not->toContain('secret-tok')
        ->and($nodesById[$download1Id]['browsehub_tasks'][1]['is_active'])->toBeTrue();

    // Штатные operational waits (waiting_remote_job и paused) помечены и не попадают в root_causes
    expect($nodesById[$extractionWaitId]['is_operational_wait'])->toBeTrue()
        ->and($nodesById[$download2Id]['is_operational_wait'])->toBeTrue()
        ->and($nodesById[$extractionFailId]['is_operational_wait'])->toBeFalse()
        ->and($nodesById[$extractionFailId]['window_key'])->toBe('p011-020')
        ->and($nodesById[$extractionFailId]['llm_calls'])->toHaveCount(1)
        ->and($nodesById[$extractionFailId]['llm_calls'][0]['physical_call_id'])->toBe($llmCallId)
        ->and($nodesById[$extractionFailId]['llm_calls'][0]['classified_failure_code'])->toBe('llm.provider_budget');

    // Санитизация failure_context: сырые ключи удалены, секреты в строках замаскированы
    $sanitizedCtx = $nodesById[$extractionFailId]['failure_context'];
    expect($sanitizedCtx)->toBeArray()
        ->and($sanitizedCtx)->not->toHaveKey('raw_body')
        ->and($sanitizedCtx)->not->toHaveKey('prompt')
        ->and($sanitizedCtx)->not->toHaveKey('response')
        ->and($sanitizedCtx)->not->toHaveKey('api_key')
        ->and($sanitizedCtx['provider'] ?? [])->not->toHaveKey('raw_response')
        ->and(json_encode($sanitizedCtx, JSON_THROW_ON_ERROR))
        ->not->toContain('SECRET_HTML_PAYLOAD_MUST_NOT_LEAK')
        ->not->toContain('SECRET_PROMPT_MUST_NOT_LEAK')
        ->not->toContain('sk-ant-secret-9999')
        ->not->toContain('token=abc');

    // Root causes: только реальный сбой extraction (cancelled publication и waits исключены)
    expect($report['root_causes'])->toHaveCount(1)
        ->and($report['root_causes'][0]['work_id'])->toBe($extractionFailId)
        ->and($report['root_causes'][0]['stage'])->toBe('extraction')
        ->and($report['root_causes'][0]['state'])->toBe('blocked')
        ->and($report['root_causes'][0]['error_code'])->toBe('provider_budget')
        ->and($report['root_causes'][0]['failure_code'])->toBe('llm.provider_budget')
        ->and($report['root_causes'][0]['failure_node'])->toBe('llm')
        ->and($report['root_causes'][0]['failure_recovery'])->toBe('retry_after_pause')
        ->and($report['root_causes'][0]['next_action'])->toContain('Пополнить лимит аккаунта')
        ->and($report['root_causes'][0]['llm_failure_code'])->toBe('provider_budget')
        ->and($report['root_causes'][0]['browsehub_error_code'])->toBeNull()
        ->and($report['root_causes'][0]['summary'])->not->toContain('secret-value');

    // Диагностика по --work-id (на упавшую работу) возвращает ту же цепочку
    $workExit = Artisan::call('process:diagnose', ['--work-id' => $extractionFailId, '--json' => true]);
    expect($workExit)->toBe(0);
    $workReport = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($workReport['works_count'])->toBe(9)
        ->and($workReport['primary_trace_id'])->toBe($traceId);

    // Диагностика по --trace-id (в верхнем регистре для проверки нормализации)
    $traceExit = Artisan::call('process:diagnose', ['--trace-id' => strtoupper($traceId), '--json' => true]);
    expect($traceExit)->toBe(0);
    $traceReport = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($traceReport['works_count'])->toBe(9)
        ->and($traceReport['root_causes'][0]['work_id'])->toBe($extractionFailId);

    // Человекочитаемый вывод без --json
    $textExit = Artisan::call('process:diagnose', ['--trace-id' => $traceId]);
    $textOut = Artisan::output();
    expect($textExit)->toBe(0)
        ->and($textOut)->toContain('trace_id: '.$traceId)
        ->and($textOut)->toContain('llm.provider_budget')
        ->and($textOut)->toContain('browsehub:')
        ->and($textOut)->toContain('llm_call:')
        ->and($textOut)->toContain('Root cause:');
});

test('process:diagnose классифицирует отказ BrowseHub из задачи и выделяет самый ранний сбой в ветви', function (): void {
    $platform = Platform::factory()->create(['code' => 'eis']);
    $procurement = Procurement::factory()->create(['platform_id' => $platform->id]);
    $doc = Document::factory()->create(['platform_id' => $platform->id, 'procurement_id' => $procurement->id]);
    $ver = DocumentVersion::factory()->create(['document_id' => $doc->id]);

    $traceId = TraceId::generate();
    $runId = Str::lower((string) Str::uuid());
    insertChainTestRun($runId, $traceId);

    $detailId = insertChainTestWork([
        'stage' => 'detail',
        'state' => 'succeeded',
        'platform_id' => $platform->id,
        'origin_run_id' => $runId,
        'procurement_id' => $procurement->id,
        'created_at' => '2026-12-15 14:10:00+00',
    ]);
    $downloadFailId = insertChainTestWork([
        'stage' => 'download',
        'state' => 'blocked',
        'reason_code' => 'deferral_limit',
        'quarantine_tier' => 'auto_retry_exhausted',
        'platform_id' => $platform->id,
        'origin_run_id' => $runId,
        'document_id' => $doc->id,
        'created_at' => '2026-12-15 14:10:10+00',
    ]);
    insertChainTestBrowseHubTask($downloadFailId, $doc->id, [
        'is_active' => true,
        'status' => 'failed',
        'transport_tier' => 'browser_download',
        'attempts' => 3,
        'error_code' => 'antibot_blocked',
        'error_detail' => 'Challenge gate',
        'trace_id' => $traceId,
    ]);
    // Потомок тоже в failed_item, но первопричина в этой ветви — download
    insertChainTestWork([
        'stage' => 'prepare',
        'state' => 'failed_item',
        'reason_code' => 'invalid_input',
        'last_error_code' => 'invalid_input',
        'platform_id' => $platform->id,
        'origin_run_id' => $runId,
        'document_version_id' => $ver->id,
        'created_at' => '2026-12-15 14:10:20+00',
    ]);

    $exit = Artisan::call('process:diagnose', [
        '--chain' => true,
        '--procurement-id' => (string) $procurement->id,
        '--json' => true,
    ]);
    expect($exit)->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report['root_causes'])->toHaveCount(1)
        ->and($report['root_causes'][0]['work_id'])->toBe($downloadFailId)
        ->and($report['root_causes'][0]['failure_code'])->toBe('desktop_worker.antibot_blocked')
        ->and($report['root_causes'][0]['failure_node'])->toBe('desktop_worker')
        ->and($report['root_causes'][0]['failure_recovery'])->toBe('retry_after_pause')
        ->and($report['root_causes'][0]['browsehub_error_code'])->toBe('antibot_blocked');

    // Фильтр по неверной площадке -> не найдено (exit 1)
    $wrongPlatformExit = Artisan::call('process:diagnose', [
        'platform' => 'rts',
        '--chain' => true,
        '--procurement-id' => (string) $procurement->id,
    ]);
    expect($wrongPlatformExit)->toBe(1);
});

test('process:diagnose валидирует взаимоисключающие опции, аргументы и отсутствующие цепочки', function (): void {
    $validUuid = Str::lower((string) Str::uuid());
    $validTrace = TraceId::generate();

    // Exit code 2: взаимоисключающие режимы цепочки
    $this->artisan('process:diagnose', ['--work-id' => $validUuid, '--trace-id' => $validTrace])->assertExitCode(2);
    $this->artisan('process:diagnose', ['--work-id' => $validUuid, '--chain' => true, '--procurement-id' => '1'])->assertExitCode(2);
    $this->artisan('process:diagnose', ['--trace-id' => $validTrace, '--chain' => true, '--procurement-id' => '1'])->assertExitCode(2);

    // Exit code 2: запрещённые опции в режиме цепочки
    foreach ([
        ['--adapter' => 'detail'],
        ['--kind' => 'card_parse'],
        ['--proxy-budgets' => true],
        ['--dry-run' => true],
        ['--crawler-id' => '1'],
        ['--release-input' => true],
        ['--reset-version' => '1'],
        ['--actor-id' => '1'],
        ['--reason' => 'test'],
    ] as $forbidden) {
        $this->artisan('process:diagnose', ['--work-id' => $validUuid, ...$forbidden])->assertExitCode(2);
    }

    // Exit code 2: --chain без положительного --procurement-id
    $this->artisan('process:diagnose', ['--chain' => true])->assertExitCode(2);
    $this->artisan('process:diagnose', ['--chain' => true, '--procurement-id' => '0'])->assertExitCode(2);
    $this->artisan('process:diagnose', ['--chain' => true, '--procurement-id' => 'abc'])->assertExitCode(2);

    // Exit code 2: невалидный UUID / trace_id
    $this->artisan('process:diagnose', ['--work-id' => 'not-a-uuid'])->assertExitCode(2);
    $this->artisan('process:diagnose', ['--trace-id' => 'short-trace'])->assertExitCode(2);

    // Exit code 2: обычный режим без platform и --json вне режима цепочки
    $this->artisan('process:diagnose')->assertExitCode(2);
    $this->artisan('process:diagnose', ['platform' => 'eis', '--json' => true])->assertExitCode(2);

    // Exit code 1: несуществующие work_id / trace_id / procurement_id
    $this->artisan('process:diagnose', ['--work-id' => $validUuid])->assertExitCode(1);
    $this->artisan('process:diagnose', ['--trace-id' => $validTrace])->assertExitCode(1);
    $this->artisan('process:diagnose', ['--chain' => true, '--procurement-id' => '99999999'])->assertExitCode(1);
});
