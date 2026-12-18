<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ChunkAssemblyFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('structured-extraction-contract', 'analysis-execution');

test('при двух последних контрольных точках только одно завершение открывает публикацию', function (bool $reverse): void {
    FinancialFixtures::reset();
    $first = AiFixtures::window(sealPlan: false);
    $last = new AnalysisWindowSnapshot(LedgerFixtures::uuid(), $first->run, 'rows:1:3', new RowRange(1, 3), 1, ChunkAssemblyFixtures::anchors(3));
    DB::transaction(function () use ($first, $last): void {
        $repo = app(AnalysisRepository::class);
        $repo->storeWindowsLocked($last->run, [$last]);
        app(AnalysisPlanRepository::class)->sealLocked($first->run, [
            new AnalysisWindowPlan($first->run, 1, new RowRange(0, 3), [$first, $last]),
        ]);
    });
    foreach ([$first, $last] as $window) {
        $chunk = ChunkAssemblyFixtures::chunk($window);
        $reference = AiFixtures::storeChunk(new ValidatedChunk(
            $chunk->id, $window, $chunk->range, 0, AiFixtures::output($chunk->canonicalRows),
            new StructuredResult(StructuredDisposition::Accepted, ExtractionOutput::from(json_decode($chunk->canonicalRows, true, flags: JSON_THROW_ON_ERROR))),
        ));
        DB::transaction(fn () => app(AnalysisRepository::class)->storeWindowProgressLocked($window, new ExtractionCheckpoint([], [$reference])));
    }
    $complete = static fn (AnalysisWindowSnapshot $window): string => '$repo = app('.AnalysisRepository::class.'::class);'
        .'$run = $repo->getRun(new '.ProcessUuid::class.'('.var_export($window->run->id->value, true).'));'
        .'$window = $repo->windowsForRun($run)['.var_export($window->id->value, true).'];'
        .'return ["publish" => $repo->completeWindowLocked($window)];';
    $results = ConcurrentTransactions::concurrently([
        'first' => 'return \\Tests\\Support\\ProcessCore\\FinalizeFixtures::holdUntilWaiter(function () { '.$complete($reverse ? $last : $first).' });',
        'last' => 'return \\Tests\\Support\\ProcessCore\\FinalizeFixtures::afterHolder(function () { return \\Illuminate\\Support\\Facades\\DB::transaction(function () { '.$complete($reverse ? $first : $last).' }); });',
    ]);
    expect($results['first']['publish'])->toBeFalse()
        ->and($results['last']['publish'])->toBeTrue();
})->with([false, true]);

test('публикация связывает ошибку первой части с её страницей и исключает повтор из контекстных страниц', function (): void {
    $target = new SectionRepairTarget('first', '20', ['11'], '100.00', '90.00', '10.00');
    $other = new SectionRepairTarget('last', '21', ['12'], '100.00', '90.00', '10.00');
    expect(SectionRepairTarget::allWithin([$other, $target], new PageRange(20, 21), false))->toBeFalse()
        ->and(SectionRepairTarget::allWithin([$target, $other], new PageRange(19, 21), false))->toBeTrue();

    $run = ChunkAssemblyFixtures::run();
    $parts = [
        ['slice_index' => 0, 'target_start_page' => 1, 'target_end_page' => 20],
        ['slice_index' => 1, 'slice_start_page' => 19, 'target_start_page' => 21, 'target_end_page' => 21],
    ];
    $estimate = ['ordinal' => 1, 'currency' => 'RUB', 'rows' => [], 'totals' => [
        ['node_id' => 'a', 'parent_id' => null, 'label' => 'Итого', 'value' => '100.00', 'source_location' => 'page:20:line:4'],
    ]];
    $verification = new VerificationResult(EstimateValidationStatus::ArithmeticDiscrepancyFlagged, repairTargets: [$target]);
    foreach ([$parts, array_reverse($parts)] as $receipts) {
        $doc = CanonicalEstimateDocument::fromAttached($run, $estimate, [], null, null,
            sliceProvenance: ['slice_receipts' => $receipts], verificationResult: $verification);
        $notes = json_decode($doc->header['validation_notes'], true, flags: JSON_THROW_ON_ERROR);
        expect($notes['repair_target_fragments'])->toBe([['slice:0']])
            ->and($notes['reask_reason'])->toBe('repair_requires_separate_work')
            ->and($notes['reask_attempts'])->toBe(0);
    }
});
