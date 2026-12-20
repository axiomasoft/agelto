<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;

/**
 * Безопасная строка выгрузки ведомости потребности для JSON и XLSX (05.1).
 *
 * Все строковые поля при записи в XLSX пишутся с `DataType::TYPE_STRING`,
 * а `documentTitle` всегда скрывается (`null` / `''`) без `DocumentPermission::View`.
 */
final readonly class DemandExportRow
{
    public function __construct(
        public DemandSheetBucket $bucket,
        public string $lineKey,
        public int $estimateId,
        public ?string $estimateNumber,
        public string $estimateLevel,
        public string $sourceFormat,
        public string $clusterStatus,
        public ?string $documentTitle,
        public ?string $positionNumber,
        public ?string $code,
        public string $name,
        public string $demandKind,
        public string $demandSubkind,
        public string $quantityBasis,
        public ?string $rawQuantity,
        public string $unitRaw,
        public ?string $normalizedQuantity,
        public ?string $canonicalUnitCode,
        public ?string $baseSiUnit,
        public ?string $valueSi,
        public bool $isDeductible,
        public bool $includedInSupplyTotals,
        public ?string $unitPriceCurr,
        public ?string $totalPriceCurr,
        public string $currency,
        public ?string $workTypeTitle,
        public ?string $clarificationReason,
    ) {}

    public static function fromDemandLine(DemandLine $line, bool $allowDocumentTitles): self
    {
        return new self(
            bucket: $line->bucket,
            lineKey: $line->lineKey,
            estimateId: $line->estimateId,
            estimateNumber: $line->estimateNumber,
            estimateLevel: $line->estimateLevel->value,
            sourceFormat: $line->sourceFormat->value,
            clusterStatus: $line->clusterStatus->value,
            documentTitle: $allowDocumentTitles ? $line->documentTitle : null,
            positionNumber: $line->sourcePositionNumber ?? ($line->rowIndex !== null ? (string) $line->rowIndex : null),
            code: $line->code,
            name: $line->name,
            demandKind: $line->demandKind->value,
            demandSubkind: $line->demandSubkind->value,
            quantityBasis: $line->quantity->basis->value,
            rawQuantity: $line->quantity->rawQuantity,
            unitRaw: $line->quantity->unitRaw,
            normalizedQuantity: $line->quantity->valueInCanonicalUnit,
            canonicalUnitCode: $line->quantity->canonicalUnitCode,
            baseSiUnit: $line->quantity->baseSiUnit,
            valueSi: $line->quantity->valueSi,
            isDeductible: $line->quantity->isDeductible,
            includedInSupplyTotals: $line->includedInSupplyTotals,
            unitPriceCurr: $line->unitPriceCurr,
            totalPriceCurr: $line->totalPriceCurr,
            currency: $line->currency,
            workTypeTitle: $line->workTypeTitle,
            clarificationReason: $line->clarificationReason,
        );
    }

    /**
     * @return list<string>
     */
    public function toSpreadsheetCells(): array
    {
        return [
            (string) $this->estimateId,
            $this->estimateNumber ?? '',
            $this->estimateLevel,
            $this->sourceFormat,
            $this->clusterStatus,
            $this->documentTitle ?? '',
            $this->positionNumber ?? '',
            $this->code ?? '',
            $this->name,
            $this->demandKind,
            $this->demandSubkind,
            $this->quantityBasis,
            $this->rawQuantity ?? '',
            $this->unitRaw,
            $this->normalizedQuantity ?? '',
            $this->canonicalUnitCode ?? '',
            $this->baseSiUnit ?? '',
            $this->valueSi ?? '',
            $this->isDeductible ? 'Да' : 'Нет',
            $this->includedInSupplyTotals ? 'Да' : 'Нет',
            $this->unitPriceCurr ?? '',
            $this->totalPriceCurr ?? '',
            $this->currency,
            $this->workTypeTitle ?? '',
            $this->clarificationReason ?? '',
        ];
    }

    /**
     * @return array{
     *     bucket: string,
     *     line_key: string,
     *     estimate_id: int,
     *     estimate_number: ?string,
     *     estimate_level: string,
     *     source_format: string,
     *     cluster_status: string,
     *     document_title: ?string,
     *     position_number: ?string,
     *     code: ?string,
     *     name: string,
     *     demand_kind: string,
     *     demand_subkind: string,
     *     quantity_basis: string,
     *     raw_quantity: ?string,
     *     unit_raw: string,
     *     normalized_quantity: ?string,
     *     canonical_unit_code: ?string,
     *     base_si_unit: ?string,
     *     value_si: ?string,
     *     is_deductible: bool,
     *     included_in_supply_totals: bool,
     *     unit_price_curr: ?string,
     *     total_price_curr: ?string,
     *     currency: string,
     *     work_type_title: ?string,
     *     clarification_reason: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'bucket' => $this->bucket->value,
            'line_key' => $this->lineKey,
            'estimate_id' => $this->estimateId,
            'estimate_number' => $this->estimateNumber,
            'estimate_level' => $this->estimateLevel,
            'source_format' => $this->sourceFormat,
            'cluster_status' => $this->clusterStatus,
            'document_title' => $this->documentTitle,
            'position_number' => $this->positionNumber,
            'code' => $this->code,
            'name' => $this->name,
            'demand_kind' => $this->demandKind,
            'demand_subkind' => $this->demandSubkind,
            'quantity_basis' => $this->quantityBasis,
            'raw_quantity' => $this->rawQuantity,
            'unit_raw' => $this->unitRaw,
            'normalized_quantity' => $this->normalizedQuantity,
            'canonical_unit_code' => $this->canonicalUnitCode,
            'base_si_unit' => $this->baseSiUnit,
            'value_si' => $this->valueSi,
            'is_deductible' => $this->isDeductible,
            'included_in_supply_totals' => $this->includedInSupplyTotals,
            'unit_price_curr' => $this->unitPriceCurr,
            'total_price_curr' => $this->totalPriceCurr,
            'currency' => $this->currency,
            'work_type_title' => $this->workTypeTitle,
            'clarification_reason' => $this->clarificationReason,
        ];
    }
}
