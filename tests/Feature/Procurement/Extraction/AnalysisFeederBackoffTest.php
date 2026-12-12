<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Ai\NoSelectableLlmAccounts;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeederBackoff;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

test('фидер приостанавливает только подтверждённое исчерпание всех аккаунтов и повторяет попытку после паузы', function (bool $global, int $retryAfter, int $delay): void {
    [$run] = PageRuntimeFixtures::prepared();
    $doc = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload('second PDF', $domain));
    $upload = DocumentStorageFixtures::upload('second text', $domain);
    $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $run, $coverage): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($version->head, $upload, $run->recipe->preparationHash,
            RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage);
    });

    $seconds = 0;
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('monotonicNs')->andReturnUsing(static function () use (&$seconds): int {
        return $seconds * 1_000_000_000;
    });
    app()->instance(AnalysisFeederBackoff::class, new AnalysisFeederBackoff($clock));
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $calls = 0;
    $selector->allows('selectForDocument')->andReturnUsing(static function () use (&$calls, $run, $global, $retryAfter) {
        if (++$calls === 1) {
            throw new OperationDenied('llm_all_routes_exhausted', previous: $global ? new NoSelectableLlmAccounts : null, retryAfterSeconds: $retryAfter);
        }

        return $run->recipe->llm;
    });
    app()->instance(AnalysisTargetSelector::class, $selector);
    $feeder = app(AnalysisFeeder::class);
    expect($feeder->reconcile())->toBe($global ? 0 : 1)
        ->and($calls)->toBe($global ? 1 : 2);
    if ($global) {
        $seconds = $delay - 1;
        expect($feeder->reconcile())->toBe(0)->and($calls)->toBe(1);
    }
    $seconds = $delay;
    expect($feeder->reconcile())->toBe($global ? 2 : 1)
        ->and($calls)->toBe(3)
        ->and(DB::table('prc_analysis_runs')->count())->toBe(2)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
})->with([
    'ограничение одного документа' => [false, 300, 0],
    'нижняя граница' => [true, 1, 30],
    'рекомендация провайдера' => [true, 45, 45],
    'верхняя граница' => [true, 300, 60],
]);
