<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Database\Seeders\ParsingDictionarySeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('LaunchCandidateAnalysisAction допускает fallback на неопубликованный current_analysis_run_id только для attached_document_dialogue', function (): void {
    app(PromptSeeder::class)->run();
    app(ParsingDictionarySeeder::class)->run();

    $blobId = ProcessUuid::random()->value;
    $repBlobId = ProcessUuid::random()->value;
    $blobHash = hash('sha256', 'dummy-pdf-bytes');
    $text = "[page:1]\nПервая страница\n[page:2]\nВторая страница";
    Storage::fake('local')->put('documents/smeta.txt', $text);
    $repHash = hash('sha256', $text);
    $prepHash = hash('sha256', 'dummy-prep-recipe');
    $recipe = new AnalysisRecipe(
        preparationHash: new ContentHash($prepHash),
        analyzerVersion: AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
        tasks: new TaskManifest([
            new TaskSnapshot(
                TaskPurpose::Rows,
                new PromptSnapshot('Extract estimate', 1),
                new CanonicalSchema((object) ['type' => 'object', 'additionalProperties' => false, 'properties' => (object) []]),
            ),
        ]),
        llm: new PinnedLlmContext('direct', 'acct-1', 'v1', 'fixture-model', 'direct/1', [], []),
        coverage: new CoverageStrategy(200, 10),
        currency: 'RUB',
        locale: 'ru_RU',
    );
    $recipeJson = $recipe->json;
    $recipeHash = $recipe->hash->hex;

    $platformId = DB::table('prc_platforms')->insertGetId([
        'uuid' => ProcessUuid::random()->value,
        'code' => 'eis',
        'name' => 'ЕИС',
        'is_active' => true,
        'is_public' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $domainId = ProcessUuid::random()->value;
    DB::table('prc_storage_domains')->insert([
        'id' => $domainId,
        'domain_key' => 'local-default',
        'capacity_bytes' => 10_000_000_000,
        'high_watermark_bytes' => 9_000_000_000,
        'accounted_durable_bytes' => 0,
        'policy_version' => 1,
    ]);
    DB::table('prc_document_blobs')->insert([
        [
            'id' => $blobId,
            'storage_domain_id' => $domainId,
            'content_hash' => DB::raw("decode('{$blobHash}', 'hex')"),
            'disk' => 'local',
            'object_key' => 'documents/smeta.pdf',
            'size_bytes' => 1024,
            'verified_at' => now(),
        ],
        [
            'id' => $repBlobId,
            'storage_domain_id' => $domainId,
            'content_hash' => DB::raw("decode('{$repHash}', 'hex')"),
            'disk' => 'local',
            'object_key' => 'documents/smeta.txt',
            'size_bytes' => strlen($text),
            'verified_at' => now(),
        ],
    ]);
    $docId = DB::table('prc_documents')->insertGetId([
        'uuid' => ProcessUuid::random()->value,
        'platform_id' => $platformId,
        'title' => 'Смета.pdf',
        'status' => 'downloaded',
        'head_generation' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $verId = DB::table('prc_document_versions')->insertGetId([
        'document_id' => $docId,
        'revision_no' => 1,
        'blob_id' => $blobId,
        'first_seen_at' => now(),
        'content_hash' => DB::raw("decode('{$blobHash}', 'hex')"),
        'size_bytes' => 1024,
        'filename' => 'smeta.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => 'documents/smeta.pdf',
        'disk' => 'local',
        'downloaded_at' => now(),
        'analysis_generation' => 1,
    ]);
    DB::table('prc_documents')->where('id', $docId)->update(['current_version_id' => $verId]);

    $repId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $verId,
        'kind' => 'text',
        'blob_id' => $repBlobId,
        'preparation_recipe_hash' => DB::raw("decode('{$prepHash}', 'hex')"),
        'content_hash' => DB::raw("decode('{$repHash}', 'hex')"),
        'range_key' => 'full',
        'tool_version' => 'prepare/1',
        'coverage_manifest' => json_encode(['unit' => 'page', 'pages' => [['page' => 1, 'status' => 'native_text'], ['page' => 2, 'status' => 'native_text']], 'source_units' => 2, 'covered' => [[0, 2]], 'missing' => []], JSON_THROW_ON_ERROR),
        'coverage_manifest_schema_version' => 1,
        'storage_path' => 'documents/smeta.txt',
        'disk' => 'local',
        'size_bytes' => strlen($text),
        'mime' => 'text/plain',
        'page_count' => 2,
        'generated_at' => now(),
    ]);

    $basisRunId = ProcessUuid::random()->value;
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipeHash, $recipeJson],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs (id, document_version_id, representation_id, representation_hash, recipe_schema_version, recipe_hash, generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status, run_role, input_mode)
         VALUES (?, ?, ?, decode(?, 'hex'), ?, decode(?, 'hex'), 1, 1, 1, 'initial', 'unpublished', 'default', 'windowed_structured')",
        [$basisRunId, $verId, $repId, $repHash, AnalysisRecipe::CODEC_VERSION, $recipeHash],
    );
    DB::table('prc_document_versions')->where('id', $verId)->update(['current_analysis_run_id' => $basisRunId]);

    $launch = app(LaunchCandidateAnalysisAction::class);

    // 1. Оконный режим требует published_analysis_run_id и отклоняет неопубликованный current_analysis_run_id.
    expect(fn () => $launch->launch(new CandidateLaunchCommand(
        ProcessUuid::random()->value,
        $verId,
        null,
        AnalysisInputMode::WindowedStructured,
        'local',
    )))->toThrow(InvalidArgumentException::class, 'Требуется опубликованный исходный разбор этой версии.');

    // 2. Attached-режим успешно берёт неопубликованный current_analysis_run_id с валидным representation_id.
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'https://agenthub.test',
        'llm.agenthub.connections.default.budget_account' => 'agenthub-fixture',
        'llm.agenthub.connections.default.request_timeout_seconds' => 30,
        'llm.agenthub.connections.default.poll_interval_seconds' => 1,
        'llm.credentials.agenthub_default' => 'fixture-only-token',
    ]);
    $provider = Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        ['driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []],
    );
    $model = LlmModel::query()->updateOrCreate(
        ['model_key' => 'grok-4.7'],
        [
            'vendor' => 'xai',
            'display_name' => 'Grok 4.7',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 256_000,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium'],
            'default_effort' => 'medium',
            'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 0, 'output_per_1m' => 0],
            'is_active' => true,
            'sort_order' => 100,
        ],
    );
    $accountId = ProcessUuid::random()->value;
    LlmAccount::query()->create([
        'id' => $accountId,
        'provider_id' => $provider->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => 'default',
        'remote_account_id' => ProcessUuid::random()->value,
        'remote_provider' => 'grok',
        'label' => 'grok-fixture',
        'budget_account_id' => 'agenthub-fixture',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'max_concurrency' => 4,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $targetId = ProcessUuid::random()->value;
    ExecutionTarget::query()->create([
        'id' => $targetId,
        'account_id' => $accountId,
        'model_id' => $model->id,
        'remote_model_id' => 'grok-4.7',
        'quota_group' => 'grok',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities_override' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
        'availability' => 'ready',
        'priority' => 100,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $candidateId = $launch->launch(new CandidateLaunchCommand(
        ProcessUuid::random()->value,
        $verId,
        null,
        AnalysisInputMode::AttachedDocumentDialogue,
        $targetId,
        'medium',
    ));

    $candidate = app(AnalysisRepository::class)->getRun(new ProcessUuid($candidateId));
    expect($candidate->basisRunId?->value)->toBe($basisRunId)
        ->and($candidate->representationId)->toBe($repId)
        ->and($candidate->runRole->value)->toBe('candidate')
        ->and($candidate->inputMode)->toBe(AnalysisInputMode::AttachedDocumentDialogue)
        ->and(DB::table('prc_process_work')->whereIn('analysis_window_id',
            DB::table('prc_analysis_windows')->select('id')->where('run_id', $candidateId))->count())->toBe(2)
        ->and($candidate->usesPositionPlan())->toBeTrue()
        ->and($candidate->source?->pageCount)->toBe(2)
        ->and(AnalysisRuntime::versionFor(StageCode::Extraction))->toBe('analysis/3');
});
