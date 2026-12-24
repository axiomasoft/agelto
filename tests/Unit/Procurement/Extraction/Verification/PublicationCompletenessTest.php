<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use Tests\Fixtures\Procurement\Extraction\CompletenessFixture;

pest()->group('kit-contract');

/** @param list<string> $anchors */
function publicationDocument(array $anchors, ?VerificationResult $verification = null, bool $windowed = false): CanonicalEstimateDocument
{
    $items = [];
    foreach ($anchors as $index => $anchor) {
        $items[] = ['row_index' => $index + 1, 'section_position' => null, 'work_type_name' => null, 'columns' => [
            'analysis_provenance' => json_encode([($windowed ? 'source_anchor' : 'source_location') => $anchor], JSON_THROW_ON_ERROR),
        ]];
    }

    return new CanonicalEstimateDocument([], [], [], [], $items, [], [], verification: $verification, positionAnchors: $anchors, windowed: $windowed);
}

test('точное покрытие требует каждую позицию, независимо от суммы, счётчика и номера', function (int $case): void {
    $manifest = PositionManifest::fromMeta(CompletenessFixture::prepare($case));
    $anchors = array_map(fn ($e) => $e->prefix().$e->end, $manifest->entries);
    EstimatePublisher::assertComplete([publicationDocument($anchors)], $manifest);
    expect(fn () => EstimatePublisher::assertComplete([publicationDocument([...$anchors, $anchors[0]])], $manifest))
        ->toThrow(PublicationBlocked::class)
        ->and(fn () => EstimatePublisher::assertComplete([publicationDocument($anchors), publicationDocument(['sheet:unknown:row:444'])], $manifest))
        ->toThrow(PublicationBlocked::class);
    $anchors[3] = $anchors[4];
    expect(fn () => EstimatePublisher::assertComplete([publicationDocument($anchors)], $manifest))->toThrow(PublicationBlocked::class, BlockedReason::ExtractionIncomplete->value);
    array_splice($anchors, 3, 1);
    expect(fn () => EstimatePublisher::assertComplete([publicationDocument($anchors)], $manifest))->toThrow(PublicationBlocked::class);
})->with([600, 602, 599]);

test('пустая смета или потеря стоимости останавливает всю партию до записи', function (): void {
    $good = publicationDocument(['sheet:1:row:1']);
    foreach (['cost_coverage_shortfall', 'no_item_rows', 'section_subtotal_mismatch'] as $code) {
        $bad = publicationDocument(['sheet:1:row:2'], new VerificationResult(EstimateValidationStatus::Suspicious,
            [new VerificationDiagnostic($code, 2, 'error', 'test', expected: '84.99', actual: '100.00')]));
        expect(fn () => EstimatePublisher::assertComplete([$good, $bad], null))->toThrow(PublicationBlocked::class);
    }
    expect(fn () => EstimatePublisher::assertComplete([], null))->toThrow(PublicationBlocked::class)
        ->and(fn () => EstimatePublisher::assertComplete([$good, publicationDocument([])], null))->toThrow(PublicationBlocked::class);
});

test('ошибка арифметики при полном покрытии остаётся в ReaskPolicy', function (): void {
    $verification = new VerificationResult(EstimateValidationStatus::Suspicious, [new VerificationDiagnostic('row_arithmetic_mismatch', 1, 'error', 'test')]);
    $doc = publicationDocument(['sheet:1:row:2'], $verification);
    $manifest = PositionManifestBuilder::grid("## SHEET: ЛСР\n1\t1\t2\t3\t4\n2\t1\tРаботы\t2");
    expect($manifest->confidence)->toBe('exact');
    EstimatePublisher::assertComplete([$doc], $manifest);
    expect((new ReaskPolicy)->decide($verification, new ReaskBudgetContext(1, null, null))->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);
});

test('компактный формат и координаты запечатанных окон v1 не меняют обязательства', function (int $count): void {
    $text = "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: ЛСР\n[sheet:1:row:1]\n1\t1\t2\t3\t4";
    $anchors = [];
    for ($n = 1; $n <= $count; $n++) {
        $r = $n + 1;
        $text .= "\n[sheet:1:row:{$r}]\n{$r}\t{$n}\tРаботы\t2";
        $i = 3 + $n * 2;
        $anchors[] = 'page:'.intdiv($i, 500).':line:'.($i % 500);
    }
    $fields = PositionManifestBuilder::preparedGrid($text);
    $manifest = PositionManifest::fromMeta(['position_manifest' => $fields]);
    expect($manifest->entries)->toHaveCount($count)
        ->and(isset($fields['encoding']))->toBe($count > 2000)
        ->and($manifest->missing($anchors, true))->toBe([]);
    $anchors[123] = $anchors[124];
    expect($manifest->missing($anchors, true))->toBe([123]);
})->with([500, 1000, 5000]);

test('номера строк в PDF учитывают пустые строки окна, при OCR обязательство неизвестно', function (): void {
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, "[page:1]\nЗаголовок\n1 Работы 1\n\n2 Монтаж 3\n[page:2]\n3 Монтаж 7\n");
    $manifest = PositionManifestBuilder::pdf($stream, false);
    expect($manifest->confidence)->toBe('exact')
        ->and($manifest->missing(['page:1:line:2', 'page:1:line:3', 'page:2:line:1']))->toBe([])
        ->and($manifest->missing(['page:0:line:1', 'page:0:line:3', 'page:1:line:0'], true))->toBe([])
        ->and(PositionManifestBuilder::pdf($stream, true)->confidence)->toBe('unknown');
    fclose($stream);
});

test('неподтверждённое покрытие требует проверки при признаках потерь', function (): void {
    $gap = new VerificationResult(EstimateValidationStatus::Suspicious, [new VerificationDiagnostic('numbering_gap', 2, 'warning', 'test')]);
    $doc = publicationDocument(['sheet:1:row:5'], $gap)->withCheckedCoverage('estimated');
    expect($doc->requiresCoverageReview)->toBeTrue()
        ->and(json_decode($doc->header['validation_notes'], true)['needs_review'])->toBeTrue()
        ->and(publicationDocument(['sheet:1:row:5'])->withCheckedCoverage('estimated')->requiresCoverageReview)->toBeFalse();
});

test('устаревший или повреждённый манифест не подтверждает полноту', function (): void {
    $meta = CompletenessFixture::prepare(600);
    expect(PositionManifest::fromMeta($meta, str_repeat('0', 64)))->toBeNull();
    $meta['position_manifest']['entries'][1]['position_id'] = 0;
    expect(PositionManifest::fromMeta($meta))->toBeNull();
    $meta['position_manifest']['algorithm_version'] = 'old';
    expect(PositionManifest::fromMeta($meta))->toBeNull();
});

test('сверка exact снимает только отметку о неподтверждённом покрытии', function (string $previous, string $next): void {
    $document = new CanonicalEstimateDocument([
        'validation_status' => $previous,
        'validation_notes' => json_encode(['coverage_note' => AttachedEstimateContract::COVERAGE_NOTE, 'reask_attempts' => 1], JSON_THROW_ON_ERROR),
    ], [], [], [], [], [], []);
    $header = $document->withCheckedCoverage('exact')->header;
    expect($header['validation_status'])->toBe($next)
        ->and(json_decode($header['validation_notes'], true))->toEqual(['coverage_confidence' => 'exact', 'reask_attempts' => 1]);
})->with([['valid_unverified_coverage', 'valid'], ['arithmetic_discrepancy_flagged', 'arithmetic_discrepancy_flagged']]);

test('новая публикация из старого источника без манифеста явно отмечает неопределённое покрытие', function (): void {
    $document = new CanonicalEstimateDocument(['validation_status' => 'valid'], [], [], [], [], [], []);
    $header = $document->withCheckedCoverage(null)->header;
    expect($header['validation_status'])->toBe('valid_unverified_coverage')
        ->and(json_decode($header['validation_notes'], true, flags: JSON_THROW_ON_ERROR))
        ->toEqual(['coverage_confidence' => 'unknown', 'needs_review' => true]);
});
