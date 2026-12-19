<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowType;

/**
 * Строка сметы / акта КС-2 / справки КС-3 / ВОР для 4-уровневой верификации.
 */
final readonly class VerifiableRow
{
    /**
     * @param  list<VerifiableModifier>  $modifiers
     * @param  list<VerifiableResource>  $resources
     * @param  array{reason: string, fields: list<string>}|null  $modelQuality
     */
    public function __construct(
        public int $rowIndex,
        public RowType $rowType,
        public string $name,
        public ?string $sourcePositionNumber = null,
        public ?string $code = null,
        public ?string $unit = null,
        public ?string $quantity = null,
        public ?string $unitPriceBase = null,
        public ?string $unitPriceCurr = null,
        public ?string $totalPriceBase = null,
        public ?string $totalPriceCurr = null,
        public ?string $indexCode = null,
        public ?string $indexValue = null,
        public ?string $sectionTitle = null,
        public ?string $workTypeName = null,
        public ?string $sourceLocation = null,
        public ?int $pageNumber = null,
        public bool $isDeductible = false,
        public ?string $vorFormula = null,
        public ?string $vorProjectLink = null,
        public ?string $equipmentTransportCost = null,
        public ?string $equipmentZsrCost = null,
        public array $modifiers = [],
        public array $resources = [],
        public ?string $ozpBase = null,
        public ?string $ozpCurr = null,
        public ?string $emBase = null,
        public ?string $emCurr = null,
        public ?string $zpmBase = null,
        public ?string $zpmCurr = null,
        public ?string $matBase = null,
        public ?string $matCurr = null,
        public ?string $directCostsCurr = null,
        public ?string $fotCurr = null,
        public ?string $nrRateBase = null,
        public ?string $nrCoeff = null,
        public ?string $nrRateApplied = null,
        public ?string $nrAmount = null,
        public ?int $nrTableItem = null,
        public ?string $spRateBase = null,
        public ?string $spCoeff = null,
        public ?string $spRateApplied = null,
        public ?string $spAmount = null,
        public ?string $nrSpBaseOverride = null,
        public ?string $loadPercent = null,
        public ?string $idlePercent = null,
        public ?string $haulDistanceKm = null,
        public ?bool $isUnaccountedMaterial = null,
        public ?bool $isEquipment = null,
        public ?bool $isTransportOrPrr = null,
        public ?bool $isRestoration = null,
        public ?bool $isPnr = null,
        public ?bool $isSubtotalSubsection = null,
        public ?string $ks3SinceStart = null,
        public ?string $ks3SinceYearStart = null,
        public ?string $ks3ReportingPeriod = null,
        public ?string $estimatePositionNo = null,
        public ?array $modelQuality = null,
    ) {}

    public static function fromEstimateRow(EstimateRow $row): self
    {
        return self::build($row, null);
    }

    public static function fromAnchoredRow(AnchoredEstimateRow $anchored): self
    {
        return self::build($anchored->row, $anchored);
    }

    private static function build(EstimateRow $row, ?AnchoredEstimateRow $anchored): self
    {
        $attrs = $row->attributes;

        $modifiers = [];
        foreach ($attrs->modifiers ?? [] as $modifier) {
            $modifiers[] = new VerifiableModifier(
                value: $modifier->value,
                code: $modifier->code,
                kind: $modifier->kind,
                name: $anchored === null ? $modifier->name : ($modifier->name ?? $modifier->code ?? $modifier->value),
            );
        }

        $resources = [];
        foreach ($row->resources as $resource) {
            $resources[] = new VerifiableResource(
                resourceType: $resource->resource_type,
                name: $resource->name,
                code: $resource->code,
                unit: $resource->unit,
                quantity: $resource->quantity,
                priceBase: $resource->price_base,
                priceCurr: $resource->price_curr,
                indexCode: $resource->index_code,
                indexValue: $resource->index_value,
                isDeductible: $resource->is_deductible,
                transportCost: $resource->transport_cost,
                zsrCost: $resource->zsr_cost,
            );
        }

        return new self(
            rowIndex: $row->row_index,
            rowType: $row->row_type,
            name: $row->name,
            sourcePositionNumber: $row->source_position_number,
            code: $row->code,
            unit: $row->unit,
            quantity: $row->quantity,
            unitPriceBase: $row->unit_price_base,
            unitPriceCurr: $row->unit_price_curr,
            totalPriceBase: $row->total_price_base,
            totalPriceCurr: $row->total_price_curr,
            indexCode: $row->index_code,
            indexValue: $row->index_value,
            sectionTitle: $row->section_title,
            workTypeName: $row->work_type_name,
            sourceLocation: $anchored?->source_anchor,
            pageNumber: $anchored === null ? null : $anchored->page_index + 1,
            isDeductible: $attrs->is_deductible ?? false,
            vorFormula: $attrs?->vor_formula,
            vorProjectLink: $attrs?->vor_project_link,
            equipmentTransportCost: $attrs?->equipment_transport_cost,
            equipmentZsrCost: $attrs?->equipment_zsr_cost,
            modifiers: $modifiers,
            resources: $resources,
            fotCurr: $anchored?->fot_curr,
            nrRateBase: $anchored?->nr_rate_base,
            nrCoeff: $anchored?->nr_coeff,
            nrRateApplied: $anchored?->nr_rate_applied,
            nrAmount: $anchored?->nr_amount,
            nrTableItem: $anchored?->nr_table_item,
            spRateBase: $anchored?->sp_rate_base,
            spCoeff: $anchored?->sp_coeff,
            spRateApplied: $anchored?->sp_rate_applied,
            spAmount: $anchored?->sp_amount,
            ks3SinceStart: $attrs?->amount_since_start,
            ks3SinceYearStart: $attrs?->amount_since_year_start,
            ks3ReportingPeriod: $attrs?->amount_reporting_period,
            modelQuality: $anchored !== null && $row->quality !== null ? [
                'reason' => $row->quality->reason->value,
                'fields' => array_values($row->quality->fields),
            ] : null,
        );
    }
}
