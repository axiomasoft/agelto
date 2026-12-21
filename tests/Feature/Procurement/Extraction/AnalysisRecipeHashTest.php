<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Ai\AnalysisRecipeRecord;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\Recipes\AnalysisRecipeRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Carbon\CarbonImmutable;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('analysis-execution');

/**
 * @return array{document_id: int, version_id: int, head_generation: int, representation_id: int, representation_hash: ContentHash}
 */
function createPreparedVersionForRecipeTest(ContentHash $preparationHash, string $payloadSuffix): array
{
    AiFixtures::storageDomains();
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('recipe-hash-source-'.$payloadSuffix, $domain),
    );
    $representation = DocumentStorageFixtures::upload('recipe-hash-repr-'.$payloadSuffix, $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($source, $representation, $preparationHash, $domain): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $representation,
            $preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });

    return [
        'document_id' => $document->id,
        'version_id' => $source->id,
        'head_generation' => $source->head->generation,
        'representation_id' => $repId,
        'representation_hash' => $representation->hash,
    ];
}

function loadAnalysisRecipesMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_20_100000_analysis_recipes_add_hash.php');

    return $migration;
}

function loadAnalysisRecipesDropJsonMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_20_130000_analysis_recipes_drop_json.php');

    return $migration;
}

function resetRecipeHashFixtures(): void
{
    StoredDocumentFixtures::reset();
    DB::statement('TRUNCATE prc_analysis_runs, prc_analysis_recipes CASCADE');
}

test('схема prc_analysis_recipes, триггер неизменяемости, CHECK, validated FK и read-only модель работают строго', function (): void {
    resetRecipeHashFixtures();

    $columns = collect(DB::select(
        "SELECT column_name, data_type, is_nullable
         FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'prc_analysis_recipes'
         ORDER BY ordinal_position",
    ))->keyBy('column_name');

    expect($columns->keys()->all())->toBe(['recipe_hash', 'recipe_json', 'created_at'])
        ->and($columns['recipe_hash']->data_type)->toBe('bytea')
        ->and($columns['recipe_hash']->is_nullable)->toBe('NO')
        ->and($columns['recipe_json']->data_type)->toBe('jsonb')
        ->and($columns['recipe_json']->is_nullable)->toBe('NO')
        ->and($columns['created_at']->data_type)->toBe('timestamp with time zone')
        ->and($columns['created_at']->is_nullable)->toBe('NO');

    $runRecipeJsonColumn = DB::selectOne(
        "SELECT data_type, is_nullable
         FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'prc_analysis_runs' AND column_name = 'recipe_json'",
    );
    if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        expect($runRecipeJsonColumn)->not->toBeNull()
            ->and($runRecipeJsonColumn->data_type)->toBe('jsonb')
            ->and($runRecipeJsonColumn->is_nullable)->toBe('NO');
    } else {
        expect($runRecipeJsonColumn)->toBeNull();
    }

    $fk = DB::selectOne(
        "SELECT contype, convalidated, pg_get_constraintdef(oid) AS definition
         FROM pg_constraint
         WHERE conname = 'prc_analysis_runs_recipe_hash_fkey'
           AND conrelid = 'public.prc_analysis_runs'::regclass",
    );
    expect($fk)->not->toBeNull()
        ->and($fk->contype)->toBe('f')
        ->and($fk->convalidated)->toBeTrue()
        ->and($fk->definition)->toBe('FOREIGN KEY (recipe_hash) REFERENCES prc_analysis_recipes(recipe_hash)');

    // CHECK constraints: invalid hash length (!= 32 bytes) and non-object recipe_json.
    $validHash = ContentHash::of('check-constraint-test')->hex;
    expect(LedgerFixtures::sqlState(fn () => DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json) VALUES (decode('00', 'hex'), '{}'::jsonb)",
    )))->toBe('23514');

    foreach (['[]', '"scalar"', '123', 'true'] as $nonObjectJson) {
        expect(LedgerFixtures::sqlState(fn () => DB::insert(
            "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json) VALUES (decode(?, 'hex'), ?::jsonb)",
            [$validHash, $nonObjectJson],
        )))->toBe('23514');
    }

    // Dual-write through AnalysisRepository::storeRunLocked() + read-only Eloquent model + immutability trigger.
    $window = AiFixtures::window();
    $recipeHash = $window->run->recipe->hash;

    $record = AnalysisRecipeRecord::query()
        ->forHash($recipeHash)
        ->sole();

    expect($record->recipe_hash)->toBe($recipeHash->hex)
        ->and($record->recipe_json)->toBeArray()
        ->and($record->recipe_json['version'] ?? null)->toBe(AnalysisRecipe::CODEC_VERSION)
        ->and($record->created_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and(fn () => $record->save())->toThrow(LogicException::class)
        ->and(fn () => $record->delete())->toThrow(LogicException::class);

    expect(LedgerFixtures::sqlState(fn () => DB::update(
        "UPDATE prc_analysis_recipes SET recipe_json = '{}'::jsonb WHERE recipe_hash = decode(?, 'hex')",
        [$recipeHash->hex],
    )))->toBe('23514');

    expect(LedgerFixtures::sqlState(fn () => DB::delete(
        "DELETE FROM prc_analysis_recipes WHERE recipe_hash = decode(?, 'hex')",
        [$recipeHash->hex],
    )))->toBe('23514');
});

test('AnalysisRepository делает dual-write через Recipes/AnalysisRecipeRepository в insertRunLocked и startReusedRunLocked, конфликты не глотаются', function (): void {
    resetRecipeHashFixtures();

    $recipes = app(AnalysisRecipeRepository::class);
    $analysisRepo = app(AnalysisRepository::class);

    // ensureLocked requires caller transaction.
    $recipeA = AiFixtures::recipe();
    expect(fn () => $recipes->ensureLocked($recipeA->hash, $recipeA->json))
        ->toThrow(LogicException::class);

    // Dual-write via insertRunLocked (storeRunLocked).
    $window = AiFixtures::window(recipe: $recipeA);
    $storedJson = $recipes->findJsonByHash($recipeA->hash);

    expect($storedJson)->not->toBeNull()
        ->and(AnalysisRecipe::restore($storedJson, AnalysisRecipe::CODEC_VERSION))->toEqual($recipeA)
        ->and(DB::table('prc_analysis_recipes')->count())->toBe(1);
    if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        expect(DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->value('recipe_json'))->not->toBeNull();
    }

    // Idempotent ensureLocked with same JSON and key-reordered equivalent JSON.
    $decoded = json_decode($recipeA->json, true, flags: JSON_THROW_ON_ERROR);
    $reordered = json_encode(array_reverse($decoded, preserve_keys: true), JSON_THROW_ON_ERROR);
    app(ProcessTransaction::class)->run(function () use ($recipes, $recipeA, $reordered): void {
        $recipes->ensureLocked($recipeA->hash, $recipeA->json);
        $recipes->ensureLocked($recipeA->hash, $reordered);
    });
    expect(DB::table('prc_analysis_recipes')->count())->toBe(1);

    // Conflict via repository (same recipe_hash, different recipe_json) must raise DomainException.
    $tampered = $decoded;
    $tampered['currency'] = 'USD';
    $tamperedJson = json_encode($tampered, JSON_THROW_ON_ERROR);
    expect(fn () => app(ProcessTransaction::class)->run(function () use ($recipes, $recipeA, $tamperedJson): void {
        $recipes->ensureLocked($recipeA->hash, $tamperedJson);
    }))->toThrow(DomainException::class, $recipeA->hash->hex);

    // Dual-write via startReusedRunLocked with a second distinct recipe (same preparationHash).
    $recipeB = AiFixtures::recipe(
        context: new PinnedLlmContext(
            'fixture-provider',
            'fixture-account-2',
            'fixture-api/1',
            'fixture-model-2',
            'route/1',
            ['max_output_tokens' => 4096],
            ['enabled' => false],
        ),
    );
    expect($recipeB->hash->hex)->not->toBe($recipeA->hash->hex)
        ->and($recipes->findJsonByHash($recipeB->hash))->toBeNull();

    $prepared = createPreparedVersionForRecipeTest($recipeB->preparationHash, 'reused-target');
    $reusedRun = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $prepared['version_id'],
        representationId: $prepared['representation_id'],
        representationHash: $prepared['representation_hash'],
        recipe: $recipeB,
        generation: 1,
        expectedDocumentHeadGeneration: $prepared['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'reuse-test',
    );

    $started = app(ProcessTransaction::class)->run(fn (): bool => $analysisRepo->startReusedRunLocked(
        documentId: $prepared['document_id'],
        run: $reusedRun,
        reusedFromRunId: $window->run->id,
        complexityTier: 'low',
        analysisTrack: 'standard',
        screeningResultJson: '{"document_type":"estimate","disposition":"extract"}',
        screeningResultSchemaVersion: 1,
        screeningDisposition: 'extract',
    ));

    expect($started)->toBeTrue()
        ->and(DB::table('prc_analysis_recipes')->count())->toBe(2)
        ->and(AnalysisRecipe::restore((string) $recipes->findJsonByHash($recipeB->hash), AnalysisRecipe::CODEC_VERSION))->toEqual($recipeB);
    if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        expect(DB::table('prc_analysis_runs')->where('id', $reusedRun->id->value)->value('recipe_json'))->not->toBeNull();
    }

    // Conflict in startReusedRunLocked must also fail closed via ensureLocked().
    $recipeC = AiFixtures::recipe(
        context: new PinnedLlmContext(
            'fixture-provider',
            'fixture-account-3',
            'fixture-api/1',
            'fixture-model-3',
            'route/1',
            ['max_output_tokens' => 4096],
            ['enabled' => false],
        ),
    );
    app(ProcessTransaction::class)->run(function () use ($recipes, $recipeC): void {
        $recipes->ensureLocked($recipeC->hash, '{"version":2,"conflict":true}');
    });

    $preparedConflict = createPreparedVersionForRecipeTest($recipeC->preparationHash, 'reused-conflict');
    $conflictRun = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $preparedConflict['version_id'],
        representationId: $preparedConflict['representation_id'],
        representationHash: $preparedConflict['representation_hash'],
        recipe: $recipeC,
        generation: 1,
        expectedDocumentHeadGeneration: $preparedConflict['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'reuse-conflict-test',
    );

    expect(fn () => app(ProcessTransaction::class)->run(fn (): bool => $analysisRepo->startReusedRunLocked(
        documentId: $preparedConflict['document_id'],
        run: $conflictRun,
        reusedFromRunId: $window->run->id,
        complexityTier: 'low',
        analysisTrack: 'standard',
        screeningResultJson: '{"document_type":"estimate","disposition":"extract"}',
        screeningResultSchemaVersion: 1,
        screeningDisposition: 'extract',
    )))->toThrow(DomainException::class, $recipeC->hash->hex);
});

test('переходный BEFORE INSERT триггер пропускает raw-SQL вставки до M1.7 и отклоняет коллизию с 23514', function (): void {
    resetRecipeHashFixtures();

    $recipe = AiFixtures::recipe();
    $preparedA = createPreparedVersionForRecipeTest($recipe->preparationHash, 'raw-insert-a');
    $preparedB = createPreparedVersionForRecipeTest($recipe->preparationHash, 'raw-insert-b');

    $rawHash = ContentHash::of('raw-sql-before-m17-hash')->hex;
    $rawJson = '{"version":2,"source":"raw-sql-insert"}';

    if (! Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
        // Post-M1.7: transitional trigger is removed and FK requires dictionary row to exist first.
        expect(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'prc_analysis_runs_sync_recipe_before_insert'"))->toBeNull()
            ->and(LedgerFixtures::sqlState(fn () => DB::insert(
                "INSERT INTO prc_analysis_runs (
                    id, document_version_id, representation_id, representation_hash,
                    recipe_schema_version, recipe_hash,
                    generation, expected_document_head_generation, expected_analysis_generation,
                    requested_reason, publication_status
                ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), 2, decode(?, 'hex'), 1, ?, 2, 'raw-sql-missing-dict', 'unpublished')",
                [
                    LedgerFixtures::uuid()->value,
                    $preparedA['version_id'],
                    $preparedA['representation_id'],
                    $preparedA['representation_hash']->hex,
                    $rawHash,
                    $preparedA['head_generation'],
                ],
            )))->toBe('23503');

        DB::insert(
            "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
             VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())",
            [$rawHash, $rawJson],
        );
        DB::insert(
            "INSERT INTO prc_analysis_runs (
                id, document_version_id, representation_id, representation_hash,
                recipe_schema_version, recipe_hash,
                generation, expected_document_head_generation, expected_analysis_generation,
                requested_reason, publication_status
            ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), 2, decode(?, 'hex'), 1, ?, 2, 'raw-sql-dict-backed', 'unpublished')",
            [
                LedgerFixtures::uuid()->value,
                $preparedA['version_id'],
                $preparedA['representation_id'],
                $preparedA['representation_hash']->hex,
                $rawHash,
                $preparedA['head_generation'],
            ],
        );

        expect(DB::table('prc_analysis_recipes')->count())->toBe(1)
            ->and(app(AnalysisRecipeRepository::class)->findJsonByHash(new ContentHash($rawHash)))->not->toBeNull()
            ->and(fn () => app(ProcessTransaction::class)->run(
                fn () => app(AnalysisRecipeRepository::class)->ensureLocked(
                    new ContentHash($rawHash),
                    '{"version":2,"source":"different-payload"}',
                ),
            ))->toThrow(DomainException::class, $rawHash);

        return;
    }

    DB::insert(
        "INSERT INTO prc_analysis_runs (
            id, document_version_id, representation_id, representation_hash,
            recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation,
            requested_reason, publication_status
        ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'raw-sql-fixture', 'unpublished')",
        [
            LedgerFixtures::uuid()->value,
            $preparedA['version_id'],
            $preparedA['representation_id'],
            $preparedA['representation_hash']->hex,
            $rawJson,
            $rawHash,
            $preparedA['head_generation'],
        ],
    );

    expect(DB::table('prc_analysis_recipes')->count())->toBe(1)
        ->and(app(AnalysisRecipeRepository::class)->findJsonByHash(new ContentHash($rawHash)))->not->toBeNull();

    // Same recipe_hash with different recipe_json via raw INSERT must fail with 23514.
    expect(LedgerFixtures::sqlState(fn () => DB::insert(
        "INSERT INTO prc_analysis_runs (
            id, document_version_id, representation_id, representation_hash,
            recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation,
            requested_reason, publication_status
        ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'raw-sql-conflict', 'unpublished')",
        [
            LedgerFixtures::uuid()->value,
            $preparedB['version_id'],
            $preparedB['representation_id'],
            $preparedB['representation_hash']->hex,
            '{"version":2,"source":"different-payload"}',
            $rawHash,
            $preparedB['head_generation'],
        ],
    )))->toBe('23514');
});

test('миграция делает 1-к-1 backfill по существующему recipe_hash, падает fail-closed при коллизии и чисто откатывается в down()', function (): void {
    resetRecipeHashFixtures();

    $migration = loadAnalysisRecipesMigration();
    $dropMigration = loadAnalysisRecipesDropJsonMigration();
    $wasDropped = ! Schema::hasColumn('prc_analysis_runs', 'recipe_json');
    $recipe1 = AiFixtures::recipe();
    $recipe2 = AiFixtures::recipe(
        context: new PinnedLlmContext(
            'fixture-provider',
            'fixture-account-bf',
            'fixture-api/1',
            'fixture-model-bf',
            'route/1',
            ['max_output_tokens' => 4096],
            ['enabled' => false],
        ),
    );
    $p1 = createPreparedVersionForRecipeTest($recipe1->preparationHash, 'bf-1');
    $p2 = createPreparedVersionForRecipeTest($recipe1->preparationHash, 'bf-2');
    $p3 = createPreparedVersionForRecipeTest($recipe2->preparationHash, 'bf-3');

    try {
        if ($wasDropped) {
            $dropMigration->down();
        }

        // 1. Verify down() removes trigger, FK, immutability trigger, and table cleanly.
        $migration->down();

        expect(DB::selectOne("SELECT to_regclass('public.prc_analysis_recipes') AS tbl")->tbl)->toBeNull()
            ->and(DB::selectOne("SELECT 1 FROM pg_constraint WHERE conname = 'prc_analysis_runs_recipe_hash_fkey'"))->toBeNull()
            ->and(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'prc_analysis_runs_sync_recipe_before_insert'"))->toBeNull()
            ->and(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'prc_analysis_recipes_immutable'"))->toBeNull();

        // 2. Insert existing prc_analysis_runs rows (2 sharing recipe1->hash, 1 with recipe2->hash).
        // Note: recipe1->hash is SHA-256 of PHP CanonicalJson (no spaces), which differs from PG sha256(recipe_json::text).
        foreach ([
            [$p1, $recipe1->json, $recipe1->hash->hex],
            [$p2, $recipe1->json, $recipe1->hash->hex],
            [$p3, $recipe2->json, $recipe2->hash->hex],
        ] as [$prepared, $json, $hashHex]) {
            DB::insert(
                "INSERT INTO prc_analysis_runs (
                    id, document_version_id, representation_id, representation_hash,
                    recipe_json, recipe_schema_version, recipe_hash,
                    generation, expected_document_head_generation, expected_analysis_generation,
                    requested_reason, publication_status
                ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'backfill-fixture', 'unpublished')",
                [
                    LedgerFixtures::uuid()->value,
                    $prepared['version_id'],
                    $prepared['representation_id'],
                    $prepared['representation_hash']->hex,
                    $json,
                    $hashHex,
                    $prepared['head_generation'],
                ],
            );
        }

        // 3. Run up(): backfill uses existing recipe_hash 1-to-1 and validates FK.
        $migration->up();

        $storedHashes = collect(DB::select("SELECT encode(recipe_hash, 'hex') AS hex FROM prc_analysis_recipes ORDER BY hex"))
            ->pluck('hex')
            ->all();
        $expectedHashes = [$recipe1->hash->hex, $recipe2->hash->hex];
        sort($expectedHashes);

        expect($storedHashes)->toBe($expectedHashes)
            ->and(AnalysisRecipe::restore((string) app(AnalysisRecipeRepository::class)->findJsonByHash($recipe1->hash), AnalysisRecipe::CODEC_VERSION))->toEqual($recipe1)
            ->and(AnalysisRecipe::restore((string) app(AnalysisRecipeRepository::class)->findJsonByHash($recipe2->hash), AnalysisRecipe::CODEC_VERSION))->toEqual($recipe2);

        // Idempotent repeat of backfill INSERT does not create duplicates.
        $inserted = DB::affectingStatement(
            'INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
             SELECT DISTINCT ON (recipe_hash) recipe_hash, recipe_json, clock_timestamp()
             FROM prc_analysis_runs
             ORDER BY recipe_hash, id
             ON CONFLICT (recipe_hash) DO NOTHING',
        );
        expect($inserted)->toBe(0)
            ->and(DB::table('prc_analysis_recipes')->count())->toBe(2);

        // 4. Fail-closed backfill collision: roll back, insert 2 runs with same recipe_hash and different recipe_json, run up() inside TX.
        $migration->down();
        DB::statement('TRUNCATE prc_analysis_runs CASCADE');
        $c1 = createPreparedVersionForRecipeTest($recipe1->preparationHash, 'collision-1');
        $c2 = createPreparedVersionForRecipeTest($recipe1->preparationHash, 'collision-2');

        $collisionHash = ContentHash::of('backfill-collision-hash')->hex;
        foreach ([
            [$c1, '{"version":2,"variant":"alpha"}'],
            [$c2, '{"version":2,"variant":"beta"}'],
        ] as [$prepared, $json]) {
            DB::insert(
                "INSERT INTO prc_analysis_runs (
                    id, document_version_id, representation_id, representation_hash,
                    recipe_json, recipe_schema_version, recipe_hash,
                    generation, expected_document_head_generation, expected_analysis_generation,
                    requested_reason, publication_status
                ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'collision-fixture', 'unpublished')",
                [
                    LedgerFixtures::uuid()->value,
                    $prepared['version_id'],
                    $prepared['representation_id'],
                    $prepared['representation_hash']->hex,
                    $json,
                    $collisionHash,
                    $prepared['head_generation'],
                ],
            );
        }

        $sqlState = LedgerFixtures::sqlState(fn () => DB::transaction(static fn () => $migration->up()));

        expect($sqlState)->toBe('23514')
            ->and(DB::selectOne("SELECT to_regclass('public.prc_analysis_recipes') AS tbl")->tbl)->toBeNull();
    } finally {
        DB::statement('TRUNCATE prc_analysis_runs CASCADE');
        if (DB::selectOne("SELECT to_regclass('public.prc_analysis_recipes') AS tbl")->tbl === null) {
            $migration->up();
        }
        if ($wasDropped && Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
            $dropMigration->up();
        }
    }
});

test('конкурентная вставка одинакового рецепта через ensureLocked и raw-SQL sync-триггер не даёт 23505/23503 и оставляет ровно 1 строку', function (): void {
    resetRecipeHashFixtures();

    // 1. Concurrent ensureLocked() from two real PostgreSQL connections.
    $recipe = AiFixtures::recipe();
    $hashExport = var_export($recipe->hash->hex, true);
    $jsonExport = var_export($recipe->json, true);

    $ensureWorker = <<<PHP
        return \\Illuminate\\Support\\Facades\\DB::transaction(static function (): array {
            \$pid = (int) \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            app(\\App\\Repositories\\Procurement\\Ai\\Recipes\\AnalysisRecipeRepository::class)->ensureLocked(
                new \\App\\Dto\\Procurement\\Process\\Primitives\\ContentHash({$hashExport}),
                {$jsonExport},
            );

            return ['ok' => true, 'pid' => \$pid];
        });
        PHP;

    $ensureResults = ConcurrentTransactions::concurrently([
        'worker_a' => $ensureWorker,
        'worker_b' => $ensureWorker,
    ]);

    expect($ensureResults['worker_a']['ok'])->toBeTrue()
        ->and($ensureResults['worker_b']['ok'])->toBeTrue()
        ->and($ensureResults['worker_a']['pid'])->not->toBe($ensureResults['worker_b']['pid'])
        ->and(DB::table('prc_analysis_recipes')->count())->toBe(1);

    // 2. Concurrent raw-SQL INSERT INTO prc_analysis_runs sharing a brand-new recipe_hash.
    $rawPreparedA = createPreparedVersionForRecipeTest($recipe->preparationHash, 'concurrent-raw-a');
    $rawPreparedB = createPreparedVersionForRecipeTest($recipe->preparationHash, 'concurrent-raw-b');
    $sharedHash = ContentHash::of('concurrent-raw-sync-trigger-recipe')->hex;
    $sharedJson = '{"version":2,"concurrent":"raw-sql-sync"}';
    $hasLegacyColumn = Schema::hasColumn('prc_analysis_runs', 'recipe_json');

    $makeRawWorker = static function (array $prepared) use ($sharedHash, $sharedJson, $hasLegacyColumn): string {
        $runId = var_export(LedgerFixtures::uuid()->value, true);
        $versionId = var_export($prepared['version_id'], true);
        $repId = var_export($prepared['representation_id'], true);
        $repHash = var_export($prepared['representation_hash']->hex, true);
        $headGen = var_export($prepared['head_generation'], true);
        $hashExp = var_export($sharedHash, true);
        $jsonExp = var_export($sharedJson, true);

        if ($hasLegacyColumn) {
            return <<<PHP
                return \\Illuminate\\Support\\Facades\\DB::transaction(static function (): array {
                    \$pid = (int) \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
                    \\Illuminate\\Support\\Facades\\DB::insert(
                        "INSERT INTO prc_analysis_runs (
                            id, document_version_id, representation_id, representation_hash,
                            recipe_json, recipe_schema_version, recipe_hash,
                            generation, expected_document_head_generation, expected_analysis_generation,
                            requested_reason, publication_status
                        ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'concurrent-raw', 'unpublished')",
                        [{$runId}, {$versionId}, {$repId}, {$repHash}, {$jsonExp}, {$hashExp}, {$headGen}],
                    );

                    return ['ok' => true, 'pid' => \$pid];
                });
                PHP;
        }

        return <<<PHP
            return \\Illuminate\\Support\\Facades\\DB::transaction(static function (): array {
                \$pid = (int) \\Illuminate\\Support\\Facades\\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
                app(\\App\\Repositories\\Procurement\\Ai\\Recipes\\AnalysisRecipeRepository::class)->ensureLocked(
                    new \\App\\Dto\\Procurement\\Process\\Primitives\\ContentHash({$hashExp}),
                    {$jsonExp},
                );
                \\Illuminate\\Support\\Facades\\DB::insert(
                    "INSERT INTO prc_analysis_runs (
                        id, document_version_id, representation_id, representation_hash,
                        recipe_schema_version, recipe_hash,
                        generation, expected_document_head_generation, expected_analysis_generation,
                        requested_reason, publication_status
                    ) VALUES (?::uuid, ?, ?, decode(?, 'hex'), 2, decode(?, 'hex'), 1, ?, 2, 'concurrent-raw', 'unpublished')",
                    [{$runId}, {$versionId}, {$repId}, {$repHash}, {$hashExp}, {$headGen}],
                );

                return ['ok' => true, 'pid' => \$pid];
            });
            PHP;
    };

    $rawResults = ConcurrentTransactions::concurrently([
        'raw_a' => $makeRawWorker($rawPreparedA),
        'raw_b' => $makeRawWorker($rawPreparedB),
    ]);

    expect($rawResults['raw_a']['ok'])->toBeTrue()
        ->and($rawResults['raw_b']['ok'])->toBeTrue()
        ->and($rawResults['raw_a']['pid'])->not->toBe($rawResults['raw_b']['pid'])
        ->and(DB::table('prc_analysis_runs')->count())->toBe(2)
        ->and(DB::table('prc_analysis_recipes')->whereRaw("recipe_hash = decode(?, 'hex')", [$sharedHash])->count())->toBe(1);
});
