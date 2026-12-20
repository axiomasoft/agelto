<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Filament\Resources\Procurement\Documents\RelationManagers\AnalysisHistoryRelationManager;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\AnalysisRecipeRecord;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\Reuse\AnalysisReuseRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Diagnostics\AttemptFailureRepository;
use App\Repositories\Procurement\Process\Projection\RecoveryQueryRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

/**
 * Overwrites legacy `prc_analysis_runs.recipe_json` with divergent decoy JSON while keeping
 * `prc_analysis_recipes.recipe_json` intact. No-op once M1.7 drops `prc_analysis_runs.recipe_json`.
 *
 * @param  array<string, mixed>  $decoy
 */
function poisonLegacyRunRecipeJsonIfPresent(string $runId, array $decoy): void
{
    if (! Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        return;
    }

    DB::statement('ALTER TABLE prc_analysis_runs DISABLE TRIGGER prc_analysis_runs_immutable');
    try {
        DB::update(
            'UPDATE prc_analysis_runs SET recipe_json = ?::jsonb WHERE id = ?',
            [json_encode($decoy, JSON_THROW_ON_ERROR), $runId],
        );
    } finally {
        DB::statement('ALTER TABLE prc_analysis_runs ENABLE TRIGGER prc_analysis_runs_immutable');
    }
}

/**
 * @return array{document: Document, version_id: int, head_generation: int, representation_id: int, representation_hash: ContentHash}
 */
function prepareDocumentForRecipeReaderTest(
    ContentHash $preparationHash,
    string $sourceBytes,
    string $reprBytes,
): array {
    AiFixtures::storageDomains();
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-reader-test.pdf',
        'extension' => 'pdf',
    ]);
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload($sourceBytes, $domain),
    );
    $repr = DocumentStorageFixtures::upload($reprBytes, $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $source, $repr, $preparationHash): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        $coverage = new RepresentationCoverage(
            CoverageUnit::Page,
            1,
            [new DocumentRange(0, 1)],
            [],
            [new PreparePage(1, PageTextStatus::NativeText)],
            'complete',
        );

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $repr,
            $preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            AiFixtures::singlePositionMeta($repr->hash),
        );
    });

    return [
        'document' => $document,
        'version_id' => $source->id,
        'head_generation' => $source->head->generation,
        'representation_id' => $repId,
        'representation_hash' => $repr->hash,
    ];
}

/** @return array{total: int, recipe_queries: int, recipe_eager_selects: int, run_eager_selects: int} */
function measureRecipeQueries(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $recipeQueries = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'prc_analysis_recipes'),
    );
    $recipeEagerSelects = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'from "prc_analysis_recipes"'),
    );
    $runEagerSelects = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'from "prc_analysis_runs"'),
    );

    return [
        'total' => count($queries),
        'recipe_queries' => count($recipeQueries),
        'recipe_eager_selects' => count($recipeEagerSelects),
        'run_eager_selects' => count($runEagerSelects),
    ];
}

test('AnalysisRun::recipe(), resolvedRecipeJson() и recipe_json читают prc_analysis_recipes без LazyLoadingViolationException и сохраняют fallback до M1.7', function (): void {
    $window = AiFixtures::window();
    $runId = $window->run->id->value;
    $expectedModel = $window->run->recipe->llm->model;

    poisonLegacyRunRecipeJsonIfPresent($runId, [
        'llm' => ['provider' => 'decoy', 'model' => 'decoy-run-column'],
    ]);

    $wasPreventing = Model::preventsLazyLoading();
    Model::preventLazyLoading(true);

    try {
        // 1. Eager-loaded recipe(): zero extra queries, reads dictionary JSON (ignores decoy).
        $eager = AnalysisRun::query()->with('recipe')->whereKey($runId)->sole();
        expect($eager->relationLoaded('recipe'))->toBeTrue()
            ->and($eager->recipe)->toBeInstanceOf(AnalysisRecipeRecord::class)
            ->and($eager->recipe?->recipe_hash)->toBe($window->run->recipe->hash->hex);

        $eagerMetrics = measureRecipeQueries(function () use ($eager, $expectedModel): void {
            expect(data_get($eager->resolvedRecipeJson(), 'llm.model'))->toBe($expectedModel)
                ->and(data_get($eager->recipe_json, 'llm.model'))->toBe($expectedModel);
        });
        expect($eagerMetrics['total'])->toBe(0);

        // 2. Direct non-eager model with preventsLazyLoading=true (as in multi-row collections):
        //    accessing ->recipe directly enforces preventLazyLoading, while resolvedRecipeJson() / recipe_json
        //    resolve safely from prc_analysis_recipes and cache relation.
        $direct = AnalysisRun::query()->whereKey($runId)->sole();
        $direct->preventsLazyLoading = true;
        expect($direct->relationLoaded('recipe'))->toBeFalse()
            ->and(fn () => $direct->recipe)->toThrow(LazyLoadingViolationException::class);

        $directMetrics = measureRecipeQueries(function () use ($direct, $expectedModel): void {
            expect(data_get($direct->resolvedRecipeJson(), 'llm.model'))->toBe($expectedModel)
                ->and(data_get($direct->recipe_json, 'llm.model'))->toBe($expectedModel);
        });
        expect($directMetrics['recipe_queries'])->toBe(1)
            ->and($direct->relationLoaded('recipe'))->toBeTrue();

        // 3. Pre-M1.7 legacy fallback when recipe relation is explicitly null.
        if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
            $fallback = AnalysisRun::query()->whereKey($runId)->sole();
            $fallback->setRelation('recipe', null);
            expect(data_get($fallback->resolvedRecipeJson(), 'llm.model'))->toBe('decoy-run-column');
        }
    } finally {
        Model::preventLazyLoading($wasPreventing);
    }
});

test('AnalysisRepository::screenedType() и getRun() читают prc_analysis_recipes с COALESCE fallback до M1.7', function (): void {
    $base = AiFixtures::recipe();
    $attachedRecipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $base->llm,
        new CoverageStrategy(8, 1),
        analyzerVersion: AttachedEstimateContract::ANALYZER_VERSION,
    );
    $prep = prepareDocumentForRecipeReaderTest(
        $attachedRecipe->preparationHash,
        'screened-type-source',
        'screened-type-repr',
    );
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $prep['version_id'],
        representationId: $prep['representation_id'],
        representationHash: $prep['representation_hash'],
        recipe: $attachedRecipe,
        generation: 1,
        expectedDocumentHeadGeneration: $prep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'reader-compat',
        runRole: AnalysisRunRole::Default,
        inputMode: AnalysisInputMode::AttachedDocumentDialogue,
    );
    app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->storeRunLocked($run));

    poisonLegacyRunRecipeJsonIfPresent($run->id->value, [
        'analyzer_version' => 'decoy-unknown-analyzer',
        'llm' => ['provider' => 'decoy', 'model' => 'decoy-model'],
    ]);

    $repo = app(AnalysisRepository::class);
    expect($repo->screenedType($run->id, $attachedRecipe->hash, 1))->toBe(AiDocumentType::Estimate);

    $restored = $repo->getRun($run->id);
    expect($restored->recipe->hash->hex)->toBe($attachedRecipe->hash->hex)
        ->and($restored->recipe->analyzerVersion)->toBe(AttachedEstimateContract::ANALYZER_VERSION)
        ->and($restored->recipe->llm->model)->toBe($attachedRecipe->llm->model);

    // Pre-M1.7 COALESCE fallback when dictionary row is absent (tested inside a rolled-back savepoint).
    if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        DB::beginTransaction();
        try {
            DB::statement('ALTER TABLE prc_analysis_runs DISABLE TRIGGER prc_analysis_runs_immutable');
            DB::update(
                'UPDATE prc_analysis_runs SET recipe_json = ?::jsonb WHERE id = ?',
                [$attachedRecipe->json, $run->id->value],
            );
            DB::statement('ALTER TABLE prc_analysis_runs ENABLE TRIGGER prc_analysis_runs_immutable');

            DB::statement('ALTER TABLE prc_analysis_runs DROP CONSTRAINT prc_analysis_runs_recipe_hash_fkey');
            DB::statement('ALTER TABLE prc_analysis_recipes DISABLE TRIGGER prc_analysis_recipes_immutable');
            DB::delete("DELETE FROM prc_analysis_recipes WHERE recipe_hash = decode(?, 'hex')", [$attachedRecipe->hash->hex]);

            expect($repo->screenedType($run->id, $attachedRecipe->hash, 1))->toBe(AiDocumentType::Estimate)
                ->and($repo->getRun($run->id)->recipe->hash->hex)->toBe($attachedRecipe->hash->hex);
        } finally {
            DB::rollBack();
        }
    }
});

test('AnalysisRunReadRepository::decorate() и estimateSummary() вычисляют is_subscription и model_label из prc_analysis_recipes', function (): void {
    $base = AiFixtures::recipe();
    $dictContext = new PinnedLlmContext(
        'agenthub',
        'sub-account-1',
        'v1',
        'dict-subscription-model',
        'agenthub/1',
        ['billing_mode' => 'subscription_quota'],
        ['effort' => 'high'],
    );
    $dictRecipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $dictContext,
        new CoverageStrategy(8, 1),
    );
    $prep = prepareDocumentForRecipeReaderTest(
        $dictRecipe->preparationHash,
        'read-repo-source',
        'read-repo-repr',
    );
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $prep['version_id'],
        representationId: $prep['representation_id'],
        representationHash: $prep['representation_hash'],
        recipe: $dictRecipe,
        generation: 1,
        expectedDocumentHeadGeneration: $prep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'reader-compat-summary',
    );
    app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->storeRunLocked($run));

    poisonLegacyRunRecipeJsonIfPresent($run->id->value, [
        'llm' => [
            'provider' => 'decoy-provider',
            'model' => 'decoy-summary-model',
            'billing_mode' => 'metered_api',
            'options' => ['billing_mode' => 'metered_api'],
            'thinking' => ['effort' => 'low'],
        ],
    ]);

    $readRepo = app(AnalysisRunReadRepository::class);
    $decorated = $readRepo->decorate(AnalysisRun::query())
        ->where('prc_analysis_runs.id', $run->id->value)
        ->sole();
    $summary = $readRepo->estimateSummary(AnalysisRun::query())
        ->where('prc_analysis_runs.id', $run->id->value)
        ->sole();

    expect((bool) $decorated->getAttribute('is_subscription'))->toBeTrue()
        ->and($summary->getAttribute('model_label'))->toBe('agenthub / dict-subscription-model / high');
});

test('AnalysisReuseRepository::findSource() проверяет verifier_version из prc_analysis_recipes', function (): void {
    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $base->llm,
        new CoverageStrategy(8, 1),
    );
    $sharedBytes = 'identical-donor-target-pdf-bytes';
    $sharedRepr = "[page:1]\nНе смета\n";
    $donorPrep = prepareDocumentForRecipeReaderTest($recipe->preparationHash, $sharedBytes, $sharedRepr);
    $targetPrep = prepareDocumentForRecipeReaderTest($recipe->preparationHash, $sharedBytes, $sharedRepr);

    $donorRun = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $donorPrep['version_id'],
        representationId: $donorPrep['representation_id'],
        representationHash: $donorPrep['representation_hash'],
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $donorPrep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'donor-seed',
    );
    $targetRun = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $targetPrep['version_id'],
        representationId: $targetPrep['representation_id'],
        representationHash: $targetPrep['representation_hash'],
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $targetPrep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'target-seed',
    );

    app(ProcessTransaction::class)->run(function () use ($donorRun): void {
        app(AnalysisRepository::class)->storeRunLocked($donorRun);
        $screening = CanonicalJson::encode([
            'document_type' => 'contract_draft',
            'confidence' => 0.99,
            'summary' => 'Не смета',
            'estimate_cardinality' => 'none',
            'tags' => [],
        ]);
        DB::table('prc_analysis_runs')->where('id', $donorRun->id->value)->update([
            'screening_result' => $screening,
            'screening_result_schema_version' => 1,
            'screening_disposition' => 'retain',
        ]);
    });

    poisonLegacyRunRecipeJsonIfPresent($donorRun->id->value, [
        'arithmetic' => ['verifier_version' => 'decoy-wrong-verifier'],
    ]);

    $found = app(AnalysisReuseRepository::class)->findSource($targetRun, EstimateArithmeticVerifier::VERSION);
    expect($found)->not->toBeNull()
        ->and($found?->string('id'))->toBe($donorRun->id->value);
});

test('AttemptFailureRepository::record() читает coverage.minSpan из prc_analysis_recipes', function (): void {
    $base = AiFixtures::recipe();
    // minSpan = 4 -> for span = 2, (2 < 2 * 4) = true. Decoy minSpan = 1 -> (2 < 2 * 1) = false!
    $recipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $base->llm,
        new CoverageStrategy(windowSpan: 8, overlap: 1, minSpan: 4),
    );
    $prep = prepareDocumentForRecipeReaderTest($recipe->preparationHash, 'attempt-failure-src', 'attempt-failure-repr');
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $prep['version_id'],
        representationId: $prep['representation_id'],
        representationHash: $prep['representation_hash'],
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $prep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'attempt-failure-compat',
    );
    $windowId = ProcessUuid::random();
    $windowKey = 'w:0:2';
    $workId = new WorkId(ProcessUuid::random());
    $attemptId = ProcessUuid::random();

    app(ProcessTransaction::class)->run(function () use ($run, $windowId, $windowKey): void {
        app(AnalysisRepository::class)->storeRunLocked($run);
        DB::insert(
            "INSERT INTO prc_analysis_windows(id, run_id, window_key, input_hash, input_range, input_range_schema_version, expected_coverage, expected_coverage_schema_version, state, checkpoint_version)
             VALUES (?, ?, ?, decode(?, 'hex'), ?::jsonb, 1, ?::jsonb, 1, 'pending', 0)",
            [
                $windowId->value,
                $run->id->value,
                $windowKey,
                ContentHash::of('window-range-0-2')->hex,
                json_encode(['start' => 0, 'end' => 2], JSON_THROW_ON_ERROR),
                json_encode(['estimate_ordinal' => 1, 'anchors' => []], JSON_THROW_ON_ERROR),
            ],
        );
    });

    $input = new ExtractionWindowInput($run->id, $windowKey, $recipe->hash);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: $input,
        inputRevision: 1,
        intentId: null,
        cohortKey: 'default',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: ProcessUuid::random(),
        projectionMessageId: ProcessUuid::random(),
    )));
    DB::table('prc_process_work')->where('id', $workId->value->value)->update([
        'analysis_window_id' => $windowId->value,
    ]);
    DB::insert(
        "INSERT INTO prc_process_attempts (id, work_id, generation, owner_token_fingerprint, handler_version, started_at, finished_at, terminal_kind, worker_host, worker_pid)
         VALUES (?, ?, 1, decode(?, 'hex'), 'fixture-extraction/1', clock_timestamp(), clock_timestamp(), 'blocked', 'test-host', 42)",
        [$attemptId->value, $workId->value->value, LedgerFixtures::hash('attempt-tok')->hex],
    );

    poisonLegacyRunRecipeJsonIfPresent($run->id->value, [
        'coverage' => ['minSpan' => 1],
    ]);

    app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
        $workId->value->value,
        $attemptId->value,
        WorkState::Blocked,
        'chunk_conflict',
        'chunk_conflict',
        $input,
    ));

    $context = json_decode(
        (string) DB::table('prc_process_attempts')->where('id', $attemptId->value)->value('failure_context'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    expect($context['window_span'] ?? null)->toBe(2)
        ->and($context['minimum_chunk_reached'] ?? null)->toBeTrue();
});

test('RecoveryQueryRepository::unavailableCatalogAccountPredicate() читает llm context (ord=5) из prc_analysis_recipes', function (): void {
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, 'extraction/1');
    (new LlmCatalogSeeder)->run();

    $provider = Provider::query()->firstOrCreate(
        ['code' => 'agenthub'],
        ['driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []],
    );
    $model = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
    $account = LlmAccount::query()->create([
        'id' => (string) Str::uuid(),
        'provider_id' => $provider->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => 'default',
        'remote_account_id' => (string) Str::uuid(),
        'remote_provider' => 'agy',
        'label' => 'reader-compat-disabled-account',
        'budget_account_id' => 'reader-compat-budget',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'locally_enabled' => false,
        'is_available_remote' => true,
    ]);
    ExecutionTarget::query()->create([
        'id' => (string) Str::uuid(),
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gemini-4-hydrogen',
        'quota_group' => 'agy-reader-compat',
        'allowed_efforts' => ['low'],
        'default_effort' => 'low',
        'priority' => 10,
        'locally_enabled' => true,
        'is_available_remote' => true,
        'availability' => 'ready',
    ]);

    $base = AiFixtures::recipe();
    $pinned = new PinnedLlmContext(
        'agenthub',
        $account->budget_account_id,
        'v1',
        'gemini-4-hydrogen',
        'agenthub/1',
        ['connection_id' => 'default'],
        ['effort' => 'low'],
        catalogAccountId: $account->id,
    );
    $recipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $pinned,
        new CoverageStrategy(8, 1),
    );
    $prep = prepareDocumentForRecipeReaderTest($recipe->preparationHash, 'recovery-src', 'recovery-repr');
    $run = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $prep['version_id'],
        representationId: $prep['representation_id'],
        representationHash: $prep['representation_hash'],
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $prep['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'recovery-compat',
    );
    app(ProcessTransaction::class)->run(fn () => app(AnalysisRepository::class)->storeRunLocked($run));

    $workId = new WorkId(ProcessUuid::random());
    $input = new DocumentExtractionInput($run->id, $recipe->hash);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: $input,
        inputRevision: 1,
        intentId: null,
        cohortKey: 'default',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: ProcessUuid::random(),
        projectionMessageId: ProcessUuid::random(),
    )));
    DB::table('prc_process_work')->where('id', $workId->value->value)->update([
        'state' => WorkState::Blocked->value,
        'reason_code' => 'paused',
        'analysis_run_id' => $run->id->value,
    ]);

    // Poison legacy column with unrelated account so ONLY prc_analysis_recipes links to disabled $account.
    poisonLegacyRunRecipeJsonIfPresent($run->id->value, [
        'llm' => ['provider' => 'decoy', 'account' => 'unrelated', 'model' => 'unrelated'],
    ]);

    $queries = app(RecoveryQueryRepository::class);
    expect($queries->blockedByUnavailableCatalogAccount($workId))->toBeTrue()
        ->and(array_map(static fn (WorkId $id): string => $id->value->value, $queries->releasableBlocked(50)))
        ->not->toContain($workId->value->value);

    $account->update(['locally_enabled' => true]);
    expect($queries->blockedByUnavailableCatalogAccount($workId))->toBeFalse();
});

test('AnalysisHistoryRelationManager и EstimatesTable проходят с Model::preventLazyLoading(true) без N+1 и читают модель из prc_analysis_recipes', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $this->actingAs($operator);

    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Смета-N1-тест.xlsx',
        'extension' => 'xlsx',
    ]);
    $version = DocumentVersion::factory()->for($document)->create(['filename' => 'Смета-N1-тест.xlsx']);
    $representation = DocumentRepresentation::factory()->for($version, 'version')->create();
    $base = AiFixtures::recipe();

    $createRunWithEstimate = function (int $index, bool $withEstimate) use ($procurement, $version, $representation, $base): array {
        $modelName = "dict-ui-model-{$index}";
        $context = new PinnedLlmContext(
            'gemini',
            "acc-{$index}",
            'v1beta',
            $modelName,
            'route/1',
            [],
            ['effort' => 'medium'],
        );
        $recipe = (new AnalysisRecipeFactory)->make(
            $base->preparationHash,
            $context,
            new CoverageStrategy(8, 1),
        );
        $runId = ProcessUuid::random()->value;

        DB::table('prc_analysis_recipes')->insertOrIgnore([
            'recipe_hash' => DB::raw("decode('{$recipe->hash->hex}', 'hex')"),
            'recipe_json' => $recipe->json,
            'created_at' => now(),
        ]);

        $row = [
            'id' => $runId,
            'document_version_id' => $version->id,
            'representation_id' => $representation->id,
            'representation_hash' => DB::raw("decode('{$representation->content_hash}', 'hex')"),
            'recipe_schema_version' => AnalysisRecipe::CODEC_VERSION,
            'recipe_hash' => DB::raw("decode('{$recipe->hash->hex}', 'hex')"),
            'generation' => $index,
            'expected_document_head_generation' => 1,
            'expected_analysis_generation' => $index,
            'requested_reason' => 'prepared_backlog',
            'publication_status' => 'unpublished',
            'run_role' => 'candidate',
            'input_mode' => 'windowed_structured',
        ];
        if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
            $row['recipe_json'] = $recipe->json;
        }
        DB::table('prc_analysis_runs')->insert($row);

        poisonLegacyRunRecipeJsonIfPresent($runId, [
            'llm' => ['provider' => 'decoy', 'model' => 'decoy-ui-column-model'],
        ]);

        $estimate = null;
        if ($withEstimate) {
            $estimate = Estimate::factory()->create([
                'procurement_id' => $procurement->id,
                'platform_id' => $procurement->platform_id,
                'document_version_id' => $version->id,
                'analysis_id' => null,
                'analysis_run_id' => $runId,
                'ordinal' => $index,
                'estimate_number' => "EST-{$index}",
            ]);
        }

        return ['run_id' => $runId, 'model' => $modelName, 'estimate' => $estimate];
    };

    $first = $createRunWithEstimate(1, true);
    $second = $createRunWithEstimate(2, true);
    DB::table('prc_document_versions')->where('id', $version->id)->update([
        'published_analysis_run_id' => $first['run_id'],
    ]);

    $wasPreventing = Model::preventsLazyLoading();
    Model::preventLazyLoading(true);

    try {
        // Warmup.
        Livewire::test(AnalysisHistoryRelationManager::class, [
            'ownerRecord' => $document,
            'pageClass' => ViewDocument::class,
        ])->assertSuccessful();

        $renderHistory = static fn () => Livewire::test(AnalysisHistoryRelationManager::class, [
            'ownerRecord' => $document,
            'pageClass' => ViewDocument::class,
        ])
            ->assertSuccessful()
            ->assertSee($first['model'])
            ->assertSee($second['model'])
            ->assertDontSee('decoy-ui-column-model');

        $historySmall = measureRecipeQueries($renderHistory);

        $assertEstimatesValues = static function (int $expectedCount) use ($first, $second): void {
            $component = Livewire::test(ListEstimates::class)
                ->set('tableFilters.primary.value', 'all')
                ->assertSuccessful()
                ->assertTableColumnStateSet('model', $first['model'], $first['estimate'])
                ->assertTableColumnStateSet('model', $second['model'], $second['estimate'])
                ->assertDontSee('decoy-ui-column-model');

            $records = $component->instance()->getTableRecords();
            expect($records)->toHaveCount($expectedCount);

            $zeroQueryMetrics = measureRecipeQueries(static function () use ($records): void {
                foreach ($records as $record) {
                    expect($record)->toBeInstanceOf(Estimate::class)
                        ->and($record->relationLoaded('analysisRun'))->toBeTrue()
                        ->and($record->analysisRun?->relationLoaded('recipe'))->toBeTrue()
                        ->and(data_get($record->analysisRun?->resolvedRecipeJson(), 'llm.model'))->toStartWith('dict-ui-model-');
                }
            });
            expect($zeroQueryMetrics['total'])->toBe(0);
        };

        $assertEstimatesValues(2);

        $renderEstimatesSinglePass = static fn () => Livewire::withQueryParams([
            'filters' => ['primary' => ['value' => 'all']],
        ])->test(ListEstimates::class)->assertSuccessful();

        // Warmup EstimatesTable single render.
        $renderEstimatesSinglePass();
        $estimatesSmall = measureRecipeQueries($renderEstimatesSinglePass);

        // Add 6 more runs and estimates with distinct recipes: query count must remain constant (no N+1).
        for ($i = 3; $i <= 8; $i++) {
            $createRunWithEstimate($i, true);
        }

        $historyLarge = measureRecipeQueries($renderHistory);
        $estimatesLarge = measureRecipeQueries($renderEstimatesSinglePass);
        $assertEstimatesValues(8);

        expect($historySmall['recipe_eager_selects'])->toBe(1)
            ->and($historyLarge['total'])->toBe($historySmall['total'])
            ->and($historyLarge['recipe_queries'])->toBe($historySmall['recipe_queries'])
            ->and($historyLarge['recipe_eager_selects'])->toBe(1)
            ->and($estimatesSmall['recipe_queries'])->toBe(1)
            ->and($estimatesSmall['recipe_eager_selects'])->toBe(1)
            ->and($estimatesSmall['run_eager_selects'])->toBe(1)
            ->and($estimatesLarge['recipe_queries'])->toBe(1)
            ->and($estimatesLarge['recipe_eager_selects'])->toBe(1)
            ->and($estimatesLarge['run_eager_selects'])->toBe(1);
    } finally {
        Model::preventLazyLoading($wasPreventing);
    }
});

test('параллельное чтение рецепта из prc_analysis_recipes несколькими сессиями не берёт write-блокировок и использует PK lookup', function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();

    $window = AiFixtures::window();
    $runId = $window->run->id->value;
    $recipeHashHex = $window->run->recipe->hash->hex;
    $runIdExport = var_export($runId, true);

    $readerWorker = <<<PHP
        return \\Illuminate\\Support\\Facades\\DB::transaction(static function (): array {
            \$pid = (int) \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            \$snapshot = app(\\App\\Repositories\\Procurement\\Ai\\AnalysisRepository::class)
                ->getRun(new \\App\\Dto\\Procurement\\Process\\Primitives\\ProcessUuid({$runIdExport}));
            \$writeLocks = (int) (\\Illuminate\\Support\\Facades\\DB::selectOne(
                "SELECT count(*) AS cnt
                 FROM pg_locks l
                 JOIN pg_class c ON c.oid = l.relation
                 WHERE l.pid = pg_backend_pid()
                   AND c.relname = 'prc_analysis_recipes'
                   AND l.mode NOT IN ('AccessShareLock')",
            )->cnt ?? 0);

            return [
                'pid' => \$pid,
                'recipe_hash' => \$snapshot->recipe->hash->hex,
                'recipe_json' => \$snapshot->recipe->json,
                'write_locks' => \$writeLocks,
            ];
        });
        PHP;

    $results = ConcurrentTransactions::concurrently([
        'reader_a' => $readerWorker,
        'reader_b' => $readerWorker,
    ]);

    expect($results['reader_a']['pid'])->not->toBe($results['reader_b']['pid'])
        ->and($results['reader_a']['recipe_hash'])->toBe($recipeHashHex)
        ->and($results['reader_b']['recipe_hash'])->toBe($recipeHashHex)
        ->and($results['reader_a']['recipe_json'])->toBe($results['reader_b']['recipe_json'])
        ->and($results['reader_a']['write_locks'])->toBe(0)
        ->and($results['reader_b']['write_locks'])->toBe(0);

    // Direct PK lookup by bytea recipe_hash uses prc_analysis_recipes_pkey.
    $plan = DB::transaction(static function () use ($recipeHashHex): string {
        DB::statement('SET LOCAL enable_seqscan = off');
        $lines = array_map(
            static fn (object $r): string => (string) ($r->{'QUERY PLAN'} ?? ''),
            DB::select(
                "EXPLAIN (COSTS OFF) SELECT recipe_json FROM prc_analysis_recipes WHERE recipe_hash = decode(?, 'hex')",
                [$recipeHashHex],
            ),
        );

        return implode("\n", $lines);
    });

    expect($plan)->toContain('prc_analysis_recipes_pkey');
});
