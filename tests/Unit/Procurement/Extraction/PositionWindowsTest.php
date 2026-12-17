<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifestEntry;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Orchestration\ExtractionWindowSplitter;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\PositionBatch;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Extraction\Tracks\HybridPositionRows;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\StructuredDisposition;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;

function positionRun(string $provider, int $count, bool $dense = false, ?int $tokens = 16384, ?PageSourceManifest $prepared = null): AnalysisRunSnapshot
{
    $entries = [];
    $anchors = ['page:0' => 0];
    for ($i = 0; $i < $count; $i++) {
        $entries[] = new PositionManifestEntry($i, 'page:1', 1, $i + 1, $i + 1, '1.1', null, $dense, false);
        $anchors['page:0:line:'.$i] = 0;
    }
    $hash = ContentHash::of('source');
    $manifest = new PositionManifest($hash->hex, 'exact', $entries);
    $source = new PageSourceManifest($hash, 1, $anchors, [], $manifest);
    $source = PageSourceManifest::restore(CanonicalJson::encode($source->fields()));
    $source = $prepared ?? $source;
    $hash = $source->representationHash;
    $task = new TaskSnapshot(TaskPurpose::Rows, new PromptSnapshot('Extract positions', 1), AiFixtures::schema(PageExtractionOutputV2::class));
    $recipe = new AnalysisRecipe(ContentHash::of('p1'), AnalysisRecipe::POSITION_ANALYZER, new TaskManifest([$task]),
        new PinnedLlmContext($provider, 'fixture', 'v1', 'any', 'route/1', ['max_output_tokens' => $tokens], []),
        new CoverageStrategy(8, 1), 'RUB', 'ru-RU');

    return new AnalysisRunSnapshot(ProcessUuid::derived('positions'), 1, 1, $hash, $recipe, 1, 1, 1, 'test', source: $source);
}

test('контракт провайдера сохраняет непрерывные отрезки и запрашивает только пропуск после восстановления', function (string $provider): void {
    $run = positionRun($provider, 30);
    $plan = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 30), []);
    $window = $plan->windows[0];
    $checkpoint = new ExtractionCheckpoint([$window->range], []);
    $codec = new ExtractionStageCodec;
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);
    $chunks = [];
    $requests = [];
    $fakeProvider = static function (PositionRange $range) use (&$requests): string {
        $requests[] = $range->fields();
        $rows = [];
        for ($i = $range->start; $i < $range->end; $i++) {
            if ((count($requests) === 1 && $i >= 12 && $i < 15) || (count($requests) === 2 && $i === 13)) {
                continue;
            }
            $rows[] = new AnchoredEstimateRow(1, 'page:0:line:'.$i, 0, new EstimateRow($i, RowType::Item, "Строка {$i}", source_position_number: '1.1'));
        }
        $totals = count($requests) === 1 ? [new FlatTotalNode(1, 'total', null, 'page:0', 'Итого', '0')] : [];

        return CanonicalJson::encode((new PageExtractionOutputV2($rows, $totals, [0]))->toArray());
    };
    for ($call = 1; $call <= 3; $call++) {
        $range = $checkpoint->pending[0];
        $task = WindowExtractionTask::for($window, $range);
        $raw = $fakeProvider($range);
        $result = $validator->validate($task, $raw, 'STOP');
        expect($result->errors)->toBe([])->and($result->disposition)->toBe(StructuredDisposition::Accepted);
        $output = $result->data;
        $batch = ExtractionSemanticValidator::positions($run->source->positions, $range, $output->rows);
        [$checkpoint,$added] = $batch->project($window, $checkpoint, $output, new ArtifactRef('local', 'receipt-'.$call, ContentHash::of($raw)));
        array_push($chunks, ...$added);
        $encoded = $codec->encodeCheckpoint(new ExtractionProgress(checkpoint: $checkpoint, calls: $call));
        expect($encoded->schemaVersion)->toBe(5);
        $checkpoint = $codec->decodeCheckpoint($encoded)->checkpoint;
        if ($call === 1) {
            expect($checkpoint->pending)->toEqual([new PositionRange(12, 15)])
                ->and($added)->toHaveCount(2)->and($added[0]->outputRef)->toEqual($added[1]->outputRef)
                ->and($added[0]->subrangeKey)->not->toEqual($added[1]->subrangeKey);
            $totalCount = array_sum(array_map(static fn ($chunk): int => count(CanonicalJson::decodeAssocObject($chunk->canonicalRows)['totals']), $added));
            expect($totalCount)->toBe(1);
        } elseif ($call === 2) {
            expect($checkpoint->pending)->toEqual([new PositionRange(13, 14)])->and($added)->toHaveCount(2);
        }
    }
    expect($checkpoint->pending)->toBe([])->and($checkpoint->acceptedChunks)->toHaveCount(5)
        ->and($requests)->toBe([(new PositionRange(0, 30))->fields(), (new PositionRange(12, 15))->fields(), (new PositionRange(13, 14))->fields()]);
    DB::shouldReceive('selectOne')->once()->andReturnNull();
    $result = (new ChunkStitcher)->stitch($plan, array_reverse($chunks));
    expect($result->totals)->toHaveCount(1)->and(array_map(fn ($r) => $r->row->row_index, $result->rows))->toBe(range(0, 29));
})->with(['agenthub', 'openai', 'gemini']);

test('позиционные окна ограничены плотностью и бюджетом, срез на общей странице физически изолирован', function (): void {
    foreach ([[false, 16384, 30], [true, 16384, 15], [false, null, 20], [false, 4096, 8]] as [$dense,$tokens,$size]) {
        $run = positionRun('fixture', 100, $dense, $tokens);
        $plan = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 100), []);
        expect($plan->windows)->toHaveCount((int) ceil(100 / $size))->and($plan->windows[0]->range->end)->toBe($size);
    }
    $text = "[page:1]\n".implode("\n", array_map(fn ($i) => "MARKER_{$i}_", range(0, 99)));
    $slice = (new AnalysisRepresentation)->positionSlice($text, '{"unit":"page"}', $run->source, new PositionRange(40, 42));
    expect($slice)->toContain('MARKER_40_', 'MARKER_41_', '[pos:1]', '[pos:2]')->not->toContain('MARKER_39_', 'MARKER_42_');
});

test('нулевой прогресс, повреждённый JSON и MAX_TOKENS ограничены делением до одной позиции', function (): void {
    $run = positionRun('fixture', 4);
    $window = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 4), [])->windows[0];
    $progress = new ExtractionProgress;
    foreach ([['MAX_TOKENS', '{}'], ['STOP', '{'], ['STOP', CanonicalJson::encode((new PageExtractionOutputV2([], [], [0]))->toArray())]] as [$reason,$raw]) {
        $range = $progress->checkpoint?->pending[0] ?? $window->range;
        $task = WindowExtractionTask::for($window, $range);
        $result = (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate($task, $raw, $reason);
        expect($result->disposition)->not->toBe(StructuredDisposition::Accepted);
        $progress = ExtractionWindowSplitter::split($window, $progress);
    }
    expect($range)->toEqual(new PositionRange(0, 1))->and($progress)->toBe(BlockedReason::ExtractionIncomplete);
});

test('чистый блок TextGrid фиксируется локально, добор видит только остаток своего раздела', function (): void {
    $text = "[sheet:1:row:1]\nНаименование работ\n[sheet:1:row:2]\nЧистая позиция\n[sheet:1:row:3]\nПропуск\n[sheet:1:row:4]\nВторой раздел";
    $hash = ContentHash::of($text);
    $entries = [];
    for ($i = 0; $i < 3; $i++) {
        $entries[] = new PositionManifestEntry($i, 'sheet:Смета', 1, $i + 2, $i + 2, (string) ($i + 1), $i < 2 ? 1 : 2, false, false);
    }
    $coverage = '{"unit":"row","source_units":4,"covered":[[0,4]],"missing":[]}';
    $representation = new AnalysisRepresentation;
    $source = $representation->source($text, $hash, $coverage, ['position_manifest' => (new PositionManifest($hash->hex, 'exact', $entries))->fields()]);
    $run = positionRun('fixture', 3, prepared: $source);
    $plan = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 3), []);
    expect($plan->windows)->toHaveCount(2);
    $window = $plan->windows[0];
    $local = HybridPositionRows::index([['source_sheet_name' => 'Смета', 'passport' => ['estimate_type' => 'local_estimate', 'reference' => 'Проект 123'], 'rows' => [
        ['row_index' => 2, 'row_type' => 'item', 'name' => 'Чистая позиция', 'source_location' => 'sheet:1:row:2'],
    ]]], $text);
    $data = HybridPositionRows::output($window, [
        'local_rows' => $local, 'analysis_run_id' => $run->id->value, 'physical_call_id' => ProcessUuid::derived('mapper')->value,
    ]);
    expect($data->passport?->reference)->toBe('Проект 123');
    $raw = CanonicalJson::encode($data->toArray());
    $result = (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate(WindowExtractionTask::for($window, $window->range), $raw, 'STOP');
    expect($result->errors)->toBe([])->and($result->disposition)->toBe(StructuredDisposition::Accepted);
    $batch = ExtractionSemanticValidator::positions($source->positions, $window->range, $data->rows);
    [$checkpoint,$chunks] = $batch->project($window, new ExtractionCheckpoint([$window->range], []), $data, new ArtifactRef('local', 'mapper', ContentHash::of($raw)));
    expect($checkpoint->pending)->toEqual([new PositionRange(1, 2)])->and($chunks)->toHaveCount(1);
    $progress = new ExtractionProgress(checkpoint: $checkpoint, chunks: $chunks, local: true);
    expect((new ExtractionStageCodec)->encodeCheckpoint($progress)->schemaVersion)->toBe(5);
    $slice = $representation->positionSlice($text, $coverage, $source, $checkpoint->pending[0]);
    expect($slice)->toContain('Пропуск', 'Наименование работ', '[read_only:page:0:line:1]')->not->toContain('Чистая позиция', 'Второй раздел');
});

test('чужая позиция отклоняется, помеченная шапка не учитывается, подмена манифеста обнаруживается', function (): void {
    $run = positionRun('fixture', 4);
    $window = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 4), [])->windows[0];
    $task = WindowExtractionTask::for($window, new PositionRange(1, 2));
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);
    foreach (['read_only:page:0:line:0', 'page:0:line:0'] as $i => $anchor) {
        $rows = [new AnchoredEstimateRow(1, $anchor, 0, new EstimateRow(0, RowType::Item, 'Шапка')),
            new AnchoredEstimateRow(1, 'page:0:line:1', 0, new EstimateRow(1, RowType::Item, 'Цель'))];
        $result = $validator->validate($task, CanonicalJson::encode((new PageExtractionOutputV2($rows, [], [0]))->toArray()), 'STOP');
        if ($i === 0) {
            expect($result->disposition)->toBe(StructuredDisposition::Accepted)->and($result->data->rows)->toHaveCount(1);
        } else {
            expect($result->disposition)->not->toBe(StructuredDisposition::Accepted);
        }
    }
    $fields = $run->source->fields();
    $fields['position_manifest']['entries'][1]['source_position_number'] = '999';
    expect(fn () => PageSourceManifest::restore(CanonicalJson::encode($fields)))->toThrow(InvalidArgumentException::class);
});

test('без позиционных ID TextGrid ограничивает чтение 120 строками без требования 120 товаров', function (): void {
    $text = implode("\n", array_map(fn ($i) => "LINE_{$i}_", range(0, 249)));
    $representation = new AnalysisRepresentation;
    $source = $representation->source($text, ContentHash::of($text), '{"unit":"row","source_units":250,"covered":[[0,250]],"missing":[]}', []);
    $source = PageSourceManifest::restore(CanonicalJson::encode($source->fields()));
    $run = positionRun('fixture', 1, prepared: $source);
    $range = $source->gridRange(new PageRange(0, 3));
    $plan = (new WindowPlanner)->plan($run, 1, $range, []);
    expect($plan->windows)->toHaveCount(3);
    $window = $plan->windows[1];
    expect($window->range)->toEqual(new RowRange(120, 240));
    [$left,$right] = $window->range->split();
    expect($representation->gridSlice($text, $source, $right))->toContain('LINE_180_', 'LINE_239_')->not->toContain('LINE_179_', 'LINE_240_');
    $row = new AnchoredEstimateRow(1, 'page:1:line:60', 1, new EstimateRow(100060, RowType::Item, 'Позиция'));
    $raw = CanonicalJson::encode((new PageExtractionOutputV2([$row], [], [1]))->toArray());
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);
    expect($validator->validate(WindowExtractionTask::for($window, $right), $raw, 'STOP')->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($validator->validate(WindowExtractionTask::for($window, $left), $raw, 'STOP')->disposition)->not->toBe(StructuredDisposition::Accepted);
});

test('лимит вызовов окна и однозначность позиции проверяются до следующего деления', function (): void {
    $run = positionRun('fixture', 3);
    $window = (new WindowPlanner)->plan($run, 1, new PositionRange(0, 3), [])->windows[0];
    $progress = new ExtractionProgress(checkpoint: new ExtractionCheckpoint([$window->range], []), calls: $run->recipe->coverage->maxCallsPerWindow);
    expect(ExtractionWindowSplitter::split($window, $progress))->toBe(BlockedReason::ExtractionIncomplete);
    $manifest = new PositionManifest($run->representationHash->hex, 'exact', $run->source->positions->entries, [[0, 2], [3, 5], [6, 9]]);
    expect(fn () => PositionBatch::partition($manifest, $window->range, [1, 2]))->toThrow(InvalidArgumentException::class);
});

test('в масштабном плане каждая позиция принадлежит ровно одному окну', function (int $count): void {
    $pages = intdiv($count, 100);
    $entries = $anchors = [];
    $hash = ContentHash::of('large');
    for ($i = 0; $i < $count; $i++) {
        $page = intdiv($i, 100);
        $line = $i % 100;
        $anchors["page:{$page}"] = $page;
        $anchors["page:{$page}:line:{$line}"] = $page;
        $entries[] = new PositionManifestEntry($i, 'page:'.($page + 1), $page + 1, $line + 1, $line + 1, (string) $i, null, false, false);
    }
    $source = new PageSourceManifest($hash, $pages, $anchors, [], new PositionManifest($hash->hex, 'exact', $entries));
    $run = positionRun('fixture', 1, prepared: PageSourceManifest::restore(CanonicalJson::encode($source->fields())));
    $plan = (new WindowPlanner)->plan($run, 1, new PositionRange(0, $count), []);
    $ids = [];
    foreach ($plan->windows as $window) {
        array_push($ids, ...range($window->range->start, $window->range->end - 1));
    }
    expect($plan->windows)->toHaveCount(4 * $pages)->and($ids)->toBe(range(0, $count - 1));
})->with([500, 1000, 5000]);

test('версия запечатанного рецепта определяет доступность старого диалога', function (string $version, AnalysisInputMode $expected): void {
    $basis = positionRun('agenthub', 1);
    $original = $basis->recipe;
    $recipe = new AnalysisRecipe($original->preparationHash, $version, $original->tasks, $original->llm,
        $original->coverage, $original->currency, $original->locale);
    $restored = AnalysisRecipe::restore($recipe->json, AnalysisRecipe::CODEC_VERSION);
    $run = new AnalysisRunSnapshot($basis->id, 1, 1, $basis->representationHash, $restored, 1, 1, 1, 'test',
        source: $basis->source, inputMode: AnalysisInputMode::AttachedDocumentDialogue);

    expect(app(AnalysisRequestRepository::class)->effectiveInputMode($run))->toBe($expected);
})->with([
    ['attached-estimate/1', AnalysisInputMode::AttachedDocumentDialogue],
    ['estimate-pages/1', AnalysisInputMode::AttachedDocumentDialogue],
    ['estimate-pages/2', AnalysisInputMode::AttachedDocumentDialogue],
    ['estimate-positions/3', AnalysisInputMode::WindowedStructured],
    ['unknown/9', AnalysisInputMode::WindowedStructured],
]);

test('AgentHub использует границы неизвестного PDF из общего плана при любом числе страниц', function (int $pages): void {
    $hash = ContentHash::of('pdf');
    $anchors = [];
    for ($i = 0; $i < $pages; $i++) {
        $anchors['page:'.$i] = $i;
    }
    $source = new PageSourceManifest($hash, $pages, $anchors, [], new PositionManifest($hash->hex, 'unknown', []));
    $run = positionRun('agenthub', 1, prepared: $source);
    $plan = (new WindowPlanner)->plan($run, 1, new PageRange(0, $pages), $anchors);

    expect($plan->windows)->toHaveCount($pages);
    foreach ($plan->windows as $i => $window) {
        expect($window->range)->toEqual(new PageRange($i, $i + 1));
    }
})->with([19, 20, 21, 37, 41, 61, 130]);

test('восстановление уже начатого диалога сохраняет границы и закреплённый переспрос', function (): void {
    $progress = new AttachedDocumentUpload(ProcessUuid::derived('legacy'), ContentHash::of('pdf'),
        sliceIndex: 1, targetStartPage: 20, targetEndPage: 37, sliceStartPage: 19, sliceEndPage: 37, contextLeadPages: 1,
        reaskCount: 1, previousJobId: 'old-job', pendingCanonicalJson: '{}', pendingRepairPayload: ['section' => 2]);
    $codec = new ExtractionStageCodec;
    expect($codec->decodeCheckpoint($codec->encodeCheckpoint($progress)))->toEqual($progress);
});
