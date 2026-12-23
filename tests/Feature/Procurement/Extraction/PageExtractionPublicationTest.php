<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\ScreeningHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

pest()->group('structured-extraction-contract', 'analysis-execution');

/** @param list<array{int,int}> $positions */
function pageExtractionFixtureRaw(int $ordinal, PageRange $range, array $positions): string
{
    $template = json_decode(AiFixtures::raw(), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
    $rows = [];
    foreach ($positions as [$page, $line]) {
        $row = $template;
        $row['estimate_ordinal'] = $ordinal;
        $row['page_index'] = $page;
        $row['source_anchor'] = 'page:'.$page.':line:'.$line;
        $row['row']['row_index'] = $page * 100000 + $line;
        $rows[] = $row;
    }

    return json_encode(['rows' => $rows, 'totals' => [], 'covered_pages' => range($range->start, $range->end - 1)], JSON_THROW_ON_ERROR);
}

test('page split сохраняет переменное число строк и публикует две сметы одним current commit', function (bool $fromIr): void {
    [$screeningWork, $lease, $run, $period] = PageRuntimeFixtures::work();
    if ($fromIr) {
        config(['intel.ir.enabled' => true]);
        $text = app(AnalysisRepresentation::class)->text($run);
        $source = DocumentVersion::query()->findOrFail($run->documentVersionId);
        $representation = DocumentRepresentation::query()->findOrFail($run->representationId);
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
        expect(app(DocumentIrProof::class)->publish($source->id, $source->content_hash, $run->representationHash->hex, $ir))->toBeTrue();
        // Simulate an inaccessible original and a confirmed eviction of the prepared input.
        // The source reference must remain valid to publish under the database trigger.
        Storage::disk($source->disk)->delete($source->storage_path);
        Storage::disk($source->disk)->assertMissing($source->storage_path);
        Storage::disk($representation->disk)->delete($representation->storage_path);
        Storage::disk($representation->disk)->assertMissing($representation->storage_path);
        DB::table('prc_document_blobs')->where('id', $representation->blob_id)->update([
            'deletion_generation' => 1, 'deletion_marked_at' => now()->subMinute(), 'evicted_at' => now(),
        ]);
        expect(app(AnalysisRepresentation::class)->text($run))->toBe($text);
    }
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $screen = static fn ($lease) => app(WorkFinalizer::class)->finish($lease,
        app(ScreeningHandler::class)->execute($screeningInput, app(ExecutionContextFactory::class)->open($lease)));
    PageRuntimeFixtures::capture($lease, $run, $period, ScreeningRuntimeFixtures::raw());
    $screen($lease);
    $lease = FinalizeFixtures::running($screeningWork);
    PageRuntimeFixtures::capture($lease, $run, $period, '{"pages":[{"page_index":0,"estimate_ordinal":1},{"page_index":1,"estimate_ordinal":1},{"page_index":2,"estimate_ordinal":2},{"page_index":3,"estimate_ordinal":2}],"ambiguous_pages":[]}', new PageRange(0, 4));
    $screen($lease);
    $screen(FinalizeFixtures::running($screeningWork));
    $plans = app(AnalysisPlanRepository::class)->plans($run);
    foreach ($plans as $index => $plan) {
        $window = $plan->windows[0];
        $workId = DB::table('prc_process_work')->where('stage', 'extraction')->where('input_payload->analysis_run_id', $run->id->value)
            ->where('input_payload->window_key', $window->windowKey)->soleValue('id');
        $work = new WorkId(new ProcessUuid($workId));
        $input = new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash);
        $apply = static fn ($lease) => app(WorkFinalizer::class)->finish($lease,
            app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
        $lease = FinalizeFixtures::running($work);
        if ($index === 0) {
            ExtractionRuntimeFixtures::capture($lease, $window, $period, '{"rows":[]}', 'MAX_TOKENS', range: new PageRange(0, 2));
            $apply($lease);
            $lease = FinalizeFixtures::running($work);
            expect($lease->checkpoint->stageProgress->checkpoint->pending)->toEqual([new PageRange(0, 1), new PageRange(1, 2)]);
            ExtractionRuntimeFixtures::capture($lease, $window, $period, pageExtractionFixtureRaw(1, new PageRange(0, 1), [[0, 0], [0, 1]]), range: new PageRange(0, 1));
            $apply($lease);
            $lease = FinalizeFixtures::running($work);
            ExtractionRuntimeFixtures::capture($lease, $window, $period, pageExtractionFixtureRaw(1, new PageRange(1, 2), [[1, 0]]), range: new PageRange(1, 2));
        } else {
            ExtractionRuntimeFixtures::capture($lease, $window, $period, pageExtractionFixtureRaw(2, new PageRange(2, 4), [[2, 0], [3, 0]]), range: new PageRange(2, 4));
        }
        $apply($lease);
        $apply(FinalizeFixtures::running($work));
        expect(DB::table('prc_estimates')->count())->toBe(0);
    }
    $publication = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id')));
    $lease = FinalizeFixtures::running($publication);
    $input = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $outcome = app(PublicationHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    expect(app(WorkFinalizer::class)->finish($lease, $outcome)->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_estimates')->count())->toBe(2)
        ->and(DB::table('prc_estimates')->whereRaw("raw_result->>'ordinal' = ordinal::text AND jsonb_array_length(raw_result->'rows') > 0")->count())->toBe(2)
        ->and(DB::table('prc_estimate_items')->count())->toBe(5)
        ->and(DB::table('prc_analysis_chunks')->count())->toBe(3)
        ->and(DB::table('llm_provider_calls')->count())->toBe(6)
        ->and(DB::table('llm_budget_reservations')->count())->toBe(6)
        ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->value('published_analysis_run_id'))->toBe($run->id->value);
    expect(app(WorkFinalizer::class)->finish($lease, $outcome)->status->value)->toBe('lost_ownership')
        ->and(DB::table('prc_estimates')->count())->toBe(2);
    expect(EstimatePublicationReceipt::matches($run->id->value))->toBe($fromIr);
    Http::assertNothingSent();
})->with(['обычное чтение' => false, 'оригинал недоступен, восстановление представления из IR' => true]);

test('одна квитанция сохраняет два чанка, после перезапуска добирается только пропуск без изменения плана v3', function (): void {
    [$screeningWork,$lease,$run,$period] = PageRuntimeFixtures::work(
        coverageStrategy: new CoverageStrategy(4, 0),
        analyzerVersion: AnalysisRecipe::POSITION_ANALYZER,
    );
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $screen = static fn ($lease) => app(WorkFinalizer::class)->finish($lease,
        app(ScreeningHandler::class)->execute($screeningInput, app(ExecutionContextFactory::class)->open($lease)));
    $ledger = DB::table('prc_analysis_runs')->where('id', $run->id->value);
    expect($ledger->value('declared_coverage_schema_version'))->toBe(3)
        ->and(json_decode($ledger->value('declared_coverage'), true)['estimates'])->toBeNull();
    PageRuntimeFixtures::capture($lease, $run, $period, ScreeningRuntimeFixtures::raw());
    $screen($lease);
    $lease = FinalizeFixtures::running($screeningWork);
    PageRuntimeFixtures::capture($lease, $run, $period, '{"pages":[{"page_index":0,"estimate_ordinal":1},{"page_index":1,"estimate_ordinal":1},{"page_index":2,"estimate_ordinal":1},{"page_index":3,"estimate_ordinal":1}],"ambiguous_pages":[]}', new PageRange(0, 4));
    $screen($lease);
    $screen(FinalizeFixtures::running($screeningWork));
    $sealed = $ledger->value('declared_coverage');
    $window = app(AnalysisPlanRepository::class)->plans($run)[0]->windows[0];
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_window_id', $window->id->value)
        ->where('input_payload->analysis_run_id', $run->id->value)
        ->where('input_payload->window_key', $window->windowKey)->soleValue('id')));
    $input = new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash);
    $execute = static fn ($lease) => app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    $lease = FinalizeFixtures::running($work);
    ExtractionRuntimeFixtures::capture($lease, $window, $period, pageExtractionFixtureRaw(1, new PageRange(0, 1), [[0, 0], [0, 2]]));
    $proposal = $execute($lease);
    $finalizer = app(WorkFinalizer::class);
    expect($finalizer->finish($lease, $proposal)->state?->value)->toBe('ready')
        ->and($finalizer->finish($lease, $proposal)->status->value)->toBe('lost_ownership');
    $chunks = DB::table('prc_analysis_chunks')->where('window_id', $window->id->value);
    expect($chunks->count())->toBe(2)
        ->and($chunks->pluck('output_ref')->unique())->toHaveCount(1)
        ->and(DB::table('llm_provider_calls')->count())->toBe(3);
    $lease = FinalizeFixtures::running($work);
    $gap = new PositionRange(1, 2);
    expect($lease->checkpoint->stageProgress->checkpoint->pending)->toEqual([$gap]);
    ExtractionRuntimeFixtures::capture($lease, $window, $period, pageExtractionFixtureRaw(1, new PageRange(0, 1), [[0, 1]]), range: $gap);
    $finalizer->finish($lease, $execute($lease));
    $lease = FinalizeFixtures::running($work);
    expect($finalizer->finish($lease, $execute($lease))->state?->value)->toBe('succeeded')
        ->and($chunks->count())->toBe(3)
        ->and(DB::table('llm_provider_calls')->count())->toBe(4)
        ->and($ledger->value('declared_coverage'))->toBe($sealed)
        ->and(app(AnalysisPlanRepository::class)->plans($run)[0]->windows[0])->toEqual($window);
    Http::assertNothingSent();
});
