<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('analysis-execution');

test('stages select the screened analyzer and never fall back to estimate for another type', function (): void {
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;
    $extraction = new DocumentExtractionInput($run->id, $run->recipe->hash);
    $publication = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => '{"document_type":"tech_spec"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);
    // На дефолтном конфиге tech_spec резолвится в TechSpecAnalyzer (usesWindowPlan=false), никогда не в EstimateAnalyzer.
    $defaultRouter = app(AnalysisStageRouter::class);
    expect($defaultRouter->pipeline($extraction))->toBeInstanceOf(TechSpecAnalyzer::class)
        ->and($defaultRouter->pipeline($publication))->toBeInstanceOf(TechSpecAnalyzer::class)
        ->and(fn () => $defaultRouter->pipeline(new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash)))->toThrow(PublicationBlocked::class);

    // Исходный случай отсутствия исполнителя с явной конфигурацией (без TechSpecAnalyzer).
    config(['ai.analyzers' => [AiDocumentType::Estimate->value => EstimateAnalyzer::class]]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $router = new AnalysisStageRouter(app(AnalysisRepository::class), new DocumentAnalyzerRegistry(app()));
    expect(fn () => $router->pipeline($extraction))->toThrow(PublicationBlocked::class)
        ->and(fn () => $router->pipeline($publication))->toThrow(PublicationBlocked::class);
    $plugin = Mockery::mock(SupportsAnalysisPipeline::class);
    $plugin->shouldReceive('promptSteps', 'purposes')->andReturn([]);
    $plugin->shouldReceive('hasExtraction')->andReturn(true);
    $plugin->shouldReceive('usesWindowPlan')->andReturn(false);
    app()->instance(SupportsAnalysisPipeline::class, $plugin);
    config(['ai.analyzers' => [AiDocumentType::TechSpec->value => SupportsAnalysisPipeline::class]]);
    $router = new AnalysisStageRouter(app(AnalysisRepository::class), new DocumentAnalyzerRegistry(app()));
    expect($router->pipeline($extraction))->toBe($plugin)
        ->and($router->pipeline($publication))->toBe($plugin)
        ->and(fn () => $router->pipeline(new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash)))->toThrow(PublicationBlocked::class)
        ->and(fn () => $router->pipeline(new PublicationInput($run->id, $run->recipe->hash, $run->generation + 1)))->toThrow(PublicationBlocked::class)
        ->and(fn () => $router->storeProgress($publication, new ExtractionProgress))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $router->storeResult($extraction, new PublicationCompleted($run->id, $run->recipe->hash, $run->generation, ContentHash::of('result'))))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $router->pipeline(new PublicationInput($run->id, ContentHash::of('drift'), 1)))->toThrow(PublicationBlocked::class);
});

test('прямой разбор вложения выбирает смету без скрининга только для закреплённого режима и версии', function (string $version, AnalysisInputMode $mode, bool $eligible): void {
    [$base, $document] = PageRuntimeFixtures::prepared(analyzerVersion: $version);
    $run = new AnalysisRunSnapshot($base->id, $base->documentVersionId, $base->representationId, $base->representationHash,
        $base->recipe, $base->generation, $base->expectedDocumentHeadGeneration, $base->expectedAnalysisGeneration,
        $base->requestedReason, inputMode: $mode);
    expect(DB::transaction(fn () => app(AnalysisRepository::class)->startPreparedRunLocked($document, $run)))->toBeTrue();
    $router = app(AnalysisStageRouter::class);
    $inputs = [
        new DocumentExtractionInput($run->id, $run->recipe->hash),
        new PublicationInput($run->id, $run->recipe->hash, $run->generation),
    ];
    foreach ($inputs as $input) {
        if ($eligible) {
            expect($router->pipeline($input))->toBeInstanceOf(EstimateAnalyzer::class);
        } else {
            expect(fn () => $router->pipeline($input))->toThrow(PublicationBlocked::class);
        }
    }

    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => '{"document_type":"estimate"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'retain',
    ]);
    foreach ($inputs as $input) {
        expect(fn () => $router->pipeline($input))->toThrow(PublicationBlocked::class);
    }
})->with([
    [AnalysisRecipe::POSITION_ANALYZER, AnalysisInputMode::AttachedDocumentDialogue, false],
    [AnalysisRecipe::POSITION_ANALYZER, AnalysisInputMode::WindowedStructured, false],
    ['attached-estimate/1', AnalysisInputMode::AttachedDocumentDialogue, true],
    ['attached-estimate/1', AnalysisInputMode::WindowedStructured, false],
    ['attached-other/1', AnalysisInputMode::AttachedDocumentDialogue, false],
]);

test('AnalysisStageRouter делегирует preparePublication репозиторию выбранного анализатора', function (): void {
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => '{"document_type":"tech_spec"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);
    $result = new PublicationCompleted($run->id, $run->recipe->hash, $run->generation, ContentHash::of('pub'));
    $resultsRepo = Mockery::mock(StageResultRepository::class, StagePublicationPreparation::class);
    $resultsRepo->shouldReceive('preparePublication')->once()->with($result);
    $plugin = Mockery::mock(SupportsAnalysisPipeline::class);
    $plugin->shouldReceive('promptSteps', 'purposes')->andReturn([]);
    $plugin->shouldReceive('hasExtraction')->andReturn(true);
    $plugin->shouldReceive('usesWindowPlan')->andReturn(false);
    $plugin->shouldReceive('results')->once()->with($result->stage())->andReturn($resultsRepo);
    app()->instance(SupportsAnalysisPipeline::class, $plugin);
    config(['ai.analyzers' => [AiDocumentType::TechSpec->value => SupportsAnalysisPipeline::class]]);

    $router = new AnalysisStageRouter(app(AnalysisRepository::class), new DocumentAnalyzerRegistry(app()));
    expect($router)->toBeInstanceOf(StagePublicationPreparation::class);
    $router->preparePublication($result);
});
