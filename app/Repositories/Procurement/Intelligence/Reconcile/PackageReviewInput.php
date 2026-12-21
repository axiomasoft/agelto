<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Входная структура для атомарного сохранения `PackageReview` в `intel.intel_package_reviews` (05.3).
 */
final readonly class PackageReviewInput
{
    /**
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $summaryJson
     * @param  list<array<string, mixed>>  $demandLines
     */
    public function __construct(
        public SubjectKindCode $subjectKind,
        public int $subjectId,
        public int $procurementId,
        public ?int $lotId,
        public string $sourcePackageFingerprint,
        public string $rulesVersion,
        public array $coverage,
        public int $conflictsCount,
        public array $summaryJson,
        public array $demandLines,
        public DateTimeImmutable $observedAt,
        public bool $forceRebuild = false,
    ) {
        if ($subjectId <= 0 || $procurementId <= 0) {
            throw new InvalidArgumentException('subjectId and procurementId must be positive.');
        }
        if ($lotId !== null && $lotId <= 0) {
            throw new InvalidArgumentException('lotId must be positive or null.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $sourcePackageFingerprint) !== 1) {
            throw new InvalidArgumentException('sourcePackageFingerprint must be a 64-char lowercase hex SHA-256.');
        }
        if (trim($rulesVersion) === '') {
            throw new InvalidArgumentException('rulesVersion must not be empty.');
        }
        if ($conflictsCount < 0) {
            throw new InvalidArgumentException('conflictsCount must be non-negative.');
        }
    }
}
