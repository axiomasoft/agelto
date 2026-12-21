<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;

/**
 * Прочитанная запись обзора пакета из `intel.intel_package_reviews` (05.3).
 */
final readonly class PackageReviewRecord
{
    /**
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $summaryJson
     * @param  list<array<string, mixed>>|null  $demandLines
     */
    public function __construct(
        public string $id,
        public SubjectKindCode $subjectKind,
        public int $subjectId,
        public int $procurementId,
        public ?int $lotId,
        public bool $isActive,
        public string $sourcePackageFingerprint,
        public string $rulesVersion,
        public array $coverage,
        public int $conflictsCount,
        public array $summaryJson,
        public PayloadStorageCode $demandLinesStorage,
        public int $demandLinesCount,
        public ?array $demandLines,
        public ?string $payloadDisk,
        public ?string $payloadRef,
        public ?int $payloadByteOffset,
        public ?int $payloadByteLength,
        public string $payloadSha256,
        public int $payloadBytes,
        public string $observedAt,
        public ?string $supersededAt,
        public string $createdAt,
    ) {}
}
