<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;

function legacyScreeningFixture(array $overrides = []): array
{
    return array_replace([
        'confidence' => 0.9,
        'description' => 'Документ',
        'tags' => [],
        'page_count_estimate' => 3,
        'ignore_reason' => null,
        'branch_reason' => 'analyzer_available',
        'extraction_dispatched' => false,
    ], $overrides);
}

test('восстанавливает все допустимые исторические решения и сохраняет их смысл', function (string $type, array $overrides, ScreeningDisposition $disposition, ScreeningDecisionReason $reason): void {
    $stored = StoredScreeningResult::fromLegacy($type, legacyScreeningFixture($overrides));
    $restored = StoredScreeningResult::fromArray($stored->toArray());

    expect($restored->decision->disposition)->toBe($disposition)
        ->and($restored->decision->reason)->toBe($reason)
        ->and($restored->toLegacyArray())->toBe($stored->toLegacyArray());
})->with([
    ['estimate', ['branch_reason' => 'analyzer_available', 'extraction_dispatched' => true], ScreeningDisposition::Extract, ScreeningDecisionReason::AnalyzerAvailable],
    ['tech_spec', ['branch_reason' => 'known_type_no_analyzer'], ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer],
    ['estimate', ['branch_reason' => 'ignore_rule'], ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule],
    ['estimate', ['branch_reason' => 'low_confidence', 'confidence' => 0.3], ScreeningDisposition::Ignore, ScreeningDecisionReason::LowConfidence],
    ['estimate', ['branch_reason' => null, 'needs_review' => true, 'confidence' => 0.5], ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence],
]);

test('отклоняет исторические результаты с противоречивыми или неполными данными', function (string $type, array $overrides, string $message): void {
    expect(fn () => StoredScreeningResult::fromLegacy($type, legacyScreeningFixture($overrides)))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['missing', [], 'unknown document type'],
    ['estimate', ['extra' => 1], 'unmappable keys'],
    ['estimate', ['extraction_dispatched' => null], 'extraction_dispatched'],
    ['estimate', ['confidence' => '0.5'], 'numeric confidence'],
    ['estimate', ['needs_review' => 'yes'], 'decision markers'],
    ['estimate', ['needs_review' => true], 'both needs_review'],
    ['estimate', ['needs_review' => true, 'branch_reason' => null, 'confidence' => 0.7], 'borderline interval'],
    ['estimate', ['branch_reason' => 'low_confidence', 'confidence' => 0.4], 'low-confidence interval'],
    ['estimate', ['branch_reason' => 'unknown'], 'unknown-type mapping'],
    ['unknown', ['branch_reason' => 'known_type_no_analyzer'], 'cannot target unknown'],
    ['estimate', ['page_count_estimate' => -1], 'page_count_estimate'],
    ['estimate', ['confidence' => 1.5], 'finite and in'],
    ['estimate', ['description' => null], 'summary is required'],
]);

test('отклоняет повреждённый envelope результата скрининга', function (): void {
    expect(fn () => StoredScreeningResult::fromArray(['schema_version' => 1]))->toThrow(InvalidArgumentException::class, 'schema_version')
        ->and(fn () => StoredScreeningResult::fromArray(['schema_version' => 2]))->toThrow(InvalidArgumentException::class, 'screening and decision');
});
