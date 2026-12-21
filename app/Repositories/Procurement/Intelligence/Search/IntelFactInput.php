<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;

/**
 * Типизированная входная запись для идемпотентного upsert в `intel.intel_searchable_facts`.
 */
final readonly class IntelFactInput
{
    /**
     * @param  list<int>  $effectiveTermIds
     * @param  array<string, mixed>  $regimeFlags
     * @param  array<string, mixed>  $evidenceLocator
     */
    public function __construct(
        public int $factOrdinal,
        public SubjectKindCode $subjectKind,
        public int $subjectId,
        public ?int $procurementId,
        public ?int $lotId,
        public ?int $documentVersionId,
        public int $regionId,
        public SourceFamilyCode $sourceFamily,
        public string $itemRef,
        public ValueKindCode $valueKind,
        public RoleCode $role,
        public ActorCode $actor,
        public PolarityCode $polarity,
        public ProvenanceTierCode $provenanceTier,
        public array $evidenceLocator,
        public PiiStateCode $piiState,
        public int $redactorVersion,
        public int $snapshotGeneration,
        public string $searchText,
        public ?string $synthesisId = null,
        public ?string $sectionId = null,
        public ?string $parentItemRef = null,
        public ?string $objectRef = null,
        public ?int $nullReasonId = null,
        public ?string $parameterCode = null,
        public ?int $catTermId = null,
        public array $effectiveTermIds = [],
        public ?string $numMinSi = null,
        public ?string $numMaxSi = null,
        public ?bool $minInclusive = null,
        public ?bool $maxInclusive = null,
        public int $unitId = 0,
        public ?string $unitRaw = null,
        public array $regimeFlags = [],
        public ?string $sourceObservedAt = null,
    ) {}
}
