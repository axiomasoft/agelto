<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\MoneyDecimal;
use App\Dto\Procurement\Ai\Output\QuantityDecimal;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Process\Execution\StageRegistry;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\StructuredDisposition;
use Database\Factories\Llm\PromptFactory;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('analysis-execution');

test('recipe roundtrip не читает изменившиеся prompt model account options и coverage config', function (): void {
    $recipe = AiFixtures::recipe();
    config()->set('ai.extraction.window_pages', 999);
    config()->set('prism.providers.gemini.model', 'changed-after-start');
    $restored = AnalysisRecipe::restore($recipe->json, AnalysisRecipe::CODEC_VERSION);
    expect($restored)->toEqual($recipe)->and($restored->llm->model)->toBe('fixture-model')
        ->and($restored->coverage->allowDegradedRepresentation)->toBeFalse()->and($restored->screening->confidenceLow)->toBe(0.4)
        ->and(fn () => AnalysisRecipe::restore($recipe->json, 1))->toThrow(InvalidArgumentException::class, 'Unknown recipe');
    foreach (['provider', 'account', 'apiVersion', 'model', 'routePolicyVersion', 'options', 'thinking', 'prompt', 'schema', 'preparation', 'analyzer', 'coverage', 'currency', 'locale', 'screeningPolicy'] as $dimension) {
        $llm = $recipe->llm;
        $candidate = new AnalysisRecipe(
            $dimension === 'preparation' ? ContentHash::of('new') : $recipe->preparationHash,
            $dimension === 'analyzer' ? 'new' : $recipe->analyzerVersion,
            new TaskManifest(array_map(static fn (TaskSnapshot $snapshot): TaskSnapshot => new TaskSnapshot(
                $snapshot->purpose, $dimension === 'prompt' ? new PromptSnapshot('changed', 2) : $snapshot->prompt,
                $dimension === 'schema' ? new CanonicalSchema(['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false]) : $snapshot->schema), $recipe->tasks->tasks)),
            new PinnedLlmContext($dimension === 'provider' ? 'new' : $llm->provider, $dimension === 'account' ? 'new' : $llm->account,
                $dimension === 'apiVersion' ? 'new' : $llm->apiVersion, $dimension === 'model' ? 'new' : $llm->model,
                $dimension === 'routePolicyVersion' ? 'new' : $llm->routePolicyVersion,
                $dimension === 'options' ? ['max_output_tokens' => 1] : $llm->options, $dimension === 'thinking' ? ['enabled' => true] : $llm->thinking),
            $dimension === 'coverage' ? new CoverageStrategy(4, 1, allowDegradedRepresentation: true) : $recipe->coverage,
            $dimension === 'currency' ? 'USD' : 'RUB', $dimension === 'locale' ? 'en-US' : 'ru-RU',
            $dimension === 'screeningPolicy' ? new ScreeningPolicySnapshot(0.3, 0.7, true) : $recipe->screening,
        );
        expect(fn () => $restored->assertSame($candidate))->toThrow(InvalidArgumentException::class, 'Recipe drift');
    }
    Http::assertNothingSent();
});

test('новая версия распознавания структуры делит оригинальные страницы, сохраняя диапазон ранее запущенных рецептов', function (): void {
    $previous = AiFixtures::recipe();
    $current = new AnalysisRecipe($previous->preparationHash, AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
        $previous->tasks, $previous->llm, new CoverageStrategy(4, 1), $previous->currency, $previous->locale);
    $hash = ContentHash::of('eleven fixture pages');
    $anchors = [];
    for ($page = 0; $page < 11; $page++) {
        $anchors['page:'.$page] = $page;
    }
    $source = new PageSourceManifest($hash, 11, $anchors, []);
    $run = fn (AnalysisRecipe $recipe): AnalysisRunSnapshot => new AnalysisRunSnapshot(
        LedgerFixtures::uuid(), 1, 1, $hash, $recipe, 1, 1, 1, 'fixture', source: $source,
    );

    $ranges = $run($current)->initialDiscoveryRanges();
    (new DiscoveryCheckpoint($ranges))->assertPartition($source);
    $previousRanges = $run($previous)->initialDiscoveryRanges();
    expect(array_map(fn (PageRange $range): array => [$range->start, $range->end], $ranges))->toBe([[0, 4], [4, 8], [8, 11]])
        ->and(array_map(fn (PageRange $range): array => [$range->start, $range->end], $previousRanges))->toBe([[0, 11]]);
});

test('half-open typed ranges checkpoint codecs и hashes сохраняют input identity без rows accumulator', function (): void {
    $range = new RowRange(0, 4);
    [$left, $right] = $range->split();
    expect([$left->fields(), $right->fields()])->toBe([['start' => 0, 'end' => 2], ['start' => 2, 'end' => 4]])
        ->and(fn () => new RowRange(1, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PageRange(-1, 4))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new RowRange(0, 1))->split())->toThrow(InvalidArgumentException::class);
    $checkpoint = new ExtractionCheckpoint([$left, $right], [new ChunkReference(LedgerFixtures::uuid(), ContentHash::of('accepted output'))], 1);
    expect(ExtractionCheckpoint::restore($checkpoint->json()))->toEqual($checkpoint)
        ->and(fn () => ExtractionCheckpoint::restore(str_replace('"version":1', '"version":2', $checkpoint->json())))->toThrow(InvalidArgumentException::class, 'Unknown checkpoint')
        ->and(fn () => new ExtractionCheckpoint([$right, $left], []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ExtractionCheckpoint([], [], 256))->toThrow(InvalidArgumentException::class)
        ->and(new MoneyDecimal('-9007199254740993.01', '-9 007 199 254 740 993,01')->value)->toBe('-9007199254740993.01')
        ->and(fn () => new QuantityDecimal('1e2'))->toThrow(InvalidArgumentException::class);
    expect(CanonicalJson::hash(['b' => 2, 'a' => 1]))->toBe(CanonicalJson::hash(['a' => 1, 'b' => 2]));
});

test('canonical run window chunk rows persistent FK immutable и duplicate conflict проверяются на PostgreSQL', function (): void {
    StoredDocumentFixtures::reset();
    $window = AiFixtures::window();
    $stored = app(AnalysisRepository::class)->getRun($window->run->id);
    expect($stored)->toEqual($window->run)
        ->and(app(AnalysisRepository::class)->windowsForRun($stored)[$window->id->value])->toEqual($window)
        ->and((new AnalysisRun)->getTable())->toBe('prc_analysis_runs')
        ->and(app(StageRegistry::class)->handlerVersion(StageCode::Extraction))->toBeNull()
        ->and(app(StageRegistry::class)->handlerVersion(StageCode::Publication))->toBeNull();
    $task = AiFixtures::extractionTask($window->range, 1, $window->sourceAnchors);
    $result = app(StructuredTaskValidator::class)->validate($task, AiFixtures::raw(), 'STOP');
    expect($result->disposition)->toBe(StructuredDisposition::Accepted);
    $hash = ContentHash::of(CanonicalJson::encode($result->data->toArray()));
    Storage::disk('local')->put('fixture/output', CanonicalJson::encode($result->data->toArray()));
    expect(ContentHash::of(Storage::disk('local')->get('fixture/output')))->toEqual($hash);
    $chunk = new ValidatedChunk(LedgerFixtures::uuid(), $window, $window->range, 0, AiFixtures::output(CanonicalJson::encode($result->data->toArray())), $result);
    $reference = AiFixtures::storeChunk($chunk);
    $duplicate = new ValidatedChunk(LedgerFixtures::uuid(), $window, $window->range, 0, $chunk->outputRef, $result);
    expect($reference)->toEqual(new ChunkReference($chunk->id, $hash))
        ->and(AiFixtures::storeChunk($duplicate))->toEqual($reference)
        ->and(DB::table('prc_analysis_chunks')->count())->toBe(1);
    $rows = json_decode(DB::table('prc_analysis_chunks')->value('canonical_rows'), true, flags: JSON_THROW_ON_ERROR);
    expect($rows['totals'])->toHaveCount(6)->and($rows['rows'][0]['row']['unit_price_curr'])->toBe('9007199254740993.01')
        ->and($rows['rows'][0]['source_anchor'])->toBe('p0:r0');
    $changed = json_decode(AiFixtures::raw(), true, flags: JSON_THROW_ON_ERROR);
    $changed['rows'][0]['row']['name'] = 'Different validated output';
    $different = app(StructuredTaskValidator::class)->validate($task, json_encode($changed, JSON_THROW_ON_ERROR), 'STOP');
    $otherHash = ContentHash::of(CanonicalJson::encode($different->data->toArray()));
    $other = new ValidatedChunk(LedgerFixtures::uuid(), $window, $window->range, 0, AiFixtures::output(CanonicalJson::encode($different->data->toArray())), $different);
    expect(fn () => AiFixtures::storeChunk($other))->toThrow(PublicationBlocked::class, 'chunk_conflict');
    foreach ([
        ['UPDATE prc_analysis_runs SET recipe_hash=decode(?,\'hex\') WHERE id=?', [ContentHash::of('changed-recipe')->hex, $window->run->id->value]],
        ['UPDATE prc_analysis_recipes SET recipe_json=?::jsonb WHERE recipe_hash=decode(?,\'hex\')', ['{}', $window->run->recipe->hash->hex]],
        ['UPDATE prc_analysis_windows SET input_hash=decode(?,\'hex\') WHERE id=?', [ContentHash::of('changed')->hex, $window->id->value]],
        ['UPDATE prc_analysis_chunks SET canonical_rows=?::jsonb WHERE id=?', ['{}', $chunk->id->value]],
        ['UPDATE prc_analysis_chunks SET window_id=? WHERE id=?', [LedgerFixtures::uuid()->value, $chunk->id->value]],
    ] as [$sql, $bindings]) {
        expect(LedgerFixtures::sqlState(fn () => DB::update($sql, $bindings)))->toBe('23514');
    }
    $otherWindow = AiFixtures::window();
    expect(LedgerFixtures::sqlState(fn () => DB::insert('INSERT INTO prc_analysis_runs
        SELECT ?::uuid,document_version_id,?::bigint,representation_hash,recipe_schema_version,recipe_hash,generation,
            expected_document_head_generation,expected_analysis_generation,requested_reason,supersedes_run_id,publication_status
        FROM prc_analysis_runs WHERE id=?', [LedgerFixtures::uuid()->value, $otherWindow->run->representationId, $window->run->id->value])))->toBe('23503')
        ->and(LedgerFixtures::sqlState(fn () => DB::insert('INSERT INTO prc_analysis_chunks
            SELECT ?::uuid,run_id,?::uuid,window_key,recipe_hash,subrange_key,1,output_ref,output_ref_schema_version,output_hash,
                canonical_rows,canonical_rows_schema_version,provenance,provenance_schema_version,completed_at
            FROM prc_analysis_chunks WHERE id=?', [LedgerFixtures::uuid()->value, $otherWindow->id->value, $chunk->id->value])))->toBe('23503')
        ->and(LedgerFixtures::sqlState(fn () => DB::insert("INSERT INTO prc_analysis_chunks
            SELECT ?::uuid,run_id,window_id,window_key,recipe_hash,subrange_key,1,output_ref,output_ref_schema_version,decode('00','hex'),
                canonical_rows,canonical_rows_schema_version,provenance,provenance_schema_version,completed_at
            FROM prc_analysis_chunks WHERE id=?", [LedgerFixtures::uuid()->value, $chunk->id->value])))->toBe('23514');
    expect(LedgerFixtures::sqlState(fn () => DB::delete('DELETE FROM prc_document_versions WHERE id=?', [$window->run->documentVersionId])))->toBe('23514');
    $drift = new AnalysisWindowSnapshot($window->id, $window->run, $window->windowKey, new RowRange(0, 1), 1, $window->sourceAnchors);
    expect($drift->inputHash)->not->toEqual($window->inputHash)
        ->and($window->subrangeInputHash(new RowRange(0, 1)))->not->toEqual($window->subrangeInputHash(new RowRange(1, 2)))
        ->and($window->subrangeKey(new RowRange(0, 1)))->not->toEqual($window->subrangeKey(new RowRange(1, 2)))
        ->and(fn () => new ValidatedChunk(LedgerFixtures::uuid(), $window, new RowRange(0, 1), 0, $chunk->outputRef, $result))->toThrow(InvalidArgumentException::class, 'drift')
        ->and(fn () => new ValidatedChunk(LedgerFixtures::uuid(), $window, $window->range, 0, new ArtifactRef('local', 'wrong', ContentHash::of('wrong')), $result))->toThrow(InvalidArgumentException::class, 'hash mismatch');
    Http::assertNothingSent();
});

use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Services\Procurement\Analyzers\Estimate\Eval\DatasetInputBuilder;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Infrastructure\Eloquent\Prompt;

test('AnalysisRecipeFactory собирает промпты строго через PromptComposer и не зависит от удалённых contracts/*.txt', function (): void {
    AiFixtures::ensurePromptsSeeded();
    $legacy = AiFixtures::recipe();

    $factoryA = app(AnalysisRecipeFactory::class);
    $factoryB = app(AnalysisRecipeFactory::class);
    $recipeA = $factoryA->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);
    $recipeB = $factoryB->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);

    expect($recipeA->hash)->toEqual($recipeB->hash)
        ->and($recipeA->tasks->task(TaskPurpose::Screening)->prompt->content)->toContain('QuantityTakeoff-3_01')
        ->and($recipeA->tasks->task(TaskPurpose::Discovery)->prompt->content)->toContain('PageDiscoveryOutput')
        ->and($recipeA->tasks->task(TaskPurpose::Rows)->prompt->content)->toContain('сохраняй **точный переданный `row_index`**')
        ->and($recipeA->tasks->task(TaskPurpose::Rows)->prompt->content)->not->toContain('у каждой сметы документа отсчёт начинается с 1')
        ->and(glob(resource_path('ai/prompts/contracts/*.txt')) ?: [])->toBe([]);
});

test('AnalysisRecipeFactory резолвит промпты лениво при make() и подхватывает новую активированную версию без пересоздания', function (): void {
    expect(Prompt::query()->count())->toBe(0);
    $factory = new AnalysisRecipeFactory;

    AiFixtures::ensurePromptsSeeded();
    $context = new PinnedLlmContext('fixture-provider', 'fixture-account', 'fixture-api/1', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['enabled' => false]);
    $preparation = ContentHash::of('lazy-recipe-test');
    $coverage = new CoverageStrategy(4, 1);

    $first = $factory->make($preparation, $context, $coverage);
    $currentRows = Prompt::query()->where('key', 'extraction:rows')->where('is_active', true)->sole();

    PromptFactory::new()->create([
        'scope_key' => $currentRows->scope_key,
        'key' => $currentRows->key,
        'step' => $currentRows->step,
        'content' => 'Активированная версия extraction:rows с дополнительным правилом.',
        'version' => $currentRows->version + 1,
        'priority' => $currentRows->priority,
        'is_active' => true,
        'is_protected' => false,
    ]);

    $second = $factory->make($preparation, $context, $coverage);

    expect($second->hash)->not->toEqual($first->hash)
        ->and($second->tasks->task(TaskPurpose::Rows)->prompt->version)->toBe($currentRows->version + 1)
        ->and($second->tasks->task(TaskPurpose::Rows)->prompt->content)->toContain('Активированная версия extraction:rows с дополнительным правилом.');
});

test('собранный промпт extraction:rows и ExtractionSemanticValidator согласованы на многостраничной фикстуре', function (): void {
    AiFixtures::ensurePromptsSeeded();
    $legacy = AiFixtures::recipe();
    $recipe = app(AnalysisRecipeFactory::class)->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);
    $rowsPrompt = $recipe->tasks->task(TaskPurpose::Rows)->prompt;

    expect($rowsPrompt->content)->toContain('page:1:line:0')
        ->and($rowsPrompt->content)->toContain('100000');

    $anchors = ['page:0' => 0, 'page:1' => 1, 'page:0:line:0' => 0, 'page:1:line:0' => 1];
    $task = new StructuredTask(PageExtractionOutput::class, $rowsPrompt, TaskPurpose::Rows,
        new ExtractionSemanticValidator(new PageRange(0, 2), 1, $anchors), AiFixtures::schema(PageExtractionOutput::class));
    $validator = app(StructuredTaskValidator::class);

    $payload = json_decode(AiFixtures::raw(), true, flags: JSON_THROW_ON_ERROR);
    $payload['rows'] = [
        [...$payload['rows'][0], 'source_anchor' => 'page:0:line:0', 'page_index' => 0, 'row' => [...$payload['rows'][0]['row'], 'row_index' => 0]],
        [...$payload['rows'][0], 'source_anchor' => 'page:1:line:0', 'page_index' => 1, 'row' => [...$payload['rows'][0]['row'], 'row_index' => 100000]],
    ];
    $payload['totals'] = [];
    $payload['covered_pages'] = [0, 1];

    expect($validator->validate($task, CanonicalJson::encode($payload), 'STOP')->disposition)->toBe(StructuredDisposition::Accepted);

    $payload['rows'][1]['row']['row_index'] = 1;
    $rejected = $validator->validate($task, CanonicalJson::encode($payload), 'STOP');
    expect($rejected->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and($rejected->errors)->toContain('row_out_of_range');
});

test('live row contracts and DatasetInputBuilder exported prompt produce identical header aliases and hash', function (): void {
    AiFixtures::ensurePromptsSeeded();
    app(ParsingDictionarySeeder::class)->run();
    $legacy = AiFixtures::recipe();

    $recipe = app(AnalysisRecipeFactory::class)->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);
    $livePrompt = $recipe->tasks->task(TaskPurpose::Rows)->prompt;
    $attachedSnapshot = AttachedEstimateContract::snapshot();
    $exportedPrompt = app(DatasetInputBuilder::class)->composePrompt();

    expect($livePrompt->content)->toContain('estimate_column_headers:')
        ->and($livePrompt->content)->toBe($exportedPrompt->systemPart)
        ->and($livePrompt->hash)->toBe($exportedPrompt->rulesHash)
        ->and($attachedSnapshot['attached_system'])->not->toBe('')
        ->and($attachedSnapshot['rules_hash'])->not->toBe('');
});
