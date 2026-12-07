<?php

declare(strict_types=1);

use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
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
        'code' => 'INVALID CODE!',
        'driver' => 'openai',
    ])))->toBe('23514');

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
        ->and($columns['webhook_received_at']->udt_name)->toBe('timestamptz')
        ->and($columns['last_webhook_event_id']->udt_name)->toBe('uuid');

    $indexes = collect(DB::select(
        "SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename IN ('llm_async_operations', 'prc_document_representations', 'prc_analysis_runs')",
    ))->pluck('indexname');

    expect($indexes)->toContain(
        'llm_async_operations_remote_job_unique',
        'prc_doc_repr_reuse_lookup_idx',
        'prc_analysis_runs_reuse_idx',
    );
});

test('prc_desktop_download_tasks проверяет структурные инварианты аренды и загрузки', function (): void {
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

    $taskId = (string) Str::uuid7();
    DB::table('prc_desktop_download_tasks')->insert([
        'id' => $taskId,
        'work_id' => $workId->value,
        'document_id' => $document->id,
        'source_url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1',
        'route_profile_key' => 'eis_download',
        'status' => 'pending',
    ]);

    // Дублирующая активная задача для того же work_id запрещена.
    expect(LedgerFixtures::sqlState(fn () => DB::table('prc_desktop_download_tasks')->insert([
        'id' => (string) Str::uuid7(),
        'work_id' => $workId->value,
        'document_id' => $document->id,
        'source_url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1',
        'route_profile_key' => 'eis_download',
        'status' => 'pending',
    ])))->toBe('23505');

    // status='leased' без workstation/profile/lease_until отвергается CHECK.
    expect(LedgerFixtures::sqlState(fn () => DB::table('prc_desktop_download_tasks')->where('id', $taskId)->update([
        'status' => 'leased',
    ])))->toBe('23514');

    // status='uploaded' без blob_id/sha256/size_bytes отвергается CHECK.
    expect(LedgerFixtures::sqlState(fn () => DB::table('prc_desktop_download_tasks')->where('id', $taskId)->update([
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
