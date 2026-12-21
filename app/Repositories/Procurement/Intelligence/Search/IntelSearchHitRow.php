<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;

/**
 * Строка совпадения из `intel.intel_searchable_facts` после ранжирования.
 */
final readonly class IntelSearchHitRow
{
    /**
     * @param  list<int>  $effectiveTermIds
     * @param  array<string, mixed>  $evidenceLocator
     */
    public function __construct(
        public int $id,
        public string $epochMonth,
        public string $sourceResultId,
        public int $factOrdinal,
        public ?string $synthesisId,
        public ?string $sectionId,
        public int $procurementId,
        public ?int $lotId,
        public ?int $documentVersionId,
        public int $regionId,
        public SourceFamilyCode $sourceFamily,
        public string $itemRef,
        public ?string $parentItemRef,
        public ?string $objectRef,
        public ValueKindCode $valueKind,
        public RoleCode $role,
        public ActorCode $actor,
        public PolarityCode $polarity,
        public ProvenanceTierCode $provenanceTier,
        public ?string $parameterCode,
        public ?int $catTermId,
        public array $effectiveTermIds,
        public ?string $numMinSi,
        public ?string $numMaxSi,
        public int $unitId,
        public ?string $unitRaw,
        public array $evidenceLocator,
        public PiiStateCode $piiState,
        public int $snapshotGeneration,
        public ?string $sourceObservedAt,
        public string $searchText,
        public float $rankScore,
        public ?string $documentTitle = null,
    ) {}

    public function withDocumentTitle(?string $documentTitle): self
    {
        return new self(
            id: $this->id,
            epochMonth: $this->epochMonth,
            sourceResultId: $this->sourceResultId,
            factOrdinal: $this->factOrdinal,
            synthesisId: $this->synthesisId,
            sectionId: $this->sectionId,
            procurementId: $this->procurementId,
            lotId: $this->lotId,
            documentVersionId: $this->documentVersionId,
            regionId: $this->regionId,
            sourceFamily: $this->sourceFamily,
            itemRef: $this->itemRef,
            parentItemRef: $this->parentItemRef,
            objectRef: $this->objectRef,
            valueKind: $this->valueKind,
            role: $this->role,
            actor: $this->actor,
            polarity: $this->polarity,
            provenanceTier: $this->provenanceTier,
            parameterCode: $this->parameterCode,
            catTermId: $this->catTermId,
            effectiveTermIds: $this->effectiveTermIds,
            numMinSi: $this->numMinSi,
            numMaxSi: $this->numMaxSi,
            unitId: $this->unitId,
            unitRaw: $this->unitRaw,
            evidenceLocator: $this->evidenceLocator,
            piiState: $this->piiState,
            snapshotGeneration: $this->snapshotGeneration,
            sourceObservedAt: $this->sourceObservedAt,
            searchText: $this->searchText,
            rankScore: $this->rankScore,
            documentTitle: $documentTitle,
        );
    }
}
