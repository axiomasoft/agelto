<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;

/**
 * Нормализованная строка ведомости потребности (05.1, S05).
 */
final readonly class DemandLine
{
    /**
     * @param  numeric-string|null  $unitPriceCurr
     * @param  numeric-string|null  $totalPriceCurr
     * @param  list<string>  $evidenceRefs
     */
    public function __construct(
        public string $lineKey,
        public int $procurementId,
        public int $estimateId,
        public ?int $documentId,
        public ?int $documentVersionId,
        public ?string $documentTitle,
        public ?string $estimateNumber,
        public EstimateLevel $estimateLevel,
        public EstimateSourceFormat $sourceFormat,
        public string $clusterKey,
        public DuplicateClusterStatus $clusterStatus,
        public ?int $canonicalEstimateId,
        public string $sourceOrigin,
        public ?int $itemId,
        public ?int $resourceId,
        public ?int $rowIndex,
        public ?string $sourcePositionNumber,
        public ?string $sectionTitle,
        public ?string $workTypeTitle,
        public ?string $code,
        public string $name,
        public DemandKind $demandKind,
        public DemandSubkind $demandSubkind,
        public NormalizedQuantity $quantity,
        public ?string $unitPriceCurr,
        public ?string $totalPriceCurr,
        public string $currency,
        public DemandSheetBucket $bucket,
        public bool $includedInSupplyTotals,
        public bool $includedInMoneyTotals,
        public ?string $clarificationReason = null,
        public array $evidenceRefs = [],
    ) {}

    public function withDocumentTitle(?string $documentTitle): self
    {
        return new self(
            lineKey: $this->lineKey,
            procurementId: $this->procurementId,
            estimateId: $this->estimateId,
            documentId: $this->documentId,
            documentVersionId: $this->documentVersionId,
            documentTitle: $documentTitle,
            estimateNumber: $this->estimateNumber,
            estimateLevel: $this->estimateLevel,
            sourceFormat: $this->sourceFormat,
            clusterKey: $this->clusterKey,
            clusterStatus: $this->clusterStatus,
            canonicalEstimateId: $this->canonicalEstimateId,
            sourceOrigin: $this->sourceOrigin,
            itemId: $this->itemId,
            resourceId: $this->resourceId,
            rowIndex: $this->rowIndex,
            sourcePositionNumber: $this->sourcePositionNumber,
            sectionTitle: $this->sectionTitle,
            workTypeTitle: $this->workTypeTitle,
            code: $this->code,
            name: $this->name,
            demandKind: $this->demandKind,
            demandSubkind: $this->demandSubkind,
            quantity: $this->quantity,
            unitPriceCurr: $this->unitPriceCurr,
            totalPriceCurr: $this->totalPriceCurr,
            currency: $this->currency,
            bucket: $this->bucket,
            includedInSupplyTotals: $this->includedInSupplyTotals,
            includedInMoneyTotals: $this->includedInMoneyTotals,
            clarificationReason: $this->clarificationReason,
            evidenceRefs: $this->evidenceRefs,
        );
    }

    /**
     * @return array{
     *     line_key: string,
     *     procurement_id: int,
     *     estimate_id: int,
     *     document_id: ?int,
     *     document_version_id: ?int,
     *     document_title: ?string,
     *     estimate_number: ?string,
     *     estimate_level: string,
     *     source_format: string,
     *     cluster_key: string,
     *     cluster_status: string,
     *     canonical_estimate_id: ?int,
     *     source_origin: string,
     *     item_id: ?int,
     *     resource_id: ?int,
     *     row_index: ?int,
     *     source_position_number: ?string,
     *     section_title: ?string,
     *     work_type_title: ?string,
     *     code: ?string,
     *     name: string,
     *     demand_kind: string,
     *     demand_subkind: string,
     *     quantity: array<string, mixed>,
     *     unit_price_curr: ?string,
     *     total_price_curr: ?string,
     *     currency: string,
     *     bucket: string,
     *     included_in_supply_totals: bool,
     *     included_in_money_totals: bool,
     *     clarification_reason: ?string,
     *     evidence_refs: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'line_key' => $this->lineKey,
            'procurement_id' => $this->procurementId,
            'estimate_id' => $this->estimateId,
            'document_id' => $this->documentId,
            'document_version_id' => $this->documentVersionId,
            'document_title' => $this->documentTitle,
            'estimate_number' => $this->estimateNumber,
            'estimate_level' => $this->estimateLevel->value,
            'source_format' => $this->sourceFormat->value,
            'cluster_key' => $this->clusterKey,
            'cluster_status' => $this->clusterStatus->value,
            'canonical_estimate_id' => $this->canonicalEstimateId,
            'source_origin' => $this->sourceOrigin,
            'item_id' => $this->itemId,
            'resource_id' => $this->resourceId,
            'row_index' => $this->rowIndex,
            'source_position_number' => $this->sourcePositionNumber,
            'section_title' => $this->sectionTitle,
            'work_type_title' => $this->workTypeTitle,
            'code' => $this->code,
            'name' => $this->name,
            'demand_kind' => $this->demandKind->value,
            'demand_subkind' => $this->demandSubkind->value,
            'quantity' => $this->quantity->toArray(),
            'unit_price_curr' => $this->unitPriceCurr,
            'total_price_curr' => $this->totalPriceCurr,
            'currency' => $this->currency,
            'bucket' => $this->bucket->value,
            'included_in_supply_totals' => $this->includedInSupplyTotals,
            'included_in_money_totals' => $this->includedInMoneyTotals,
            'clarification_reason' => $this->clarificationReason,
            'evidence_refs' => $this->evidenceRefs,
        ];
    }
}
