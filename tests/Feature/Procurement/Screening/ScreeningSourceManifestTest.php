<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

/** @return array{AnalysisRunSnapshot, AnalysisRunSnapshot, ScreeningInput, WorkId, string} */
function freshScreeningSourceFixture(): array
{
    [$base, $documentId, $period] = PageRuntimeFixtures::prepared();
    $recipe = (new AnalysisRecipeFactory)->make($base->recipe->preparationHash, $base->recipe->llm,
        new CoverageStrategy(4, 1), analyzerVersion: AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER);
    $run = new AnalysisRunSnapshot($base->id, $base->documentVersionId, $base->representationId, $base->representationHash,
        $recipe, $base->generation, $base->expectedDocumentHeadGeneration, $base->expectedAnalysisGeneration, 'fixture');
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $recipe->hash);
    $work = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($documentId, $run, $input, $work): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$documentId]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData($work, $input, $run->expectedAnalysisGeneration, null,
            'manual', null, null, 100, LedgerFixtures::uuid(), LedgerFixtures::uuid()));
    });

    return [$base, $run, $input, $work, $period];
}

test('новая постраничная версия закрепляет манифест до финансовой авторизации', function (): void {
    [$base, , $input, $work, $period] = freshScreeningSourceFixture();
    $lease = FinalizeFixtures::running($work);
    $execute = static fn ($lease) => app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    $outcome = $execute($lease);
    expect($outcome)->toBeInstanceOf(StagePartial::class);
    app(WorkFinalizer::class)->finish($lease, $outcome);
    $stored = app(AnalysisRepository::class)->forScreening($input);
    expect($stored->source)->toEqual($base->source)
        ->and(DB::table('llm_provider_calls')->count())->toBe(0)
        ->and(DB::table('llm_budget_reservations')->count())->toBe(0);

    $lease = FinalizeFixtures::running($work);
    PageRuntimeFixtures::capture($lease, $stored, $period, ScreeningRuntimeFixtures::raw());
    $screened = $execute($lease);
    expect($screened)->toBeInstanceOf(StagePartial::class);
    app(WorkFinalizer::class)->finish($lease, $screened);
    expect(DB::table('llm_provider_calls')->count())->toBe(1)
        ->and(DB::table('llm_provider_calls')->sole()->outcome)->toBe('success');
});

test('явный повтор отменённого постраничного анализа переходит на позиционный рецепт и сохраняет ширину окна', function (): void {
    [, $run, , $work] = freshScreeningSourceFixture();
    FinalizeFixtures::running($work);
    expect(FinalizeFixtures::revoke($work, cancel: true))->toBeTrue();
    $command = LedgerFixtures::uuid();
    $action = app(RerunAnalysisAction::class);
    $next = $action->runFromRun($run->id, $run->recipe->llm, $command);
    $id = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->value('current_analysis_run_id');
    $stored = app(AnalysisRepository::class)->getRun(new ProcessUuid($id));
    expect($stored->supersedesRunId)->toEqual($run->id)
        ->and($run->recipe->analyzerVersion)->toBe(AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER)
        ->and($stored->recipe->analyzerVersion)->toBe(AnalysisRecipe::POSITION_ANALYZER)
        ->and($stored->recipe->coverage)->toEqual($run->recipe->coverage)
        ->and($action->runFromRun($run->id, $run->recipe->llm, $command))->toEqual($next)
        ->and(DB::table('llm_provider_calls')->count())->toBe(0);
});
