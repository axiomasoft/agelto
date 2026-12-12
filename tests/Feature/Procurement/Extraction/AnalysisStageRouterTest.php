<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;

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
    $router = app(AnalysisStageRouter::class);
    expect(fn () => $router->pipeline($extraction))->toThrow(PublicationBlocked::class)
        ->and(fn () => $router->pipeline($publication))->toThrow(PublicationBlocked::class);
    $plugin = Mockery::mock(SupportsAnalysisPipeline::class);
    $plugin->shouldReceive('promptSteps', 'purposes')->andReturn([]);
    $plugin->shouldReceive('hasExtraction')->andReturn(true);
    app()->instance(SupportsAnalysisPipeline::class, $plugin);
    config(['ai.analyzers' => [AiDocumentType::TechSpec->value => SupportsAnalysisPipeline::class]]);
    $router = new AnalysisStageRouter(app(AnalysisRepository::class), new DocumentAnalyzerRegistry(app()));
    expect($router->pipeline($extraction))->toBe($plugin)
        ->and($router->pipeline($publication))->toBe($plugin)
        ->and(fn () => $router->pipeline(new PublicationInput($run->id, ContentHash::of('drift'), 1)))->toThrow(PublicationBlocked::class);
});
