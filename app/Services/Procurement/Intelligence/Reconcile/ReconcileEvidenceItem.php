<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

use App\Dto\Procurement\Intelligence\Demand\NormalizedQuantity;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;

/**
 * Нормализованная единица доказательства (требование ТЗ/спецификации, строка сметы/ВОР,
 * условие проекта договора, срок графика или справочное предложение `offer_example`)
 * для детерминированной сверки в `ConflictClassifier` (05.3, S05).
 */
final readonly class ReconcileEvidenceItem
{
    /**
     * @param  list<string>  $evidenceRefs
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $sourceFamily,
        public string $sourceOrigin,
        public string $evidenceId,
        public string $name,
        public ?string $code,
        public ?string $objectRef,
        public ?int $lotId,
        public ?int $documentId,
        public ?int $documentVersionId,
        public ?string $documentTitle,
        public ?string $documentContentHash,
        public ?string $clauseRef,
        public string $role,
        public string $actor,
        public string $polarity,
        public DemandKind $demandKind,
        public ?NormalizedQuantity $quantity,
        public bool $isExecutedFact = true,
        public array $evidenceRefs = [],
        public array $meta = [],
    ) {}

    public function isOfferExample(): bool
    {
        return $this->demandKind === DemandKind::OfferExample
            || $this->role === 'offer'
            || $this->role === 'example'
            || in_array($this->sourceFamily, ['kac', 'marketplace_offer'], true);
    }

    public function isCustomerSupplied(): bool
    {
        return $this->actor === 'customer';
    }

    /**
     * Формирует компактную структуру для `left_evidence_ref` / `right_evidence_ref` в `intel_link_decisions`.
     *
     * @return array<string, mixed>
     */
    public function toEvidenceRefArray(): array
    {
        return [
            'evidence_id' => $this->evidenceId,
            'source_family' => $this->sourceFamily,
            'source_origin' => $this->sourceOrigin,
            'name' => $this->name,
            'code' => $this->code,
            'object_ref' => $this->objectRef,
            'lot_id' => $this->lotId,
            'document_id' => $this->documentId,
            'document_version_id' => $this->documentVersionId,
            'document_title' => $this->documentTitle,
            'clause_ref' => $this->clauseRef,
            'role' => $this->role,
            'actor' => $this->actor,
            'polarity' => $this->polarity,
            'demand_kind' => $this->demandKind->value,
            'is_executed_fact' => $this->isExecutedFact,
            'quantity_raw' => $this->quantity?->rawQuantity,
            'unit_raw' => $this->quantity?->unitRaw,
            'canonical_unit_code' => $this->quantity?->canonicalUnitCode,
            'value_in_canonical_unit' => $this->quantity?->valueInCanonicalUnit,
            'value_si' => $this->quantity?->valueSi,
            'dimension' => $this->quantity?->dimension,
            'base_si_unit' => $this->quantity?->baseSiUnit,
            'evidence_refs' => $this->evidenceRefs,
        ];
    }

    /**
     * Канонический вектор версии источника для расчёта `source_versions_hash`.
     *
     * @return array<string, mixed>
     */
    public function versionFingerprintPayload(): array
    {
        return [
            'source_family' => $this->sourceFamily,
            'source_origin' => $this->sourceOrigin,
            'document_id' => $this->documentId,
            'document_version_id' => $this->documentVersionId,
            'document_content_hash' => $this->documentContentHash,
            'clause_ref' => $this->clauseRef,
            'name' => $this->name,
            'role' => $this->role,
            'actor' => $this->actor,
            'polarity' => $this->polarity,
            'is_executed_fact' => $this->isExecutedFact,
            'value_si' => $this->quantity?->valueSi,
            'canonical_unit_code' => $this->quantity?->canonicalUnitCode,
            'unit_raw' => $this->quantity?->unitRaw,
        ];
    }
}
