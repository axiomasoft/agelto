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
use App\Models\Procurement\Ai\AnalysisRun;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('analysis-execution');

function loadDropJsonMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_20_130000_analysis_recipes_drop_json.php');

    return $migration;
}

function resetDropJsonFixtures(): void
{
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    StoredDocumentFixtures::reset();
    DB::statement('TRUNCATE prc_analysis_runs, prc_analysis_recipes CASCADE');
}

/**
 * @return array{document_id: int, version_id: int, head_generation: int, representation_id: int, representation_hash: ContentHash}
 */
function prepareVersionForDropJsonTest(ContentHash $preparationHash, string $suffix): array
{
    AiFixtures::storageDomains();
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('drop-json-source-'.$suffix, $domain),
    );
    $repr = DocumentStorageFixtures::upload('drop-json-repr-'.$suffix, $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($source, $repr, $preparationHash, $domain): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $repr,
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
        'representation_hash' => $repr->hash,
    ];
}

test('AC-1: колонка prc_analysis_runs.recipe_json и переходный sync-триггер удалены, запись и чтение работают через prc_analysis_recipes', function (): void {
    resetDropJsonFixtures();

    expect(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeFalse()
        ->and(DB::selectOne(
            "SELECT 1 FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'prc_analysis_runs' AND column_name = 'recipe_json'",
        ))->toBeNull()
        ->and(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'prc_analysis_runs_sync_recipe_before_insert'"))->toBeNull()
        ->and(DB::selectOne("SELECT 1 FROM pg_proc WHERE proname = 'prc_analysis_runs_sync_recipe_before_insert_guard'"))->toBeNull();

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

    $recipeA = AiFixtures::recipe();
    $window = AiFixtures::window(recipe: $recipeA);
    $run = AnalysisRun::query()->with('recipe')->findOrFail($window->run->id->value);

    expect($run->recipe_json['llm']['model'] ?? null)->toBe($recipeA->llm->model)
        ->and(app(AnalysisRepository::class)->getRun($window->run->id)->recipe)->toEqual($recipeA);

    // startReusedRunLocked also writes cleanly without prc_analysis_runs.recipe_json.
    $recipeB = AiFixtures::recipe(
        context: new PinnedLlmContext(
            'fixture-provider',
            'drop-json-reuse-account',
            'fixture-api/1',
            'drop-json-reuse-model',
            'route/1',
            ['max_output_tokens' => 4096],
            ['enabled' => false],
        ),
    );
    $prepared = prepareVersionForDropJsonTest($recipeB->preparationHash, 'reuse');
    $reusedRun = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $prepared['version_id'],
        representationId: $prepared['representation_id'],
        representationHash: $prepared['representation_hash'],
        recipe: $recipeB,
        generation: 1,
        expectedDocumentHeadGeneration: $prepared['head_generation'],
        expectedAnalysisGeneration: 2,
        requestedReason: 'drop-json-reuse',
    );
    $started = app(ProcessTransaction::class)->run(fn (): bool => app(AnalysisRepository::class)->startReusedRunLocked(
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
        ->and(app(AnalysisRepository::class)->getRun($reusedRun->id)->recipe)->toEqual($recipeB)
        ->and(AnalysisRun::query()->findOrFail($reusedRun->id->value)->recipe_json['llm']['model'] ?? null)->toBe('drop-json-reuse-model');
});

test('AC-1 негатив: статическая проверка гарантирует 0 SQL-ссылок на prc_analysis_runs.recipe_json в app/** и raw-SQL тестах', function (): void {
    $appViolations = [];
    $appIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($appIterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $rel = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
        $content = (string) file_get_contents($file->getPathname());

        if (preg_match('/\b(?:prc_analysis_runs|r)\.recipe_json\b/', $content) === 1
            || preg_match('/INSERT\s+INTO\s+prc_analysis_runs\s*\([^)]*\brecipe_json\b/is', $content) === 1
            || preg_match('/COALESCE\s*\([^)]*recipe_json[^)]*recipe_json/is', $content) === 1) {
            $appViolations[] = $rel;
        }
    }

    expect($appViolations)->toBe([]);

    $allowedTestFiles = [
        'tests/Feature/Procurement/Extraction/AnalysisRecipeDropJsonTest.php',
        'tests/Feature/Procurement/Extraction/AnalysisRecipeHashTest.php',
        'tests/Feature/Procurement/Extraction/AnalysisRecipeReaderCompatibilityTest.php',
        'tests/Feature/Procurement/Document/Storage/DocumentResourceTest.php',
    ];
    $testViolations = [];
    $testIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'), FilesystemIterator::SKIP_DOTS));
    foreach ($testIterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $rel = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
        if (in_array($rel, $allowedTestFiles, true)) {
            continue;
        }
        $content = (string) file_get_contents($file->getPathname());
        if (preg_match('/INSERT\s+INTO\s+prc_analysis_runs\s*\([^)]*\brecipe_json\b/is', $content) === 1
            || preg_match('/table\s*\(\s*[\'"]prc_analysis_runs[\'"]\s*\)\s*->\s*insert\s*\(\s*\[[^\]]*[\'"]recipe_json[\'"]/is', $content) === 1
            || preg_match('/UPDATE\s+prc_analysis_runs\s+SET\s+[^;\'"]*\brecipe_json\b/is', $content) === 1
            || preg_match('/\bprc_analysis_runs\.recipe_json\b/', $content) === 1) {
            $testViolations[] = $rel;
        }
    }

    expect($testViolations)->toBe([]);
});

test('AC-1 негатив: up() падает fail-closed с 23514 при несовпадении или отсутствии строки в prc_analysis_recipes', function (): void {
    resetDropJsonFixtures();

    $migration = loadDropJsonMigration();
    $window = AiFixtures::window();
    $runId = $window->run->id->value;
    $recipeHashHex = $window->run->recipe->hash->hex;

    try {
        $migration->down();
        expect(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeTrue();

        // Case 1: Divergent recipe_json between prc_analysis_runs and prc_analysis_recipes.
        $mismatchState = LedgerFixtures::sqlState(function () use ($migration, $runId): void {
            DB::transaction(static function () use ($migration, $runId): void {
                DB::statement('ALTER TABLE prc_analysis_runs DISABLE TRIGGER prc_analysis_runs_immutable');
                DB::update(
                    "UPDATE prc_analysis_runs SET recipe_json = '{\"tampered\":true}'::jsonb WHERE id = ?",
                    [$runId],
                );
                DB::statement('ALTER TABLE prc_analysis_runs ENABLE TRIGGER prc_analysis_runs_immutable');

                $migration->up();
            });
        });

        expect($mismatchState)->toBe('23514')
            ->and(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeTrue();

        // Case 2: Missing dictionary row in prc_analysis_recipes (d.recipe_hash IS NULL).
        $missingDictState = LedgerFixtures::sqlState(function () use ($migration, $recipeHashHex): void {
            DB::transaction(static function () use ($migration, $recipeHashHex): void {
                DB::statement('ALTER TABLE prc_analysis_runs DROP CONSTRAINT prc_analysis_runs_recipe_hash_fkey');
                DB::statement('ALTER TABLE prc_analysis_recipes DISABLE TRIGGER prc_analysis_recipes_immutable');
                DB::delete("DELETE FROM prc_analysis_recipes WHERE recipe_hash = decode(?, 'hex')", [$recipeHashHex]);
                DB::statement('ALTER TABLE prc_analysis_recipes ENABLE TRIGGER prc_analysis_recipes_immutable');

                $migration->up();
            });
        });

        expect($missingDictState)->toBe('23514')
            ->and(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeTrue();
    } finally {
        if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
            $migration->up();
        }
    }

    expect(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeFalse();
});

test('AC-2: обратимый down() восстанавливает recipe_json NOT NULL без 23514, сохраняет триггер активным и выдерживает двойной цикл down() -> up()', function (): void {
    resetDropJsonFixtures();

    $migration = loadDropJsonMigration();
    $recipe1 = AiFixtures::recipe();
    $recipe2 = AiFixtures::recipe(
        context: new PinnedLlmContext(
            'fixture-provider',
            'roundtrip-account-2',
            'fixture-api/1',
            'roundtrip-model-2',
            'route/1',
            ['max_output_tokens' => 4096],
            ['enabled' => false],
        ),
    );

    $window1 = AiFixtures::window(recipe: $recipe1);
    $window2 = AiFixtures::window(recipe: $recipe1);
    $window3 = AiFixtures::window(recipe: $recipe2);
    $expectedByRunId = [
        $window1->run->id->value => $recipe1,
        $window2->run->id->value => $recipe1,
        $window3->run->id->value => $recipe2,
    ];

    try {
        for ($cycle = 1; $cycle <= 2; $cycle++) {
            // Rollback: must NOT fail with 23514 on prc_analysis_runs_immutable.
            $migration->down();

            $col = DB::selectOne(
                "SELECT data_type, is_nullable
                 FROM information_schema.columns
                 WHERE table_schema = 'public' AND table_name = 'prc_analysis_runs' AND column_name = 'recipe_json'",
            );
            $immutableTrigger = DB::selectOne(
                "SELECT tgenabled FROM pg_trigger WHERE tgname = 'prc_analysis_runs_immutable' AND tgrelid = 'public.prc_analysis_runs'::regclass",
            );
            $syncTrigger = DB::selectOne(
                "SELECT tgenabled FROM pg_trigger WHERE tgname = 'prc_analysis_runs_sync_recipe_before_insert' AND tgrelid = 'public.prc_analysis_runs'::regclass",
            );

            expect($col)->not->toBeNull()
                ->and($col->data_type)->toBe('jsonb')
                ->and($col->is_nullable)->toBe('NO')
                ->and($immutableTrigger?->tgenabled)->toBe('O')
                ->and($syncTrigger?->tgenabled)->toBe('O');

            // Verify every restored recipe_json matches prc_analysis_recipes identically.
            foreach ($expectedByRunId as $runId => $expectedRecipe) {
                $restoredJson = (string) DB::table('prc_analysis_runs')->where('id', $runId)->value('recipe_json');
                expect(AnalysisRecipe::restore($restoredJson, AnalysisRecipe::CODEC_VERSION))->toEqual($expectedRecipe);
            }

            // Verify prc_analysis_runs_immutable actively blocks UPDATE on restored recipe_json.
            expect(LedgerFixtures::sqlState(fn () => DB::update(
                "UPDATE prc_analysis_runs SET recipe_json = '{}'::jsonb WHERE id = ?",
                [$window1->run->id->value],
            )))->toBe('23514');

            // Re-apply up().
            $migration->up();

            expect(Schema::hasColumn('prc_analysis_runs', 'recipe_json'))->toBeFalse()
                ->and(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'prc_analysis_runs_sync_recipe_before_insert'"))->toBeNull()
                ->and(DB::table('prc_analysis_runs')->count())->toBe(3)
                ->and(DB::table('prc_analysis_recipes')->count())->toBe(2);

            // Verify immutability triggers, FK and readers remain intact after up().
            $fk = DB::selectOne(
                "SELECT convalidated FROM pg_constraint
                 WHERE conname = 'prc_analysis_runs_recipe_hash_fkey' AND conrelid = 'public.prc_analysis_runs'::regclass",
            );
            expect($fk?->convalidated)->toBeTrue()
                ->and(LedgerFixtures::sqlState(fn () => DB::update(
                    "UPDATE prc_analysis_runs SET recipe_hash = decode(?, 'hex') WHERE id = ?",
                    [ContentHash::of('tamper-hash')->hex, $window1->run->id->value],
                )))->toBe('23514')
                ->and(LedgerFixtures::sqlState(fn () => DB::update(
                    "UPDATE prc_analysis_recipes SET recipe_json = '{}'::jsonb WHERE recipe_hash = decode(?, 'hex')",
                    [$recipe1->hash->hex],
                )))->toBe('23514');

            foreach ($expectedByRunId as $runId => $expectedRecipe) {
                $snapshot = app(AnalysisRepository::class)->getRun($window1->run->id->value === $runId
                    ? $window1->run->id
                    : ($window2->run->id->value === $runId ? $window2->run->id : $window3->run->id));
                expect($snapshot->recipe)->toEqual($expectedRecipe)
                    ->and(AnalysisRun::query()->findOrFail($runId)->recipe_json['llm']['model'] ?? null)->toBe($expectedRecipe->llm->model);
            }
        }
    } finally {
        if (Schema::hasColumn('prc_analysis_runs', 'recipe_json')) {
            $migration->up();
        }
    }
});
