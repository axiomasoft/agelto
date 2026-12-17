<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifestEntry;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Orchestration\ExtractionWindowSplitter;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\StructuredDisposition;
use PHPUnit\Framework\Assert;
use Tests\Support\ProcessCore\AiFixtures;

test('неделимое окно получает ровно один повтор с учётом бюджета и восстановления', function (StructuredDisposition $failure): void {
    $hash = ContentHash::of('source');
    $manifest = new PositionManifest($hash->hex, 'exact', [new PositionManifestEntry(0, 'page:1', 1, 1, 1, '1', null, false, false)]);
    $source = new PageSourceManifest($hash, 1, ['page:0' => 0, 'page:0:line:0' => 0], [], $manifest);
    $task = new TaskSnapshot(TaskPurpose::Rows, new PromptSnapshot('Extract positions', 1), AiFixtures::schema(PageExtractionOutputV2::class));
    $recipe = new AnalysisRecipe($hash, AnalysisRecipe::POSITION_ANALYZER, new TaskManifest([$task]),
        new PinnedLlmContext('fixture', 'fixture', 'v1', 'any', 'route/1', [], []),
        new CoverageStrategy(8, 1, maxCallsPerWindow: 2), 'RUB', 'ru-RU');
    $run = new AnalysisRunSnapshot(ProcessUuid::derived('retry'), 1, 1, $hash, $recipe, 1, 1, 1, 'test', source: $source);
    $range = new PositionRange(0, 1);
    $window = (new WindowPlanner)->plan($run, 1, $range, [])->windows[0];

    $retry = ExtractionWindowSplitter::split($window, new ExtractionProgress, rejection: $failure);
    Assert::assertInstanceOf(ExtractionProgress::class, $retry);
    $codec = new ExtractionStageCodec;
    $resumed = $codec->decodeCheckpoint($codec->encodeCheckpoint(new ExtractionProgress($retry->checkpoint, reasks: $retry->reasks, calls: 1)));
    Assert::assertInstanceOf(ExtractionProgress::class, $resumed);
    expect($resumed->checkpoint?->pending)->toEqual([$range])
        ->and($resumed->reasks)->toBe([$window->subrangeKey($range)->hex => 1])
        ->and(ExtractionWindowSplitter::split($window, $retry, rejection: $failure))->toBe(BlockedReason::ExtractionIncomplete)
        ->and(ExtractionWindowSplitter::split($window, new ExtractionProgress(calls: 1), rejection: $failure))->toBe(BlockedReason::ExtractionIncomplete)
        ->and(ExtractionWindowSplitter::split($window, new ExtractionProgress, rejection: StructuredDisposition::SplitRequired))->toBe(BlockedReason::ExtractionIncomplete);
})->with([StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics]);

/** @param list<array<string,string>> $rows */
function checkedSectionDocument(array $rows, string $type = 'local_estimate'): CanonicalEstimateDocument
{
    $contract = new AttachedEstimateContract;
    $raw = CanonicalJson::encode(['e' => [['pp' => ['et' => $type, 'cm' => 'base_index'], 'ta' => '100', 'r' => $rows]]]);
    $estimate = $contract->validateStructure($raw, $contract::schema())['estimates'][0];

    return new CanonicalEstimateDocument([], [], [], [], [
        ['row_index' => 2, 'section_position' => null, 'work_type_name' => null, 'columns' => []],
    ], [], [], verification: $contract->verifyEstimate($estimate), positionAnchors: ['sheet:1:row:2']);
}

test('базисные суммы БИМ требуют проверки без точного манифеста', function (): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Раздел 1'],
        ['n' => 'Монтаж', 'q' => '1', 'tb' => '10'],
        ['t' => 'subtotal', 'n' => 'Итого по разделу', 'ct' => '100'],
    ]);
    $manifest = PositionManifestBuilder::grid("## SHEET: ЛСР\n1\t1\t2\t3\t4\n2\t1\tМонтаж\t1");
    EstimatePublisher::assertComplete([$document], null);
    EstimatePublisher::assertComplete([$document], $manifest);
    expect($manifest->confidence)->toBe('exact')
        ->and($document->verification?->hasCode('cost_coverage_unverified'))->toBeTrue()
        ->and($document->verification?->hasCode('cost_coverage_shortfall'))->toBeFalse()
        ->and($document->withCheckedCoverage(null)->requiresCoverageReview)->toBeTrue()
        ->and($document->withCheckedCoverage('estimated')->requiresCoverageReview)->toBeTrue()
        ->and($document->withCheckedCoverage($manifest->confidence)->requiresCoverageReview)->toBeFalse();
});

test('повтор итога раздела и итог сметы не скрывают пустой следующий раздел', function (): void {
    $rows = [
        ['t' => 'section_header', 'n' => 'Раздел 1'],
        ['n' => 'Монтаж', 'ct' => '60'],
        ['t' => 'subtotal', 'n' => 'Итого по разделу', 'ct' => '60'],
        ['t' => 'subtotal', 'n' => 'Всего по разделу', 'ct' => '60'],
        ['t' => 'section_header', 'n' => 'Раздел 2'],
        ['n' => 'Доставка', 'ct' => '40'],
        ['t' => 'subtotal', 'n' => 'Итого по смете', 'ct' => '100'],
    ];
    $document = checkedSectionDocument($rows);
    EstimatePublisher::assertComplete([$document], null);
    expect($document->verification?->hasCode('section_subtotal_mismatch'))->toBeFalse();
    $empty = checkedSectionDocument([...$rows,
        ['t' => 'section_header', 'n' => 'Раздел 3'],
        ['t' => 'subtotal', 'n' => 'Итого по разделу', 'ct' => '20'],
    ]);
    expect(fn () => EstimatePublisher::assertComplete([$empty], null))->toThrow(PublicationBlocked::class);
});

test('позиция без суммы не подтверждает покрытие раздела даже при совпадении общего итога', function (): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Раздел 1'],
        ['n' => 'Монтаж', 'ct' => '100'],
        ['t' => 'section_header', 'n' => 'Раздел 2'],
        ['n' => 'Доставка', 'q' => '1'],
        ['t' => 'subtotal', 'n' => 'Итого по разделу', 'ct' => '20'],
    ]);
    expect(fn () => EstimatePublisher::assertComplete([$document], null))->toThrow(PublicationBlocked::class);
});

test('ССР сверяет накопительный итог с позициями выбранных глав после открытия пустой главы', function (string $label, string $total): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Глава 1. Подготовка территории'],
        ['n' => 'Подготовка', 'ct' => '40'],
        ['t' => 'subtotal', 'n' => 'Итого по главе 1', 'ct' => '40'],
        ['t' => 'section_header', 'n' => 'Глава 2. Основные объекты'],
        ['n' => 'Строительство', 'ct' => '60'],
        ['t' => 'subtotal', 'n' => 'Итого по главе 2', 'ct' => '60'],
        ['t' => 'section_header', 'n' => 'Глава 7. Благоустройство'],
        ['t' => 'subtotal', 'n' => $label, 'ct' => $total],
        ['t' => 'subtotal', 'n' => 'Итого по главам 1–7', 'ct' => '100'],
    ], 'summary_estimate');

    EstimatePublisher::assertComplete([$document], null);
    expect($document->verification?->hasCode('section_subtotal_mismatch'))->toBeFalse();
})->with([
    ['Итого по Главам 1–7', '100'],
    ['ВСЕГО ПО ГЛАВАМ 2 — 7', '60'],
    ['Итого по главам 1-2', '100'],
    ['Итого по главам с 1 по 7:', '100'],
    ['Всего по гл. 1−7', '100'],
]);

test('ССР проверяет диапазон после подытога и не засчитывает заявленную сумму вместо позиций', function (): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Глава 1'],
        ['n' => 'Подготовка', 'ct' => '40'],
        ['t' => 'section_header', 'n' => 'Глава 2'],
        ['n' => 'Монтаж', 'ct' => '60'],
        ['t' => 'subtotal', 'n' => 'Итого по главе 2', 'ct' => '60'],
        ['t' => 'subtotal', 'n' => 'Итого по главам 1–2', 'ct' => '150'],
    ], 'summary_estimate');

    $issues = $document->verification?->diagnosticsByCode('section_subtotal_mismatch') ?? [];
    expect($issues)->toHaveCount(1)
        ->and($issues[0]->expected)->toBe('100.00')
        ->and($issues[0]->delta)->toBe('50.00')
        ->and(fn () => EstimatePublisher::assertComplete([$document], null))->toThrow(PublicationBlocked::class);
});

test('накопительный итог не закрывает пустую главу с собственным ненулевым подытогом', function (): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Глава 1'],
        ['n' => 'Монтаж', 'ct' => '100'],
        ['t' => 'section_header', 'n' => 'Глава 7'],
        ['t' => 'subtotal', 'n' => 'Итого по главам 1–7', 'ct' => '100'],
        ['t' => 'subtotal', 'n' => 'Итого по главе 7', 'ct' => '20'],
    ], 'summary_estimate');

    $issues = $document->verification?->diagnosticsByCode('section_subtotal_mismatch') ?? [];
    expect($issues)->toHaveCount(1)
        ->and($issues[0]->actual)->toBe('20.00')
        ->and(fn () => EstimatePublisher::assertComplete([$document], null))->toThrow(PublicationBlocked::class);
});

test('итог диапазона учитывает открытую главу и не сбрасывает её позиции', function (): void {
    $document = checkedSectionDocument([
        ['t' => 'section_header', 'n' => 'Глава 1'],
        ['n' => 'Подготовка', 'ct' => '25.50'],
        ['t' => 'section_header', 'n' => 'Глава 2'],
        ['n' => 'Монтаж', 'ct' => '74.50'],
        ['t' => 'subtotal', 'n' => 'Итого по главам 1–2', 'ct' => '100'],
        ['t' => 'subtotal', 'n' => 'Итого по главе 2', 'ct' => '74.50'],
    ], 'summary_estimate');

    EstimatePublisher::assertComplete([$document], null);
    expect($document->verification?->hasCode('section_subtotal_mismatch'))->toBeFalse();
});
