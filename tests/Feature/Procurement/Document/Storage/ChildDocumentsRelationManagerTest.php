<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Filament\Resources\Procurement\Documents\RelationManagers\ChildDocumentsRelationManager;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;

use function Pest\Laravel\actingAs;

test('ChildDocumentsRelationManager отображает распакованные дочерние файлы архива с глубиной, треком, дедупом и reuse', function (): void {
    [, $sourceRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $archiveDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Сметная документация.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
        'archive_depth' => 0,
    ]);
    $archiveVersion = DocumentVersion::factory()->for($archiveDoc)->create(['filename' => 'Сметная документация.zip']);

    $gsfxVersion = DocumentVersion::query()->findOrFail($sourceRun->document_version_id);
    $gsfxChild = Document::query()->findOrFail($gsfxVersion->document_id);
    $gsfxChild->update([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'archive_depth' => 1,
        'title' => 'ЛСР-1.gsfx',
        'extension' => 'gsfx',
        'status' => DocumentStatus::Prepared,
    ]);
    DB::table('prc_analysis_runs')->where('id', $sourceRun->id)->update([
        'screening_disposition' => ScreeningDisposition::Extract->value,
        'complexity_tier' => 'low',
        'analysis_track' => 'track_1_native',
    ]);

    $reusedChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'archive_depth' => 2,
        'title' => 'ЛСР-2-копия.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $reusedVersion = DocumentVersion::factory()->for($reusedChild)->create([
        'filename' => 'ЛСР-2-копия.xlsx',
        'parent_version_id' => $archiveVersion->id,
        'archive_entry_path' => 'estimates/nested/ЛСР-2-копия.xlsx',
        'child_ordinal' => 1,
    ]);
    $sourceRepr = DB::table('prc_document_representations')->where('id', $sourceRun->representation_id)->sole();
    $reusedReprId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $reusedVersion->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => $sourceRepr->preparation_recipe_hash,
        'content_hash' => $sourceRepr->content_hash,
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => $sourceRepr->coverage_manifest_schema_version,
        'meta' => $sourceRepr->meta,
        'generated_at' => now(),
        'created_at' => now(),
    ]);
    $reusedRunId = (string) Str::uuid7();
    $sourceRow = DB::table('prc_analysis_runs')->where('id', $sourceRun->id)->sole();
    DB::table('prc_analysis_runs')->insert([
        'id' => $reusedRunId,
        'document_version_id' => $reusedVersion->id,
        'representation_id' => $reusedReprId,
        'representation_hash' => $sourceRow->representation_hash,
        'recipe_json' => json_encode(['llm' => ['provider' => 'gemini', 'model' => 'gemini-4-neon']], JSON_THROW_ON_ERROR),
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('".hash('sha256', 'reused-recipe-'.$reusedRunId)."', 'hex')"),
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 2,
        'requested_reason' => 'reused_content_hash',
        'publication_status' => 'unpublished',
        'run_role' => 'default',
        'input_mode' => 'windowed_structured',
        'reused_from_run_id' => $sourceRun->id,
        'complexity_tier' => 'medium',
        'analysis_track' => 'track_2a_hybrid_excel',
        'screening_result' => $sourceRow->screening_result,
        'screening_result_schema_version' => 1,
        'screening_disposition' => ScreeningDisposition::Extract->value,
    ]);
    DB::table('prc_document_versions')->where('id', $reusedVersion->id)->update([
        'current_analysis_run_id' => $reusedRunId,
    ]);

    $dupChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'archive_depth' => 1,
        'title' => 'ЛСР-1.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::DeduplicatedSibling,
        'deduplicated_by_document_id' => $gsfxChild->id,
        'deduplication_reason' => 'higher_fidelity_format_sibling',
    ]);

    Livewire::test(ChildDocumentsRelationManager::class, [
        'ownerRecord' => $archiveDoc,
        'pageClass' => ViewDocument::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords([$gsfxChild, $reusedChild, $dupChild])
        ->assertSee('ЛСР-1.gsfx')
        ->assertSee('Ур. 1')
        ->assertSee('Ур. 2')
        ->assertSee('Track 1 · Нативный XML/GSFX ($0)')
        ->assertSee('Track 2a · Гибридный Excel')
        ->assertSee('Reuse анализа')
        ->assertSee('Дубль #'.$gsfxChild->id)
        ->assertTableActionVisible('open', $gsfxChild);

    // Child ViewDocument shows parent archive link, depth, track, complexity tier, and reuse run ID.
    Livewire::test(ViewDocument::class, ['record' => $reusedChild->id])
        ->assertOk()
        ->assertSee('Сметная документация.zip')
        ->assertSee('Track 2a · Гибридный Excel')
        ->assertSee('Средняя')
        ->assertSee($sourceRun->id);

    // Non-owner / unprivileged user gets 403 on relation manager.
    $guest = User::factory()->create();
    actingAs($guest);
    Livewire::test(ChildDocumentsRelationManager::class, [
        'ownerRecord' => $archiveDoc,
        'pageClass' => ViewDocument::class,
    ])->assertForbidden();
});

test('ViewDocument синхронизирует выбор AgentHub таргета, effort и mode с ViewEstimate', function (): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        app(AgentHubCatalogSynchronizer::class)->sync();

        $target = ExecutionTarget::query()->selectable()->sole();
        config()->set('llm.agenthub.enabled', true);

        [, $run] = AiUiFixtures::accepted();
        $version = DocumentVersion::query()->findOrFail($run->document_version_id);
        $document = Document::query()->findOrFail($version->document_id);
        $procurement = Procurement::factory()->create();
        $document->update(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);

        $operator = User::factory()->create();
        $operator->assignRole(OperatorRole::class);
        actingAs($operator);

        Livewire::test(ViewDocument::class, ['record' => $document->id])
            ->callAction('launchAnalysis', [
                'model' => 'agenthub:'.$target->id,
                'effort' => 'low',
                'mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
            ])
            ->assertHasNoErrors();

        $pending = DB::table('prc_process_runs')
            ->where('trigger_key', 'like', "document-analysis:{$document->id}:%")
            ->sole();

        $snapshot = json_decode((string) $pending->configuration_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $restored = PinnedLlmContext::restore((string) $snapshot['llm']);

        expect($restored->model)->toBe($target->remote_model_id)
            ->and($restored->thinking['effort'] ?? null)->toBe('low')
            ->and($restored->options['input_mode'] ?? null)->toBe(AnalysisInputMode::AttachedDocumentDialogue->value)
            ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);

        $newRun = AnalysisRun::query()->where('supersedes_run_id', $run->id)->sole();
        expect($newRun->input_mode)->toBe(AnalysisInputMode::AttachedDocumentDialogue->value)
            ->and(DocumentResource::getUrl('view', ['record' => $document]))->not->toBeEmpty();
    } finally {
        $wire->stop();
    }
});

test('ChildDocumentsRelationManager применяет единый scope (removed_at IS NULL + publicPlatform) для badge/строк/вложенных счётчиков и батчит Reuse подготовки', function (): void {
    [, $sourceRun] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $archiveDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Архив.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
    ]);
    DocumentVersion::factory()->for($archiveDoc)->create();

    // 1. Visible child with 1 visible grandchild + 1 removed grandchild
    $visibleChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'title' => 'Видимый.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    DocumentVersion::factory()->for($visibleChild)->create();
    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $visibleChild->id,
        'title' => 'Внук-живой.pdf',
    ]);
    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $visibleChild->id,
        'title' => 'Внук-удалённый.pdf',
        'removed_at' => now(),
    ]);

    // 2. Child with prepare-only reuse (no currentAnalysisRun)
    $prepReuseChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'title' => 'Подготовка-Reuse.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $prepReuseVer = DocumentVersion::factory()->for($prepReuseChild)->create();
    $sourceRepr = DB::table('prc_document_representations')->where('id', $sourceRun->representation_id)->sole();
    DB::table('prc_document_representations')->insert([
        'document_version_id' => $prepReuseVer->id,
        'blob_id' => $sourceRepr->blob_id,
        'kind' => $sourceRepr->kind,
        'range_key' => 'complete',
        'preparation_recipe_hash' => $sourceRepr->preparation_recipe_hash,
        'content_hash' => $sourceRepr->content_hash,
        'size_bytes' => $sourceRepr->size_bytes,
        'mime' => $sourceRepr->mime,
        'disk' => $sourceRepr->disk,
        'storage_path' => $sourceRepr->storage_path,
        'tool_version' => $sourceRepr->tool_version,
        'coverage_manifest' => $sourceRepr->coverage_manifest,
        'coverage_manifest_schema_version' => 1,
        'meta' => json_encode(['reused_from_representation_id' => $sourceRepr->id], JSON_THROW_ON_ERROR),
        'generated_at' => now(),
        'created_at' => now(),
    ]);

    // 3. Removed child & non-public platform child (MUST be excluded from BOTH badge and rows!)
    $removedChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'title' => 'Удалённый-файл.pdf',
        'removed_at' => now(),
    ]);
    $privatePlatform = Platform::factory()->create(['is_public' => false]);
    $privateChild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $privatePlatform->id,
        'parent_document_id' => $archiveDoc->id,
        'title' => 'Скрытый-файл.pdf',
    ]);

    expect(ChildDocumentsRelationManager::getBadge($archiveDoc, ViewDocument::class))->toBe('2');

    DB::enableQueryLog();
    $component = Livewire::test(ChildDocumentsRelationManager::class, [
        'ownerRecord' => $archiveDoc,
        'pageClass' => ViewDocument::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords([$visibleChild, $prepReuseChild])
        ->assertCanNotSeeTableRecords([$removedChild, $privateChild])
        ->assertSee('Reuse подготовки');

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $reprQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) ($q['query'] ?? ''), 'prc_document_representations'));
    // Batched EXISTS inside main table query: at most 1 query (never N+1 per row)
    expect(count($reprQueries))->toBeLessThanOrEqual(1);

    $records = $component->instance()->getTableRecords()->getCollection()->keyBy('id');
    expect($records->get($visibleChild->id)?->getAttribute('child_documents_count'))->toBe(1)
        ->and((bool) $records->get($prepReuseChild->id)?->getAttribute('has_reused_prepare'))->toBeTrue();
});

test('ManualDocumentAnalysis маршрутизирует AttachedDocumentDialogue через DocumentExtractionInput до публикации, завершает запрос при reuse-попадании и поддерживает force_fresh поверх reuse', function (): void {
    $wire = new WireFixture;
    try {
        // Prepare source document BEFORE installing AgentHubFixtures so FinancialFixtures::reset() does not wipe agenthub-fixture ledger
        [, , , $window] = PublicationRuntimeFixtures::ready();

        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        app(FinancialReservationRepository::class)->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'test');
        app(FinancialReservationRepository::class)->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        app(AgentHubCatalogSynchronizer::class)->sync();

        $target = ExecutionTarget::query()->selectable()->sole();
        config()->set('llm.agenthub.enabled', true);

        $operator = User::factory()->create();
        $operator->assignRole(OperatorRole::class);
        actingAs($operator);

        // 1. AttachedDocumentDialogue on a prepared document (NO prior run) -> DocumentExtractionInput -> Publication -> Estimate!
        $sourceVer = DocumentVersion::query()->findOrFail($window->run->documentVersionId);
        $sourceDoc = Document::query()->findOrFail($sourceVer->document_id);
        $sourceBlob = DB::table('prc_document_blobs')
            ->where('id', $sourceVer->blob_id)
            ->selectRaw("id, size_bytes, disk, object_key, encode(content_hash, 'hex') AS content_hash_hex")
            ->sole();

        $attachedDoc = Document::factory()->create([
            'procurement_id' => $sourceDoc->procurement_id,
            'platform_id' => $sourceDoc->platform_id,
            'status' => DocumentStatus::Prepared,
        ]);
        $attachedVer = DocumentVersion::factory()->for($attachedDoc)->create([
            'blob_id' => $sourceVer->blob_id,
            'content_hash' => $sourceBlob->content_hash_hex,
            'size_bytes' => $sourceBlob->size_bytes,
            'disk' => $sourceBlob->disk,
            'storage_path' => $sourceBlob->object_key,
            'filename' => 'document.pdf',
        ]);
        $sourceRepr = DB::table('prc_document_representations')
            ->where('id', $window->run->representationId)
            ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
            ->sole();
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $attachedVer->id,
            'blob_id' => $sourceRepr->blob_id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
            'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
            'size_bytes' => $sourceRepr->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $sourceRepr->disk,
            'storage_path' => $sourceRepr->storage_path,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);

        Livewire::test(ViewDocument::class, ['record' => $attachedDoc->id])
            ->callAction('launchAnalysis', [
                'model' => 'agenthub:'.$target->id,
                'effort' => 'low',
                'mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
            ])
            ->assertHasNoErrors();

        expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);

        $attachedRunId = DB::table('prc_document_versions')->where('id', $attachedVer->id)->value('current_analysis_run_id');
        expect($attachedRunId)->not->toBeNull();
        $attachedRun = app(AnalysisRepository::class)->getRun(new ProcessUuid((string) $attachedRunId));
        expect($attachedRun->inputMode)->toBe(AnalysisInputMode::AttachedDocumentDialogue)
            ->and($attachedRun->recipe->analyzerVersion)->toBe('attached-estimate/1')
            ->and(DB::table('prc_process_work')->where('document_version_id', $attachedVer->id)->where('stage', 'screening')->count())->toBe(0);

        $extractWorkUuid = DB::table('prc_process_work')
            ->where('analysis_run_id', $attachedRun->id->value)
            ->where('stage', 'extraction')
            ->value('id');
        expect($extractWorkUuid)->not->toBeNull();

        $extractWork = new WorkId(new ProcessUuid((string) $extractWorkUuid));
        $extractLease = FinalizeFixtures::running($extractWork);

        $wire->respond('/v1/files', json_encode(['id' => AgentHubFixtures::FILE, 'bytes' => strlen('fixture source'), 'filename' => 'document.pdf'], JSON_THROW_ON_ERROR), 201, ['Content-Type' => 'application/json'], 'POST');
        $canonicalPayload = json_encode([
            'estimates' => [[
                'ordinal' => 1,
                'estimate_number' => 'ATT-100',
                'currency' => 'RUB',
                'source_sheet_name' => null,
                'source_row_start' => null,
                'source_row_end' => null,
                'source_page_start' => null,
                'source_page_end' => null,
                'total_amount' => '100.00',
                'passport' => [
                    'estimate_type' => 'local_estimate', 'reference' => null, 'target' => null, 'form_variant' => null,
                    'calc_method' => null, 'tax_regime' => null, 'vat_rate' => null, 'input_vat_compensation_amount' => null,
                    'base_year' => null, 'price_level' => null, 'regulatory_base' => null, 'regulatory_amendments' => null,
                    'frsn_date' => null, 'index_letter' => null, 'estimate_guid' => null, 'object_name' => null,
                    'address' => null, 'software' => null, 'document_number' => null, 'document_date' => null,
                    'period_start' => null, 'period_end' => null, 'contract_number' => null, 'contract_date' => null,
                    'labor_hours_workers' => null, 'labor_hours_machinists' => null, 'unit_scale_rub' => 1, 'rows_expected' => null,
                ],
                'rows' => [[
                    'row_index' => 1, 'row_type' => 'item', 'source_position_number' => null, 'code' => null,
                    'name' => 'Монтаж', 'unit' => null, 'quantity' => null, 'is_deductible' => false,
                    'unit_price_base' => null, 'unit_price_curr' => null, 'index_code' => null, 'index_value' => null,
                    'total_price_base' => null, 'total_price_curr' => null, 'work_type_name' => null, 'vor_formula' => null,
                    'vor_project_link' => null, 'equipment_costs' => null, 'modifiers' => [], 'ks3_amounts' => null,
                    'quality' => null, 'source_location' => 'A1', 'resources' => [],
                ]],
                'totals' => [],
            ]],
        ], JSON_THROW_ON_ERROR);
        $wire->respond('/v1/jobs', json_encode(['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST');

        // Run AttachedDocumentExtractionHandler -> PublicationHandler
        $extractOutcome = app(ExtractionHandler::class)->execute(
            new DocumentExtractionInput($attachedRun->id, $attachedRun->recipe->hash),
            app(ExecutionContextFactory::class)->open($extractLease),
        );
        if ($extractOutcome instanceof StageDeferred) {
            app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
            $operation = DB::table('llm_async_operations')
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")
                ->sole();
            $job = AgentHubFixtures::JOB;
            AgentHubFixtures::json($wire, '/v1/jobs/'.$job, [
                'job_id' => $job,
                'status' => 'COMPLETED',
                'request_sha256' => $operation->request_hash,
            ]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$job.'/receipt', [
                'schema_version' => '1.0',
                'job_id' => $job,
                'status' => 'COMPLETED',
                'request_sha256' => $operation->request_hash,
                'idempotency_key' => $operation->physical_call_id,
                'result_sha256' => hash('sha256', $canonicalPayload),
                'actual_account_id' => AgentHubFixtures::ACCOUNT,
                'provider' => 'agy',
                'requested_model' => $target->remote_model_id,
                'requested_effort' => 'low',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.000000',
                'billing_mode' => 'subscription_quota',
                'usage' => AgentHubFixtures::documentUsage(),
                'attempts' => [['attempt_id' => ProcessUuid::random()->value, 'account_id' => AgentHubFixtures::ACCOUNT, 'cost_usd' => '0.000000']],
            ]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$job.'/result', [
                'job_id' => $job,
                'status' => 'COMPLETED',
                'raw_output' => $canonicalPayload,
                'output' => json_decode($canonicalPayload, false, flags: JSON_THROW_ON_ERROR),
            ]);
            for ($attempt = 0; $attempt < 5 && $extractOutcome instanceof StageDeferred; $attempt++) {
                AgentHubFixtures::tickRemote($operation->physical_call_id);
                $extractLease = FinalizeFixtures::rerun($extractWork);
                $extractOutcome = app(ExtractionHandler::class)->execute(
                    new DocumentExtractionInput($attachedRun->id, $attachedRun->recipe->hash),
                    app(ExecutionContextFactory::class)->open($extractLease),
                );
                app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
            }
        } else {
            app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
        }
        expect($extractOutcome)->toBeInstanceOf(StageSucceeded::class);

        $pubWorkUuid = DB::table('prc_process_work')
            ->where('analysis_run_id', $attachedRun->id->value)
            ->where('stage', 'publication')
            ->value('id');
        expect($pubWorkUuid)->not->toBeNull();
        $pubWork = new WorkId(new ProcessUuid((string) $pubWorkUuid));
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubOutcome = app(PublicationHandler::class)->execute(
            new PublicationInput($attachedRun->id, $attachedRun->recipe->hash, $attachedRun->generation),
            app(ExecutionContextFactory::class)->open($pubLease),
        );
        app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);

        expect(Estimate::query()->where('analysis_run_id', $attachedRun->id->value)->where('estimate_number', 'ATT-100')->exists())->toBeTrue();

        // 2. Manual analysis reuse hit completes process run atomically when force_fresh=false,
        //    and force_fresh=true reanalysis succeeds from current prepared representation without local screening work row!
        $reuseDoc = Document::factory()->create([
            'procurement_id' => $sourceDoc->procurement_id,
            'platform_id' => $sourceDoc->platform_id,
            'status' => DocumentStatus::Prepared,
        ]);
        $reuseVer = DocumentVersion::factory()->for($reuseDoc)->create([
            'blob_id' => $sourceVer->blob_id,
            'content_hash' => $sourceBlob->content_hash_hex,
            'size_bytes' => $sourceBlob->size_bytes,
            'disk' => $sourceBlob->disk,
            'storage_path' => $sourceBlob->object_key,
            'filename' => 'document.pdf',
        ]);
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $reuseVer->id,
            'blob_id' => $sourceRepr->blob_id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
            'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
            'size_bytes' => $sourceRepr->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $sourceRepr->disk,
            'storage_path' => $sourceRepr->storage_path,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);

        // Ensure $attachedRun has screening_result + screening_disposition='extract' + valid estimate so AnalysisReuseService finds it
        DB::table('prc_analysis_runs')->where('id', $attachedRun->id->value)->update([
            'screening_result' => json_encode(['document_type' => 'estimate', 'confidence' => 0.99, 'summary' => 'Смета', 'estimate_cardinality' => 'single', 'tags' => []], JSON_THROW_ON_ERROR),
            'screening_result_schema_version' => 1,
            'screening_disposition' => ScreeningDisposition::Extract->value,
        ]);
        DB::table('prc_estimates')->where('analysis_run_id', $attachedRun->id->value)->update([
            'validation_status' => 'valid',
        ]);

        $reuseContext = $attachedRun->recipe->llm;
        $cmdReuse = ProcessUuid::random();
        app(ManualDocumentAnalysis::class)->request($reuseDoc->id, $cmdReuse, $reuseContext, $operator->id, forceFresh: false);

        expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1)
            ->and(app(DocumentAnalysisRequestRepository::class)->hasPending($reuseDoc->id))->toBeFalse();

        $reusedRunRow = DB::table('prc_analysis_runs')->where('document_version_id', $reuseVer->id)->sole();
        expect($reusedRunRow->reused_from_run_id)->toBe($attachedRun->id->value)
            ->and(DB::table('prc_process_work')->where('document_version_id', $reuseVer->id)->where('stage', 'screening')->count())->toBe(0);

        // Now force_fresh reanalysis on top of that reused run (which has NO local screening work row!)
        $cmdFresh = ProcessUuid::random();
        app(ManualDocumentAnalysis::class)->request($reuseDoc->id, $cmdFresh, $reuseContext, $operator->id, forceFresh: true);
        expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);

        $freshRun = AnalysisRun::query()->where('supersedes_run_id', $reusedRunRow->id)->sole();
        expect($freshRun->reused_from_run_id ?? null)->toBeNull()
            ->and(app(DocumentAnalysisRequestRepository::class)->hasPending($reuseDoc->id))->toBeFalse();
    } finally {
        $wire->stop();
    }
});

test('PublicationRepository отсекает ручное продвижение по work.created_at для attached rerun (document_version_id IS NULL) до и после старта перепрогона', function (): void {
    $wire = new WireFixture;
    try {
        [, , , $window] = PublicationRuntimeFixtures::ready();

        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        app(FinancialReservationRepository::class)->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'test');
        app(FinancialReservationRepository::class)->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        app(AgentHubCatalogSynchronizer::class)->sync();

        $target = ExecutionTarget::query()->selectable()->sole();
        config()->set('llm.agenthub.enabled', true);

        $operator = User::factory()->create();
        $operator->assignRole(OperatorRole::class);
        actingAs($operator);

        $sourceVer = DocumentVersion::query()->findOrFail($window->run->documentVersionId);
        $sourceDoc = Document::query()->findOrFail($sourceVer->document_id);
        $sourceBlob = DB::table('prc_document_blobs')
            ->where('id', $sourceVer->blob_id)
            ->selectRaw("id, size_bytes, disk, object_key, encode(content_hash, 'hex') AS content_hash_hex")
            ->sole();
        $sourceRepr = DB::table('prc_document_representations')
            ->where('id', $window->run->representationId)
            ->selectRaw("id, blob_id, kind, encode(preparation_recipe_hash, 'hex') AS prep_hex, encode(content_hash, 'hex') AS content_hex, size_bytes, mime, disk, storage_path, tool_version, coverage_manifest, meta")
            ->sole();

        $doc = Document::factory()->create([
            'procurement_id' => $sourceDoc->procurement_id,
            'platform_id' => $sourceDoc->platform_id,
            'status' => DocumentStatus::Prepared,
        ]);
        $ver = DocumentVersion::factory()->for($doc)->create([
            'blob_id' => $sourceVer->blob_id,
            'content_hash' => $sourceBlob->content_hash_hex,
            'size_bytes' => $sourceBlob->size_bytes,
            'disk' => $sourceBlob->disk,
            'storage_path' => $sourceBlob->object_key,
            'filename' => 'attached-promo.pdf',
        ]);
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $ver->id,
            'blob_id' => $sourceRepr->blob_id,
            'kind' => $sourceRepr->kind,
            'range_key' => 'complete',
            'preparation_recipe_hash' => DB::raw("decode('{$sourceRepr->prep_hex}', 'hex')"),
            'content_hash' => DB::raw("decode('{$sourceRepr->content_hex}', 'hex')"),
            'size_bytes' => $sourceRepr->size_bytes,
            'mime' => $sourceRepr->mime,
            'disk' => $sourceRepr->disk,
            'storage_path' => $sourceRepr->storage_path,
            'tool_version' => $sourceRepr->tool_version,
            'coverage_manifest' => $sourceRepr->coverage_manifest,
            'coverage_manifest_schema_version' => 1,
            'meta' => $sourceRepr->meta,
            'generated_at' => now(),
            'created_at' => now(),
        ]);

        // Initial attached run -> publish so we have a published basis run on $ver.
        Livewire::test(ViewDocument::class, ['record' => $doc->id])
            ->callAction('launchAnalysis', [
                'model' => 'agenthub:'.$target->id,
                'effort' => 'low',
                'mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
            ])
            ->assertHasNoErrors();
        expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);

        $completeAttached = function (ProcessUuid $runId, string $estNumber, string $jobId) use ($wire, $target): void {
            $run = app(AnalysisRepository::class)->getRun($runId);
            $extractWorkUuid = (string) DB::table('prc_process_work')
                ->where('analysis_run_id', $run->id->value)
                ->where('stage', 'extraction')
                ->value('id');
            expect($extractWorkUuid)->not->toBe('')
                ->and(DB::table('prc_process_work')->where('id', $extractWorkUuid)->value('document_version_id'))->toBeNull();

            $extractWork = new WorkId(new ProcessUuid($extractWorkUuid));
            $extractLease = FinalizeFixtures::running($extractWork);
            $canonicalPayload = json_encode([
                'estimates' => [[
                    'ordinal' => 1,
                    'estimate_number' => $estNumber,
                    'currency' => 'RUB',
                    'source_sheet_name' => null,
                    'source_row_start' => null,
                    'source_row_end' => null,
                    'source_page_start' => null,
                    'source_page_end' => null,
                    'total_amount' => '100.00',
                    'passport' => [
                        'estimate_type' => 'local_estimate', 'reference' => null, 'target' => null, 'form_variant' => null,
                        'calc_method' => null, 'tax_regime' => null, 'vat_rate' => null, 'input_vat_compensation_amount' => null,
                        'base_year' => null, 'price_level' => null, 'regulatory_base' => null, 'regulatory_amendments' => null,
                        'frsn_date' => null, 'index_letter' => null, 'estimate_guid' => null, 'object_name' => null,
                        'address' => null, 'software' => null, 'document_number' => null, 'document_date' => null,
                        'period_start' => null, 'period_end' => null, 'contract_number' => null, 'contract_date' => null,
                        'labor_hours_workers' => null, 'labor_hours_machinists' => null, 'unit_scale_rub' => 1, 'rows_expected' => null,
                    ],
                    'rows' => [[
                        'row_index' => 1, 'row_type' => 'item', 'source_position_number' => null, 'code' => null,
                        'name' => 'Монтаж', 'unit' => null, 'quantity' => null, 'is_deductible' => false,
                        'unit_price_base' => null, 'unit_price_curr' => null, 'index_code' => null, 'index_value' => null,
                        'total_price_base' => null, 'total_price_curr' => null, 'work_type_name' => null, 'vor_formula' => null,
                        'vor_project_link' => null, 'equipment_costs' => null, 'modifiers' => [], 'ks3_amounts' => null,
                        'quality' => null, 'source_location' => 'A1', 'resources' => [],
                    ]],
                    'totals' => [],
                ]],
            ], JSON_THROW_ON_ERROR);

            $wire->respond('/v1/files', json_encode(['id' => AgentHubFixtures::FILE, 'bytes' => strlen('fixture source'), 'filename' => 'document.pdf'], JSON_THROW_ON_ERROR), 201, ['Content-Type' => 'application/json'], 'POST');
            $wire->respond('/v1/jobs', json_encode(['job_id' => $jobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST');
            DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);

            $extractOutcome = app(ExtractionHandler::class)->execute(
                new DocumentExtractionInput($run->id, $run->recipe->hash),
                app(ExecutionContextFactory::class)->open($extractLease),
            );
            if ($extractOutcome instanceof StageDeferred) {
                app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
                $operation = DB::table('llm_async_operations')
                    ->where('remote_job_id', $jobId)
                    ->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")
                    ->first();
                expect($operation)->not->toBeNull('Extract outcome was '.var_export($extractOutcome, true).' remote_jobs='.json_encode(DB::table('llm_async_operations')->pluck('remote_job_id')->all()));
                AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, [
                    'job_id' => $jobId,
                    'status' => 'COMPLETED',
                    'request_sha256' => $operation->request_hash,
                ]);
                AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', [
                    'schema_version' => '1.0',
                    'job_id' => $jobId,
                    'status' => 'COMPLETED',
                    'request_sha256' => $operation->request_hash,
                    'idempotency_key' => $operation->physical_call_id,
                    'result_sha256' => hash('sha256', $canonicalPayload),
                    'actual_account_id' => AgentHubFixtures::ACCOUNT,
                    'provider' => 'agy',
                    'requested_model' => $target->remote_model_id,
                    'requested_effort' => 'low',
                    'cost_confirmed' => true,
                    'total_cost_usd' => '0.000000',
                    'billing_mode' => 'subscription_quota',
                    'usage' => AgentHubFixtures::documentUsage(),
                    'attempts' => [['attempt_id' => ProcessUuid::random()->value, 'account_id' => AgentHubFixtures::ACCOUNT, 'cost_usd' => '0.000000']],
                ]);
                AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', [
                    'job_id' => $jobId,
                    'status' => 'COMPLETED',
                    'raw_output' => $canonicalPayload,
                    'output' => json_decode($canonicalPayload, false, flags: JSON_THROW_ON_ERROR),
                ]);
                for ($attempt = 0; $attempt < 5 && $extractOutcome instanceof StageDeferred; $attempt++) {
                    AgentHubFixtures::tickRemote($operation->physical_call_id);
                    $extractLease = FinalizeFixtures::rerun($extractWork);
                    $extractOutcome = app(ExtractionHandler::class)->execute(
                        new DocumentExtractionInput($run->id, $run->recipe->hash),
                        app(ExecutionContextFactory::class)->open($extractLease),
                    );
                    app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
                }
            } else {
                app(WorkFinalizer::class)->finish($extractLease, $extractOutcome);
            }
            expect($extractOutcome)->toBeInstanceOf(StageSucceeded::class);

            $pubWorkUuid = (string) DB::table('prc_process_work')
                ->where('analysis_run_id', $run->id->value)
                ->where('stage', 'publication')
                ->soleValue('id');
            $pubWork = new WorkId(new ProcessUuid($pubWorkUuid));
            $pubLease = FinalizeFixtures::running($pubWork);
            $pubOutcome = app(PublicationHandler::class)->execute(
                new PublicationInput($run->id, $run->recipe->hash, $run->generation),
                app(ExecutionContextFactory::class)->open($pubLease),
            );
            app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);
        };

        $initialRunId = (string) DB::table('prc_document_versions')->where('id', $ver->id)->value('current_analysis_run_id');
        $completeAttached(new ProcessUuid($initialRunId), 'ATT-INIT', AgentHubFixtures::JOB);
        expect(DB::table('prc_document_versions')->where('id', $ver->id)->value('published_analysis_run_id'))->toBe($initialRunId);

        // Seed a published candidate run and manually promote it BEFORE attached rerun #1 starts.
        $initialRow = DB::table('prc_analysis_runs')
            ->where('id', $initialRunId)
            ->selectRaw("*, encode(recipe_hash, 'hex') AS recipe_hash_hex")
            ->sole();
        $candRunId = (string) Str::uuid7();
        DB::table('prc_analysis_runs')->insert([
            'id' => $candRunId,
            'document_version_id' => $ver->id,
            'representation_id' => $initialRow->representation_id,
            'representation_hash' => $initialRow->representation_hash,
            'recipe_json' => $initialRow->recipe_json,
            'recipe_schema_version' => $initialRow->recipe_schema_version,
            'recipe_hash' => DB::raw("decode('{$initialRow->recipe_hash_hex}', 'hex')"),
            'generation' => 1,
            'expected_document_head_generation' => 1,
            'expected_analysis_generation' => 1,
            'requested_reason' => 'candidate',
            'publication_status' => 'published',
            'publication_digest' => DB::raw("decode('".hash('sha256', 'cand-digest-'.$candRunId)."', 'hex')"),
            'run_role' => 'candidate',
            'input_mode' => 'attached_document_dialogue',
        ]);
        Estimate::factory()->create([
            'procurement_id' => $sourceDoc->procurement_id,
            'platform_id' => $sourceDoc->platform_id,
            'document_version_id' => $ver->id,
            'analysis_id' => null,
            'analysis_run_id' => $candRunId,
            'estimate_number' => 'ATT-CAND',
            'total_amount' => '150.00',
        ]);

        app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
            ProcessUuid::random()->value,
            $ver->id,
            $candRunId,
            1,
            $operator->id,
            'Manual promotion before rerun 1',
        ));
        usleep(5_000);

        $attachedContext = app(AnalysisRepository::class)->getRun(new ProcessUuid($initialRunId))->recipe->llm;

        // Case 1: Attached rerun #1 starts AFTER manual promotion -> MUST auto-publish and replace candidate!
        $rerun1Cmd = ProcessUuid::random();
        app(RerunAnalysisAction::class)->runFromRun(new ProcessUuid($initialRunId), $attachedContext, $rerun1Cmd, $operator->id);
        $rerun1Id = ProcessUuid::derived('analysis-command:'.$rerun1Cmd->value);
        $completeAttached($rerun1Id, 'ATT-RERUN-1', '99999999-8888-4777-8666-555555555551');

        expect(DB::table('prc_document_versions')->where('id', $ver->id)->value('published_analysis_run_id'))
            ->toBe($rerun1Id->value);

        // Case 2: Attached rerun #2 starts, THEN manual promotion occurs AFTER rerun #2 started -> MUST preserve manual promotion!
        $rerun2Cmd = ProcessUuid::random();
        app(RerunAnalysisAction::class)->runFromRun($rerun1Id, $attachedContext, $rerun2Cmd, $operator->id);
        $rerun2Id = ProcessUuid::derived('analysis-command:'.$rerun2Cmd->value);
        usleep(5_000);

        $currentRev = (int) DB::table('prc_analysis_promotions')->where('document_version_id', $ver->id)->max('selection_revision');
        app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
            ProcessUuid::random()->value,
            $ver->id,
            $candRunId,
            $currentRev,
            $operator->id,
            'Manual promotion after rerun 2 started',
        ));

        $completeAttached($rerun2Id, 'ATT-RERUN-2', '99999999-8888-4777-8666-555555555552');

        expect(DB::table('prc_document_versions')->where('id', $ver->id)->value('published_analysis_run_id'))
            ->toBe($candRunId);
    } finally {
        $wire->stop();
    }
});
