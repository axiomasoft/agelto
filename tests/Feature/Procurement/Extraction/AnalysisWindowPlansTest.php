<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Orchestration\ExtractionWindowSplitter;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ChunkAssemblyFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('structured-extraction-contract', 'analysis-execution');

test('план читает все окна одним запросом в порядке покрытия и исключает отдельный ремонт многооконной сметы', function (): void {
    FinancialFixtures::reset();
    $first = AiFixtures::window(sealPlan: false);
    $run = $first->run;
    $second = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'b', new RowRange(1, 3), 1, ChunkAssemblyFixtures::anchors(3));
    $third = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'a', new RowRange(2, 4), 1, ChunkAssemblyFixtures::anchors(4));
    $last = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'other', new RowRange(4, 5), 2, ChunkAssemblyFixtures::anchors(5));
    $expected = [
        new AnalysisWindowPlan($run, 1, new RowRange(0, 4), [$first, $second, $third]),
        new AnalysisWindowPlan($run, 2, $last->range, [$last]),
    ];
    $plans = app(AnalysisPlanRepository::class);
    DB::transaction(function () use ($run, $last, $third, $second, $plans, $expected): void {
        app(AnalysisRepository::class)->storeWindowsLocked($run, [$last, $third, $second]);
        $plans->sealLocked($run, $expected);
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $restored = $plans->plans($run);
        $queries = DB::getQueryLog();
        DB::flushQueryLog();
        $skipped = $plans->planForWindow($second, singleOnly: true);
        $siblingQueries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect($restored)->toEqual($expected)
        ->and($restored[0]->windows[1]->run)->toBe($restored[1]->windows[0]->run)
        ->and(array_filter($queries, static fn (array $query): bool => str_contains($query['query'], 'prc_analysis_windows')))->toHaveCount(1)
        ->and(count($queries))->toBeLessThanOrEqual(3)
        ->and($skipped)->toBeNull()
        ->and($siblingQueries)->toHaveCount(1)
        ->and($plans->planForWindow($second))->toEqual($expected[0])
        ->and($plans->planForWindow($last, singleOnly: true))->toEqual($expected[1]);
});

test('чужое окно или повтор идентификатора не замещает пропущенное окно того же плана', function (bool $foreign): void {
    FinancialFixtures::reset();
    $first = AiFixtures::window(sealPlan: false);
    $other = AiFixtures::window();
    $run = $first->run;
    $second = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $run, 'b', new RowRange(1, 3), 1, ChunkAssemblyFixtures::anchors(3));
    $analyses = app(AnalysisRepository::class);
    expect(fn () => DB::transaction(fn () => $analyses->storeWindowsLocked($run, [$second, $other])))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('prc_analysis_windows')->where('run_id', $run->id->value)->count())->toBe(1);

    // Количество ссылок совпадает с количеством окон, но один идентификатор неверен.
    DB::transaction(fn () => $analyses->storeWindowsLocked($second->run, [$second]));
    $declaration = ['estimates' => [[
        'estimate_ordinal' => 1,
        'required' => (new RowRange(0, 3))->fields(),
        'windows' => [$first->id->value, $foreign ? $other->id->value : $first->id->value],
    ]]];
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'declared_coverage' => json_encode($declaration, JSON_THROW_ON_ERROR),
        'declared_coverage_schema_version' => 1,
    ]);
    expect(fn () => app(AnalysisPlanRepository::class)->plans($run))->toThrow(PublicationBlocked::class);
})->with([false, true]);

test('деление при переполнении контекста сохраняет квитанции предыдущих диапазонов и бюджет после перезапуска', function (): void {
    FinancialFixtures::reset();
    $window = AiFixtures::window(range: new RowRange(0, 8));
    $head = new RowRange(2, 6);
    $tail = new RowRange(6, 8);
    $key = $window->subrangeKey($head)->hex;
    $accepted = new ChunkReference(LedgerFixtures::uuid(), ContentHash::of('rows:0:2'));
    $progress = new ExtractionProgress(
        checkpoint: new ExtractionCheckpoint([$head, $tail], [$accepted], 2),
        depths: [$key => 2],
        reasks: [$key => 1],
        geminiContinuation: ['account' => 'account', 'model' => 'model', 'predecessor_id' => null, 'interaction_id' => 'first',
            'document_bearing' => true, 'scope' => 'window', 'used_tokens' => 51],
        repairAttempts: 1,
        primaryCostUsd: '0.10000001',
        cumulativeRepairCostUsd: '0.02000000',
        repairReason: 'reask_exhausted',
    );
    $codec = new ExtractionStageCodec;
    $split = ExtractionWindowSplitter::split($window, $progress);
    $resumed = $codec->decodeCheckpoint($codec->encodeCheckpoint($split));
    [$left, $right] = $head->split();
    expect($resumed->checkpoint->pending)->toEqual([$left, $right, $tail])
        ->and($resumed->checkpoint->acceptedChunks)->toEqual([$accepted])
        ->and($resumed->checkpoint->splitCount)->toBe(3)
        ->and($resumed->depths[$window->subrangeKey($left)->hex])->toBe(3)
        ->and($resumed->depths[$window->subrangeKey($right)->hex])->toBe(3)
        ->and($resumed->reasks)->toBe($progress->reasks)
        ->and($resumed->geminiContinuation)->toEqual($progress->geminiContinuation)
        ->and($resumed->repairAttempts)->toBe(1)
        ->and($resumed->primaryCostUsd)->toBe('0.10000001')
        ->and($resumed->cumulativeRepairCostUsd)->toBe('0.02000000')
        ->and($resumed->repairReason)->toBe('reask_exhausted')
        ->and($resumed->physicalCallId)->toBeNull();

    $atLimit = new ExtractionProgress(checkpoint: $progress->checkpoint, depths: [$key => 16]);
    expect(ExtractionWindowSplitter::split($window, $atLimit))->toBe(BlockedReason::ExtractionIncomplete)
        ->and(ExtractionWindowSplitter::split($window, $atLimit, inlinePdf: true))->toBe(BlockedReason::DocumentQuality);
});
