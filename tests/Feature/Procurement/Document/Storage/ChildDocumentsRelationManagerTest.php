<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\DiscoveredPage;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\RowType;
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
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Webmozart\Assert\Assert;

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
    $reusedRecipeHash = hash('sha256', 'reused-recipe-'.$reusedRunId);
    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
        'recipe_json' => json_encode(['llm' => ['provider' => 'gemini', 'model' => 'gemini-4-neon']], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);
    DB::table('prc_analysis_runs')->insert([
        'id' => $reusedRunId,
        'document_version_id' => $reusedVersion->id,
        'representation_id' => $reusedReprId,
        'representation_hash' => $sourceRow->representation_hash,
        'recipe_schema_version' => 1,
        'recipe_hash' => DB::raw("decode('{$reusedRecipeHash}', 'hex')"),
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

/** @param list<string> $responses */
function finishDocumentWork(WireFixture $wire, ExecutionTarget $target, WorkId $work, ScreeningInput|ExtractionWindowInput $input, array $responses): void
{
    $handler = $input instanceof ScreeningInput ? app(ScreeningHandler::class) : app(ExtractionHandler::class);
    $job = null;
    $operation = null;
    for ($tick = 0; $tick < 24; $tick++) {
        if ($job === null && $responses !== []) {
            $job = ProcessUuid::random()->value;
            AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => $job, 'status' => 'QUEUED'], 202, 'POST');
        }
        if ($operation !== null) {
            AgentHubFixtures::tickRemote(Assert::string($operation->physical_call_id));
        }
        $lease = FinalizeFixtures::rerun($work);
        $outcome = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
        $completion = app(WorkFinalizer::class)->finish($lease, $outcome);
        if ($outcome instanceof StageSucceeded) {
            expect($completion->state?->value)->toBe('succeeded')
                ->and($responses)->toBe([]);

            return;
        }
        if ($outcome instanceof StagePartial) {
            if ($operation !== null) {
                $job = $operation = null;
            }

            continue;
        }
        expect($outcome)->toBeInstanceOf(StageDeferred::class);
        if ($operation === null && $job !== null) {
            $operation = DB::table('llm_async_operations')->where('remote_job_id', $job)
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
            $canonicalPayload = Assert::string(array_shift($responses));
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
        }
    }
    throw new LogicException('Задание AgentHub не завершилось за 24 доставки.');
}

function publishDocumentWindows(WireFixture $wire, ExecutionTarget $target, AnalysisRunSnapshot $run, string $number): void
{
    expect($run->usesPositionPlan())->toBeTrue();
    LlmRoutingPolicy::query()->updateOrCreate(
        ['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 0],
        [
            'model_id' => $target->model_id,
            'preferred_execution_via' => 'agenthub_cli',
            'pinned_account_id' => $target->account_id,
            'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
            'effort' => 'low',
            'criteria' => ['requires_raw_pdf_vision' => false],
            'is_active' => true,
        ],
    );
    $screening = DB::table('prc_process_work')->where('document_version_id', $run->documentVersionId)
        ->where('stage', 'screening')->where('state', 'ready')->soleValue('id');
    $discovery = new PageDiscoveryOutput(array_map(static fn (int $page): DiscoveredPage => new DiscoveredPage($page, 1), range(0, 3)), []);
    finishDocumentWork($wire, $target, new WorkId(new ProcessUuid(Assert::string($screening))),
        new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
        [ScreeningRuntimeFixtures::raw(), $discovery->toJson()]);

    $windows = DB::table('prc_analysis_windows as aw')->join('prc_process_work as w', 'w.analysis_window_id', '=', 'aw.id')
        ->where('aw.run_id', $run->id->value)->orderBy('aw.window_key')->get(['w.id', 'aw.window_key']);
    expect($windows)->toHaveCount(4);
    foreach ($windows as $page => $window) {
        // Точный манифест PageRuntimeFixtures содержит три позиции на первой странице и по одной на остальных.
        $rows = [];
        foreach (($page === 0 ? [1, 2, 3] : [$page + 3]) as $line => $position) {
            $price = ($position * 10).'.00';
            $row = new EstimateRow($page * 100000 + $line, RowType::Item, 'Работа', source_position_number: (string) $position,
                unit: 'шт', quantity: '1', unit_price_curr: $price, total_price_curr: $price);
            $rows[] = new AnchoredEstimateRow(1, "page:{$page}:line:{$line}", $page, $row);
        }
        $output = new PageExtractionOutputV2($rows, [], [$page], estimate_number: $number);
        finishDocumentWork($wire, $target, new WorkId(new ProcessUuid(Assert::string($window->id))),
            new ExtractionWindowInput($run->id, Assert::string($window->window_key), $run->recipe->hash), [$output->toJson()]);
    }

    $id = DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id');
    $lease = FinalizeFixtures::running(new WorkId(new ProcessUuid(Assert::string($id))));
    $outcome = app(PublicationHandler::class)->execute(
        new PublicationInput($run->id, $run->recipe->hash, $run->generation),
        app(ExecutionContextFactory::class)->open($lease),
    );
    expect($outcome)->toBeInstanceOf(StageSucceeded::class);
    app(WorkFinalizer::class)->finish($lease, $outcome);
}

test('ManualDocumentAnalysis маршрутизирует AttachedDocumentDialogue через скрининг и окна до публикации, завершает запрос при reuse-попадании и поддерживает force_fresh поверх reuse', function (): void {
    $wire = new WireFixture;
    try {
        // Prepare source document BEFORE installing AgentHubFixtures so FinancialFixtures::reset() does not wipe agenthub-fixture ledger
        [$sourceRun] = PageRuntimeFixtures::prepared(analyzerVersion: AnalysisRecipe::POSITION_ANALYZER);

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

        $sourceVer = DocumentVersion::query()->findOrFail($sourceRun->documentVersionId);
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
            ->where('id', $sourceRun->representationId)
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
        expect($attachedRun->inputMode)->toBe(AnalysisInputMode::AttachedDocumentDialogue);
        publishDocumentWindows($wire, $target, $attachedRun, 'ATT-100');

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

test('PublicationRepository отсекает ручное продвижение по work.created_at для повторного запуска AgentHub до и после старта перепрогона', function (): void {
    $wire = new WireFixture;
    try {
        [$sourceRun] = PageRuntimeFixtures::prepared(analyzerVersion: AnalysisRecipe::POSITION_ANALYZER);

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

        $sourceVer = DocumentVersion::query()->findOrFail($sourceRun->documentVersionId);
        $sourceDoc = Document::query()->findOrFail($sourceVer->document_id);
        $sourceBlob = DB::table('prc_document_blobs')
            ->where('id', $sourceVer->blob_id)
            ->selectRaw("id, size_bytes, disk, object_key, encode(content_hash, 'hex') AS content_hash_hex")
            ->sole();
        $sourceRepr = DB::table('prc_document_representations')
            ->where('id', $sourceRun->representationId)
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

        $initialRunId = (string) DB::table('prc_document_versions')->where('id', $ver->id)->value('current_analysis_run_id');
        publishDocumentWindows($wire, $target, app(AnalysisRepository::class)->getRun(new ProcessUuid($initialRunId)), 'ATT-INIT');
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
        publishDocumentWindows($wire, $target, app(AnalysisRepository::class)->getRun($rerun1Id), 'ATT-RERUN-1');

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

        publishDocumentWindows($wire, $target, app(AnalysisRepository::class)->getRun($rerun2Id), 'ATT-RERUN-2');

        expect(DB::table('prc_document_versions')->where('id', $ver->id)->value('published_analysis_run_id'))
            ->toBe($candRunId);
    } finally {
        $wire->stop();
    }
});
