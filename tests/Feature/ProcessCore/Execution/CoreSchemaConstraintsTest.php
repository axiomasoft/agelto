<?php

declare(strict_types=1);

use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use BrowseHub\Database\SchemaTables;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\LedgerFixtures;

test('prc_documents поддерживает иерархию архивов, дедупликацию и структурные CHECK', function (): void {
    $procurement = Procurement::factory()->create();

    $archive = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'docs.zip',
        'archive_depth' => 0,
    ]);

    $child = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'parent_document_id' => $archive->id,
        'title' => 'estimate.xlsx',
        'archive_depth' => 1,
    ]);

    $duplicate = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'parent_document_id' => $archive->id,
        'archive_depth' => 1,
        'deduplicated_by_document_id' => $child->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
        'title' => 'estimate.pdf',
    ]);

    expect($child->parentDocument->is($archive))->toBeTrue()
        ->and($archive->childDocuments)->toHaveCount(2)
        ->and($duplicate->deduplicatedByDocument->is($child))->toBeTrue();

    expect(LedgerFixtures::sqlState(fn () => Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'archive_depth' => 11,
    ])))->toBe('23514');

    expect(LedgerFixtures::sqlState(fn () => Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'deduplicated_by_document_id' => $child->id,
        'deduplication_reason' => null,
    ])))->toBe('23514');

    // (a) Некорректный INSERT (NULL, 'reason') запрещён CHECK (23514).
    expect(LedgerFixtures::sqlState(fn () => Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'deduplicated_by_document_id' => null,
        'deduplication_reason' => 'orphan_reason_without_target',
    ])))->toBe('23514');

    // (b) Некорректный UPDATE, обнуляющий только deduplicated_by_document_id при живом родителе, запрещён CHECK (23514).
    expect(LedgerFixtures::sqlState(fn () => DB::table('prc_documents')
        ->where('id', $duplicate->id)
        ->update(['deduplicated_by_document_id' => null])))->toBe('23514');

    // (c) Удаление только целевого документа должно атомарно обнулять оба поля дедупликации без 23514.
    $child->delete();
    $duplicate->refresh();

    expect($duplicate->deduplicated_by_document_id)->toBeNull()
        ->and($duplicate->deduplication_reason)->toBeNull();

    // (d) Массовое удаление цели и дубликата одним DELETE (при обоих порядках id/строк) не вызывает 27000/23514.
    $targetFirst = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'target-first.xlsx',
    ]);
    $dupAfterTarget = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'deduplicated_by_document_id' => $targetFirst->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
        'title' => 'dup-after-target.pdf',
    ]);

    expect(DB::delete('DELETE FROM prc_documents WHERE id IN (?, ?)', [$targetFirst->id, $dupAfterTarget->id]))->toBe(2)
        ->and(DB::table('prc_documents')->whereIn('id', [$targetFirst->id, $dupAfterTarget->id])->count())->toBe(0);

    $dupFirst = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'dup-first.pdf',
    ]);
    $targetAfterDup = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
        'title' => 'target-after-dup.xlsx',
    ]);
    DB::table('prc_documents')->where('id', $dupFirst->id)->update([
        'deduplicated_by_document_id' => $targetAfterDup->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
    ]);

    expect(DB::delete('DELETE FROM prc_documents WHERE id IN (?, ?)', [$dupFirst->id, $targetAfterDup->id]))->toBe(2)
        ->and(DB::table('prc_documents')->whereIn('id', [$dupFirst->id, $targetAfterDup->id])->count())->toBe(0);
});

test('llm каталог (providers, models, accounts, quota_snapshots, targets, policies, async) создаётся без PG ENUM и держит инварианты', function (): void {
    $providerId = DB::table('llm_providers')->insertGetId([
        'code' => 'openai-direct',
        'driver' => 'openai',
        'transport_kind' => 'direct_api',
        'base_url' => 'https://api.openai.com',
        'connection_config' => json_encode(['wire_protocol' => 'responses'], JSON_THROW_ON_ERROR),
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_providers')->insert([
        'code' => 'missing-transport',
        'driver' => 'openai',
    ])))->toBe('23502');

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_providers')->insert([
        'code' => 'INVALID CODE!',
        'driver' => 'openai',
        'transport_kind' => 'direct_api',
    ])))->toBe('23514');

    $agentHubProvider = Provider::factory()->create([
        'code' => 'agenthub-gateway-test',
        'driver' => 'agenthub',
    ]);
    expect($agentHubProvider->fresh()->transport_kind)->toBe('agenthub_gateway');

    $modelId = DB::table('llm_models')->insertGetId([
        'model_key' => 'gpt-6.1-terra',
        'vendor' => 'openai',
        'display_name' => 'GPT-6.1 Terra',
        'complexity_tier' => 'high',
        'context_window_tokens' => 1050000,
        'long_context_threshold_tokens' => 272000,
        'max_output_tokens' => 128000,
        'pricing' => json_encode(['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1000000, 'output_per_1m' => 5000000], JSON_THROW_ON_ERROR),
    ]);

    $accountId = (string) Str::uuid7();
    DB::table('llm_accounts')->insert([
        'id' => $accountId,
        'provider_id' => $providerId,
        'execution_via' => 'direct_api',
        'label' => 'openai-main',
        'budget_account_id' => 'openai-main-budget',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
    ]);

    DB::table('llm_account_quota_snapshots')->insert([
        'account_id' => $accountId,
        'quota_group' => 'default',
        'window_5h_state' => 'active',
        'window_5h_used_fraction' => 0.25,
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_account_quota_snapshots')->insert([
        'account_id' => $accountId,
        'quota_group' => 'bad',
        'window_5h_used_fraction' => 1.5,
    ])))->toBe('23514');

    $targetId = (string) Str::uuid7();
    DB::table('llm_execution_targets')->insert([
        'id' => $targetId,
        'account_id' => $accountId,
        'model_id' => $modelId,
        'remote_model_id' => 'gpt-6.1-terra',
        'quota_group' => 'default',
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_execution_targets')->insert([
        'id' => (string) Str::uuid7(),
        'account_id' => $accountId,
        'model_id' => $modelId,
        'remote_model_id' => 'gpt-6.1-terra',
        'quota_group' => 'default',
    ])))->toBe('23505');

    $columns = collect(DB::select(
        "SELECT column_name, udt_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'llm_async_operations'",
    ))->keyBy('column_name');

    expect($columns['operation_kind']->udt_name)->toBe('text')
        ->and($columns['remote_job_id']->udt_name)->toBe('text')
        ->and($columns['webhook_received_at']->udt_name)->toBe('timestamptz')
        ->and($columns['last_webhook_event_id']->udt_name)->toBe('uuid');

    $resultJobColumn = DB::selectOne(
        "SELECT udt_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'prc_analysis_document_results' AND column_name = 'remote_job_id'",
    );
    expect($resultJobColumn?->udt_name)->toBe('text');

    $indexes = collect(DB::select(
        "SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename IN ('llm_async_operations', 'prc_document_representations', 'prc_analysis_runs')",
    ))->pluck('indexname');

    expect($indexes)->toContain(
        'llm_async_operations_remote_job_unique',
        'prc_doc_repr_reuse_lookup_idx',
        'prc_analysis_runs_reuse_idx',
    );
});

test('bh_tasks проверяет структурные инварианты аренды и загрузки', function (): void {
    $subject = LedgerFixtures::crawlBlock();
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'platform_id' => $procurement->platform_id,
        'procurement_id' => $procurement->id,
    ]);
    $workId = LedgerFixtures::insertRawWork($subject['block'], [
        'stage' => 'download',
        'crawl_block_id' => null,
        'document_id' => $document->id,
    ]);

    $tasksTable = SchemaTables::table('tasks');
    $taskId = (string) Str::uuid7();
    DB::table($tasksTable)->insert([
        'id' => $taskId,
        'consumer_key' => 'agelto:document',
        'consumer_ref' => $workId->value,
        'idempotency_key' => $workId->value,
        'operation_kind' => 'fetch_binary',
        'target_url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1',
        'route_pool_key' => 'eis_download',
        'status' => 'pending',
    ]);

    // Дублирующая активная задача для того же consumer_key/idempotency_key запрещена.
    expect(LedgerFixtures::sqlState(fn () => DB::table($tasksTable)->insert([
        'id' => (string) Str::uuid7(),
        'consumer_key' => 'agelto:document',
        'consumer_ref' => $workId->value,
        'idempotency_key' => $workId->value,
        'operation_kind' => 'fetch_binary',
        'target_url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1',
        'route_pool_key' => 'eis_download',
        'status' => 'pending',
    ])))->toBe('23505');

    // status='leased' без workstation/profile/lease_until отвергается CHECK.
    expect(LedgerFixtures::sqlState(fn () => DB::table($tasksTable)->where('id', $taskId)->update([
        'status' => 'leased',
    ])))->toBe('23514');

    // status='uploaded' без artifact_ref/sha256/size_bytes отвергается CHECK.
    expect(LedgerFixtures::sqlState(fn () => DB::table($tasksTable)->where('id', $taskId)->update([
        'status' => 'uploaded',
    ])))->toBe('23514');
});

test('llm_parsing_dictionaries и entries поддерживают уникальность ключа и каскадное удаление', function (): void {
    $dictId = DB::table('llm_parsing_dictionaries')->insertGetId([
        'code' => 'estimate_column_headers',
        'document_type' => 'estimate',
        'applies_to_steps' => json_encode(['extraction:column_mapper'], JSON_THROW_ON_ERROR),
        'kind' => 'prompt_aliases',
        'title' => 'Заголовки колонок смет',
    ]);

    DB::table('llm_parsing_dictionary_entries')->insert([
        'dictionary_id' => $dictId,
        'canonical_key' => 'code',
        'aliases' => json_encode(['Шифр', 'Обоснование'], JSON_THROW_ON_ERROR),
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_parsing_dictionary_entries')->insert([
        'dictionary_id' => $dictId,
        'canonical_key' => 'code',
        'aliases' => json_encode(['Код'], JSON_THROW_ON_ERROR),
    ])))->toBe('23505');

    DB::table('llm_parsing_dictionaries')->where('id', $dictId)->delete();

    expect(DB::table('llm_parsing_dictionary_entries')->where('dictionary_id', $dictId)->count())->toBe(0);
});

test('llm_async_operations принимает и UUID AgentHub, и непрозрачные провайдерские ID вроде batch_abc123', function (): void {
    $providerId = DB::table('llm_providers')->insertGetId([
        'code' => 'async-roundtrip-provider',
        'driver' => 'openai',
        'transport_kind' => 'direct_api',
    ]);
    $accountId = 'async-roundtrip-account';
    $periodId = (string) Str::uuid7();
    $logicalId = (string) Str::uuid7();
    $callUuidId = (string) Str::uuid7();
    $callBatchId = (string) Str::uuid7();
    $resUuidId = (string) Str::uuid7();
    $resBatchId = (string) Str::uuid7();

    DB::table('llm_budget_accounts')->insert([
        'account_id' => $accountId,
        'currency' => 'USD',
        'hard_exposure_cap' => 100.0,
        'unknown_count_threshold' => 10,
        'policy_actor' => 'test',
        'policy_reason' => 'test',
    ]);
    DB::table('llm_budget_periods')->insert([
        'id' => $periodId,
        'account_id' => $accountId,
        'currency' => 'USD',
        'period_start' => now()->startOfMonth(),
        'period_end' => now()->endOfMonth(),
        'cap' => 1000.0,
        'spent' => 0,
        'reserved' => 0,
    ]);
    DB::table('llm_provider_requests')->insert([
        'logical_request_id' => $logicalId,
        'logical_key' => DB::raw("decode(repeat('aa', 32), 'hex')"),
        'recipe_hash' => DB::raw("decode(repeat('bb', 32), 'hex')"),
        'input_hash' => DB::raw("decode(repeat('cc', 32), 'hex')"),
        'purpose' => 'generate',
        'semantic_reask_ordinal' => 0,
        'replay_intent_id' => (string) Str::uuid7(),
        'state' => 'sending',
        'request_epoch' => 1,
        'consumer_correlation_id' => 'corr-async',
        'context_json' => '{}',
        'context_schema_version' => 1,
        'max_physical_attempts' => 3,
    ]);

    DB::transaction(function () use ($providerId, $accountId, $periodId, $logicalId, $callUuidId, $callBatchId, $resUuidId, $resBatchId): void {
        DB::table('llm_provider_calls')->insert([
            [
                'physical_call_id' => $callUuidId,
                'logical_request_id' => $logicalId,
                'ordinal' => 1,
                'provider_id' => $providerId,
                'account_id' => $accountId,
                'api_surface' => 'agenthub',
                'model' => 'gemini-2.5-pro',
                'request_epoch' => 1,
                'owner_attempt_id' => (string) Str::uuid7(),
                'owner_work_generation' => 1,
                'send_authorization_token' => (string) Str::uuid7(),
                'send_claimed_at' => now(),
                'usage_status' => 'unknown',
                'cost_estimate' => 1.0,
                'receipt_id' => (string) Str::uuid7(),
                'receipt_state' => 'pending',
                'receipt_upload_key' => 'r-uuid-'.Str::uuid7(),
                'receipt_disk' => 'local',
                'reservation_id' => $resUuidId,
                'wire_fingerprint' => DB::raw("decode(repeat('11', 32), 'hex')"),
            ],
            [
                'physical_call_id' => $callBatchId,
                'logical_request_id' => $logicalId,
                'ordinal' => 2,
                'provider_id' => $providerId,
                'account_id' => $accountId,
                'api_surface' => 'openai_batch',
                'model' => 'gpt-6.1-terra',
                'request_epoch' => 1,
                'owner_attempt_id' => (string) Str::uuid7(),
                'owner_work_generation' => 1,
                'send_authorization_token' => (string) Str::uuid7(),
                'send_claimed_at' => now(),
                'usage_status' => 'unknown',
                'cost_estimate' => 1.0,
                'receipt_id' => (string) Str::uuid7(),
                'receipt_state' => 'pending',
                'receipt_upload_key' => 'r-batch-'.Str::uuid7(),
                'receipt_disk' => 'local',
                'reservation_id' => $resBatchId,
                'wire_fingerprint' => DB::raw("decode(repeat('22', 32), 'hex')"),
            ],
        ]);
        DB::table('llm_budget_reservations')->insert([
            [
                'id' => $resUuidId,
                'operation_id' => $callUuidId,
                'period_id' => $periodId,
                'upper_bound' => 1.0,
                'state' => 'reserved',
                'pricing_snapshot' => '{}',
                'pricing_snapshot_schema_version' => 1,
            ],
            [
                'id' => $resBatchId,
                'operation_id' => $callBatchId,
                'period_id' => $periodId,
                'upper_bound' => 1.0,
                'state' => 'reserved',
                'pricing_snapshot' => '{}',
                'pricing_snapshot_schema_version' => 1,
            ],
        ]);
    });

    $agentHubJobId = (string) Str::uuid7();
    $providerBatchId = 'batch_abc123';

    DB::table('llm_async_operations')->insert([
        [
            'physical_call_id' => $callUuidId,
            'connection_id' => 'agenthub-default',
            'operation_kind' => 'agenthub_job',
            'idempotency_key' => 'idem-uuid-'.$callUuidId,
            'request_sha256' => DB::raw("decode(repeat('33', 32), 'hex')"),
            'remote_job_id' => $agentHubJobId,
            'remote_status' => 'queued',
            'deadline_at' => now()->addMinutes(5),
        ],
        [
            'physical_call_id' => $callBatchId,
            'connection_id' => 'openai-direct',
            'operation_kind' => 'openai_batch',
            'idempotency_key' => 'idem-batch-'.$callBatchId,
            'request_sha256' => DB::raw("decode(repeat('44', 32), 'hex')"),
            'remote_job_id' => $providerBatchId,
            'remote_status' => 'queued',
            'deadline_at' => now()->addMinutes(5),
        ],
    ]);

    expect(DB::table('llm_async_operations')->where('physical_call_id', $callUuidId)->soleValue('remote_job_id'))
        ->toBe($agentHubJobId)
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $callBatchId)->soleValue('remote_job_id'))
        ->toBe($providerBatchId);
});
