<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * Единая каноническая модель сметы для 4-уровневого верификатора (`EstimateArithmeticVerifier`).
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class VerifiableEstimate
{
    /**
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerifiableTotal>  $totals
     */
    public function __construct(
        public array $rows,
        public array $totals = [],
        public VerifiablePassport $passport = new VerifiablePassport,
        public ?string $totalAmount = null,
        public int $ordinal = 1,
        public string $currency = 'RUB',
        public ?string $estimateNumber = null,
    ) {}

    /**
     * Строит `VerifiableEstimate` из канонического массива `AttachedEstimate` v2 (Трек 1 / 2a / 3).
     *
     * @param  AttachedEstimate  $estimate
     */
    public static function fromAttached(array $estimate, ?string $analysisTrack = null): self
    {
        $rawPassport = $estimate['passport'] ?? null;
        $passport = new VerifiablePassport(
            estimateType: is_string($rawPassport['estimate_type'] ?? null) ? EstimateType::tryFrom($rawPassport['estimate_type']) : null,
            formVariant: is_string($rawPassport['form_variant'] ?? null) ? EstimateFormVariant::tryFrom($rawPassport['form_variant']) : null,
            calcMethod: is_string($rawPassport['calc_method'] ?? null) ? CalcMethod::tryFrom($rawPassport['calc_method']) : null,
            taxRegime: is_string($rawPassport['tax_regime'] ?? null) ? TaxRegime::tryFrom($rawPassport['tax_regime']) : null,
            vatRate: $rawPassport['vat_rate'] ?? null,
            inputVatCompensationAmount: $rawPassport['input_vat_compensation_amount'] ?? null,
            baseYear: is_int($rawPassport['base_year'] ?? null) ? $rawPassport['base_year'] : null,
            frsnDate: $rawPassport['frsn_date'] ?? null,
            documentDate: $rawPassport['document_date'] ?? null,
            periodStart: $rawPassport['period_start'] ?? null,
            periodEnd: $rawPassport['period_end'] ?? null,
            unitScaleRub: is_int($rawPassport['unit_scale_rub'] ?? null) ? $rawPassport['unit_scale_rub'] : 1,
            rowsExpected: is_int($rawPassport['rows_expected'] ?? null) ? $rawPassport['rows_expected'] : null,
            regulatoryBase: $rawPassport['regulatory_base'] ?? null,
            analysisTrack: $analysisTrack,
        );

        $rows = [];
        foreach ($estimate['rows'] as $row) {
            $rowType = RowType::tryFrom($row['row_type']) ?? RowType::Item;
            $modifiers = [];
            foreach ($row['modifiers'] ?? [] as $modifier) {
                $modifiers[] = new VerifiableModifier(
                    value: $modifier['value'],
                    code: $modifier['code'],
                    kind: $modifier['kind'] !== null ? ModifierKind::tryFrom($modifier['kind']) : null,
                    name: $modifier['code'] ?? $modifier['value'],
                );
            }

            $resources = [];
            foreach ($row['resources'] ?? [] as $resource) {
                $resources[] = new VerifiableResource(
                    resourceType: ResourceType::tryFrom($resource['resource_type']) ?? ResourceType::Other,
                    name: $resource['name'],
                    code: $resource['code'] ?? null,
                    unit: $resource['unit'] ?? null,
                    quantity: $resource['quantity'] ?? null,
                    priceBase: $resource['price_base'] ?? null,
                    priceCurr: $resource['price_curr'] ?? null,
                    indexCode: $resource['index_code'] ?? null,
                    indexValue: $resource['index_value'] ?? null,
                    isDeductible: (bool) ($resource['is_deductible'] ?? false),
                    transportCost: $resource['transport_cost'] ?? null,
                    zsrCost: $resource['zsr_cost'] ?? null,
                );
            }

            $equipment = $row['equipment_costs'] ?? null;
            $ks3 = $row['ks3_amounts'] ?? null;
            $vorFormula = $row['vor_formula'] ?? ($row['quantity_formula'] ?? null);
            $page = self::extractPageFromLocation($row['source_location']);

            $rows[] = new VerifiableRow(
                rowIndex: (int) $row['row_index'],
                rowType: $rowType,
                name: $row['name'],
                sourcePositionNumber: $row['source_position_number'] ?? null,
                code: $row['code'] ?? null,
                unit: $row['unit'] ?? null,
                quantity: $row['quantity'] ?? null,
                unitPriceBase: $row['unit_price_base'] ?? null,
                unitPriceCurr: $row['unit_price_curr'] ?? null,
                totalPriceBase: $row['total_price_base'] ?? null,
                totalPriceCurr: $row['total_price_curr'] ?? null,
                indexCode: $row['index_code'] ?? null,
                indexValue: $row['index_value'] ?? null,
                workTypeName: $row['work_type_name'] ?? null,
                sourceLocation: $row['source_location'],
                pageNumber: $page,
                isDeductible: (bool) ($row['is_deductible'] ?? false),
                vorFormula: $vorFormula,
                vorProjectLink: $row['vor_project_link'] ?? null,
                equipmentTransportCost: $equipment['transport_cost'] ?? null,
                equipmentZsrCost: $equipment['zsr_cost'] ?? null,
                modifiers: $modifiers,
                resources: $resources,
                fotCurr: is_string($row['fot_curr'] ?? null) ? $row['fot_curr'] : null,
                nrRateBase: is_string($row['nr_rate_base'] ?? null) ? $row['nr_rate_base'] : null,
                nrCoeff: is_string($row['nr_coeff'] ?? null) ? $row['nr_coeff'] : null,
                nrRateApplied: is_string($row['nr_rate_applied'] ?? null) ? $row['nr_rate_applied'] : null,
                nrAmount: is_string($row['nr_amount'] ?? null) ? $row['nr_amount'] : null,
                nrTableItem: is_int($row['nr_table_item'] ?? null) ? $row['nr_table_item'] : null,
                spRateBase: is_string($row['sp_rate_base'] ?? null) ? $row['sp_rate_base'] : null,
                spCoeff: is_string($row['sp_coeff'] ?? null) ? $row['sp_coeff'] : null,
                spRateApplied: is_string($row['sp_rate_applied'] ?? null) ? $row['sp_rate_applied'] : null,
                spAmount: is_string($row['sp_amount'] ?? null) ? $row['sp_amount'] : null,
                ks3SinceStart: $ks3['since_start'] ?? null,
                ks3SinceYearStart: $ks3['since_year_start'] ?? null,
                ks3ReportingPeriod: $ks3['reporting_period'] ?? null,
                modelQuality: $row['quality'] ?? null,
            );
        }

        $totals = [];
        foreach ($estimate['totals'] as $node) {
            $rawKind = $node['kind'] ?? null;
            $totals[] = new VerifiableTotal(
                nodeId: $node['node_id'],
                parentId: $node['parent_id'],
                label: $node['label'],
                value: $node['value'],
                kind: is_string($rawKind) ? TotalKind::tryFrom($rawKind) : null,
                rate: $node['rate'] ?? null,
                chapterNumber: is_int($node['chapter_number'] ?? null) ? $node['chapter_number'] : null,
                sourceLocation: $node['source_location'],
            );
        }

        return new self(
            rows: $rows,
            totals: $totals,
            passport: $passport,
            totalAmount: $estimate['total_amount'] ?? null,
            ordinal: (int) $estimate['ordinal'],
            currency: $estimate['currency'],
            estimateNumber: $estimate['estimate_number'] ?? null,
        );
    }

    /**
     * Строит `VerifiableEstimate` из сшитой сметы (`ChunkStitcher` -> `StitchedEstimate`).
     *
     * @param  array<string, mixed>|null  $passportOverrides
     */
    public static function fromStitched(
        StitchedEstimate $estimate,
        ?array $passportOverrides = null,
        ?string $totalAmount = null,
        ?string $analysisTrack = null,
    ): self {
        $rawPassport = array_merge($estimate->passport ?? [], $passportOverrides ?? []);

        return self::fromAnchored(
            anchoredRows: $estimate->rows,
            totalNodes: $estimate->totals,
            passportInput: $rawPassport,
            totalAmount: $totalAmount,
            ordinal: $estimate->plan->estimateOrdinal,
            currency: $estimate->plan->run->recipe->currency,
            estimateNumber: $estimate->estimateNumber,
            rowsExpectedFallback: $estimate->plan->required instanceof RowRange
                ? $estimate->plan->required->end - $estimate->plan->required->start
                : null,
            analysisTrack: $analysisTrack,
        );
    }

    /**
     * @param  list<AnchoredEstimateRow>  $anchoredRows
     * @param  list<FlatTotalNode>  $totalNodes
     * @param  array<string, mixed>  $passportInput
     */
    public static function fromAnchored(
        array $anchoredRows,
        array $totalNodes,
        array $passportInput = [],
        ?string $totalAmount = null,
        int $ordinal = 1,
        string $currency = 'RUB',
        ?string $estimateNumber = null,
        ?int $rowsExpectedFallback = null,
        ?string $analysisTrack = null,
    ): self {
        $estimateType = is_string($passportInput['estimate_type'] ?? null)
            ? EstimateType::tryFrom($passportInput['estimate_type'])
            : self::estimateTypeFromSubtype(is_string($passportInput['estimate_subtype'] ?? null) ? $passportInput['estimate_subtype'] : null);

        $rawUnitScale = $passportInput['unit_scale_rub'] ?? 1;
        $unitScale = is_int($rawUnitScale) && in_array($rawUnitScale, [1, 1000], true) ? $rawUnitScale : 1;

        $passport = new VerifiablePassport(
            estimateType: $estimateType,
            formVariant: is_string($passportInput['form_variant'] ?? null) ? EstimateFormVariant::tryFrom($passportInput['form_variant']) : null,
            calcMethod: is_string($passportInput['calc_method'] ?? null) ? CalcMethod::tryFrom($passportInput['calc_method']) : null,
            taxRegime: is_string($passportInput['tax_regime'] ?? null) ? TaxRegime::tryFrom($passportInput['tax_regime']) : null,
            vatRate: is_string($passportInput['vat_rate'] ?? null) ? $passportInput['vat_rate'] : null,
            inputVatCompensationAmount: is_string($passportInput['input_vat_compensation_amount'] ?? null) ? $passportInput['input_vat_compensation_amount'] : null,
            baseYear: is_int($passportInput['base_year'] ?? null) ? $passportInput['base_year'] : null,
            frsnDate: is_string($passportInput['frsn_date'] ?? null) ? $passportInput['frsn_date'] : null,
            documentDate: is_string($passportInput['document_date'] ?? null) ? $passportInput['document_date'] : null,
            periodStart: is_string($passportInput['period_start'] ?? null) ? $passportInput['period_start'] : null,
            periodEnd: is_string($passportInput['period_end'] ?? null) ? $passportInput['period_end'] : null,
            unitScaleRub: $unitScale,
            rowsExpected: is_int($passportInput['rows_expected'] ?? null) ? $passportInput['rows_expected'] : $rowsExpectedFallback,
            regulatoryBase: is_string($passportInput['regulatory_base'] ?? null) ? $passportInput['regulatory_base'] : null,
            analysisTrack: $analysisTrack,
        );

        $rows = [];
        foreach ($anchoredRows as $anchored) {
            $row = $anchored->row;
            $attrs = $row->attributes;

            $modifiers = [];
            foreach ($attrs->modifiers ?? [] as $modifier) {
                $modifiers[] = new VerifiableModifier(
                    value: $modifier->value,
                    code: $modifier->code,
                    kind: $modifier->kind,
                    name: $modifier->name ?? $modifier->code ?? $modifier->value,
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

            $rows[] = new VerifiableRow(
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
                sourceLocation: $anchored->source_anchor,
                pageNumber: $anchored->page_index + 1,
                isDeductible: $attrs->is_deductible ?? false,
                vorFormula: $attrs?->vor_formula,
                vorProjectLink: $attrs?->vor_project_link,
                equipmentTransportCost: $attrs?->equipment_transport_cost,
                equipmentZsrCost: $attrs?->equipment_zsr_cost,
                modifiers: $modifiers,
                resources: $resources,
                fotCurr: $anchored->fot_curr,
                nrRateBase: $anchored->nr_rate_base,
                nrCoeff: $anchored->nr_coeff,
                nrRateApplied: $anchored->nr_rate_applied,
                nrAmount: $anchored->nr_amount,
                nrTableItem: $anchored->nr_table_item,
                spRateBase: $anchored->sp_rate_base,
                spCoeff: $anchored->sp_coeff,
                spRateApplied: $anchored->sp_rate_applied,
                spAmount: $anchored->sp_amount,
                ks3SinceStart: $attrs?->amount_since_start,
                ks3SinceYearStart: $attrs?->amount_since_year_start,
                ks3ReportingPeriod: $attrs?->amount_reporting_period,
                modelQuality: $row->quality !== null ? [
                    'reason' => $row->quality->reason->value,
                    'fields' => array_values($row->quality->fields),
                ] : null,
            );
        }

        $totals = [];
        foreach ($totalNodes as $node) {
            $totals[] = new VerifiableTotal(
                nodeId: $node->node_id,
                parentId: $node->parent_id,
                label: $node->label,
                value: $node->value,
                kind: $node->kind,
                rate: $node->rate,
                chapterNumber: $node->chapter_number,
                sourceLocation: $node->source_anchor,
            );
        }

        $resolvedTotal = $totalAmount ?? (is_string($passportInput['total_amount'] ?? null) ? $passportInput['total_amount'] : null);

        return new self(
            rows: $rows,
            totals: $totals,
            passport: $passport,
            totalAmount: $resolvedTotal,
            ordinal: $ordinal,
            currency: $currency,
            estimateNumber: $estimateNumber ?? (is_string($passportInput['estimate_number'] ?? null) ? $passportInput['estimate_number'] : null),
        );
    }

    public static function estimateTypeFromSubtype(?string $subtype): ?EstimateType
    {
        return match ($subtype) {
            'lsr_bim', 'lsr_rim', 'lsr_resource' => EstimateType::LocalEstimate,
            'ks2' => EstimateType::Act,
            'ks3' => EstimateType::SummaryCertificate,
            'vor' => EstimateType::BillOfQuantities,
            'market_analysis' => EstimateType::MarketAnalysis,
            'os_ssrss' => EstimateType::ObjectEstimate,
            'commercial' => EstimateType::CommercialProposal,
            default => null,
        };
    }

    public static function calcMethodFromSubtype(?string $subtype): ?CalcMethod
    {
        return match ($subtype) {
            'lsr_bim' => CalcMethod::BaseIndex,
            'lsr_rim' => CalcMethod::ResourceIndex,
            'lsr_resource' => CalcMethod::Resource,
            default => null,
        };
    }

    private static function extractPageFromLocation(string $location): ?int
    {
        if (preg_match('/(?:page|стр|p)[:.\s]*(\d+)/iu', $location, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
