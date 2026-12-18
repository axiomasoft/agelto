<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 * @phpstan-import-type AttachedPassport from AttachedEstimateContract
 */
final readonly class NativeLayout
{
    /**
     * @return AttachedRow
     */
    public static function makeHeaderRow(int $rowIndex, RowType $rowType, string $name, string $sourceLocation): array
    {
        return [
            'row_index' => $rowIndex,
            'row_type' => $rowType->value,
            'source_position_number' => null,
            'code' => null,
            'name' => $name,
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => null,
            'total_price_curr' => null,
            'work_type_name' => null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => [],
        ];
    }

    /**
     * @return AttachedPassport
     */
    public static function makePassport(
        EstimateType $estimateType,
        EstimateFormVariant $formVariant,
        ?CalcMethod $calcMethod,
        ?TaxRegime $taxRegime,
        ?string $vatRate,
        ?string $compensationAmount,
        ?int $baseYear,
        ?string $priceLevel,
        ?string $regulatoryBase,
        ?string $objectName,
        ?string $software,
        ?string $laborWorkers,
        ?string $laborMachinists,
        int $rowsExpected,
        ?string $estimateGuid = null,
        ?string $address = null,
        ?string $reference = null,
        ?string $contractNumber = null,
        ?string $documentNumber = null,
    ): array {
        return [
            'estimate_type' => $estimateType->value,
            'reference' => $reference,
            'target' => null,
            'form_variant' => $formVariant->value,
            'calc_method' => $calcMethod?->value,
            'tax_regime' => $taxRegime?->value,
            'vat_rate' => $vatRate,
            'input_vat_compensation_amount' => $compensationAmount,
            'base_year' => $baseYear,
            'price_level' => $priceLevel,
            'regulatory_base' => $regulatoryBase,
            'regulatory_amendments' => null,
            'frsn_date' => null,
            'index_letter' => null,
            'estimate_guid' => $estimateGuid,
            'object_name' => $objectName,
            'address' => $address,
            'software' => $software,
            'document_number' => $documentNumber,
            'document_date' => null,
            'period_start' => null,
            'period_end' => null,
            'contract_number' => $contractNumber,
            'contract_date' => null,
            'labor_hours_workers' => $laborWorkers,
            'labor_hours_machinists' => $laborMachinists,
            'unit_scale_rub' => 1,
            'rows_expected' => $rowsExpected,
        ];
    }
}
