<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * Собирает live-контекст кросс-документной верификации (Уровень 4: ЛСР ↔ КС-2 ↔ КС-3, ВОР ↔ ЛСР, НМЦК)
 * и допуски `ArithmeticPolicy` из БД для заданной версии документа.
 */
final class VerificationContextBuilder
{
    public function buildForDocumentVersion(
        int $documentVersionId,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        ?EstimateType $currentEstimateType = null,
        ?string $currentPeriodStart = null,
        ?int $currentEstimateId = null,
    ): VerificationContext {
        $lineTol = $arithmetic?->roundingTolerance;
        $coeffTol = $arithmetic?->coefficientTolerance;
        $sectionTol = null;

        try {
            if (! Schema::hasTable('prc_document_versions')
                || ! Schema::hasTable('prc_documents')
                || ! Schema::hasTable('prc_procurements')
                || ! Schema::hasTable('prc_estimates')) {
                return new VerificationContext(
                    overrideLineToleranceRub: $lineTol,
                    overrideCoefficientToleranceRub: $coeffTol,
                    overrideSectionToleranceRub: $sectionTol,
                );
            }

            $scope = LedgerRow::one(
                'SELECT d.id AS document_id, d.procurement_id, p.initial_price::text AS initial_price
                 FROM prc_document_versions v
                 JOIN prc_documents d ON d.id = v.document_id
                 JOIN prc_procurements p ON p.id = d.procurement_id
                 WHERE v.id = ?',
                [$documentVersionId],
            );

            if ($scope === null) {
                return new VerificationContext(
                    overrideLineToleranceRub: $lineTol,
                    overrideCoefficientToleranceRub: $coeffTol,
                    overrideSectionToleranceRub: $sectionTol,
                );
            }

            $procurementId = $scope->int('procurement_id');
            $initialPrice = $scope->nullableString('initial_price');

            /** @var list<stdClass> $rows */
            $rows = DB::select(
                'SELECT e.id, e.document_version_id, e.ordinal, e.total_amount::text AS total_amount,
                        e.estimate_number, e.currency, e.base_year, e.regulatory_base,
                        e.calc_method, e.tax_regime, e.document_date::text AS document_date,
                        e.period_start::text AS period_start, e.period_end::text AS period_end,
                        e.rows_expected, e.passport::text AS passport,
                        r.screening_result::text AS screening_result
                 FROM prc_estimates e
                 JOIN prc_document_versions v ON v.id = e.document_version_id
                 JOIN prc_documents d ON d.id = v.document_id
                 LEFT JOIN prc_analysis_runs r ON r.id = e.analysis_run_id
                 WHERE d.procurement_id = ?
                   AND d.removed_at IS NULL
                   AND d.current_version_id = v.id
                   AND (
                       v.published_analysis_run_id = e.analysis_run_id
                       OR (v.published_analysis_run_id IS NULL AND e.analysis_run_id IS NULL)
                   )
                 ORDER BY COALESCE(e.period_end, e.document_date) ASC NULLS LAST, e.document_version_id ASC, e.ordinal ASC, e.id ASC',
                [$procurementId],
            );

            $procurementEstimates = [];
            $pairedLsr = null;
            $pairedKs2Acts = [];
            $previousKs3 = null;

            foreach ($rows as $row) {
                $estId = $this->intVal($row->id ?? null);
                $passportData = $this->decodeJsonArray($row->passport ?? null);
                $screeningData = $this->decodeJsonArray($row->screening_result ?? null);
                $estType = $this->resolveEstimateType($passportData, $screeningData);

                $procurementEstimates[] = [
                    'estimate_type' => $estType,
                    'total_amount' => $this->nullableStr($row->total_amount ?? null),
                    'is_duplicate' => (bool) ($passportData['is_duplicate'] ?? false),
                    'is_primary' => true,
                ];

                // Skip loading full row trees for the exact same estimate being verified.
                if ($currentEstimateId !== null && $estId === $currentEstimateId) {
                    continue;
                }
                if ($this->intVal($row->document_version_id ?? null) === $documentVersionId && $estType === $currentEstimateType) {
                    continue;
                }

                if ($estType === EstimateType::LocalEstimate && $pairedLsr === null
                    && in_array($currentEstimateType, [null, EstimateType::Act, EstimateType::BillOfQuantities], true)) {
                    $pairedLsr = $this->hydrateEstimate($row, $passportData, $screeningData, $estType);
                } elseif ($estType === EstimateType::Act
                    && in_array($currentEstimateType, [null, EstimateType::SummaryCertificate, EstimateType::Act], true)) {
                    $pairedKs2Acts[] = $this->hydrateEstimate($row, $passportData, $screeningData, $estType);
                } elseif ($estType === EstimateType::SummaryCertificate
                    && in_array($currentEstimateType, [null, EstimateType::SummaryCertificate], true)) {
                    $rowPeriodEnd = $this->nullableStr($row->period_end ?? null) ?? $this->nullableStr($row->document_date ?? null);
                    if ($currentPeriodStart === null || $rowPeriodEnd === null || $rowPeriodEnd <= $currentPeriodStart) {
                        $previousKs3 = $this->hydrateEstimate($row, $passportData, $screeningData, $estType);
                    }
                }
            }

            return new VerificationContext(
                pairedLsr: $pairedLsr,
                pairedKs2Acts: $pairedKs2Acts,
                previousKs3: $previousKs3,
                procurementInitialPrice: $initialPrice,
                procurementEstimates: $procurementEstimates,
                overrideLineToleranceRub: $lineTol,
                overrideCoefficientToleranceRub: $coeffTol,
                overrideSectionToleranceRub: $sectionTol,
            );
        } catch (\Throwable) {
            return new VerificationContext(
                overrideLineToleranceRub: $lineTol,
                overrideCoefficientToleranceRub: $coeffTol,
                overrideSectionToleranceRub: $sectionTol,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $passportData
     * @param  array<string, mixed>  $screeningData
     */
    private function hydrateEstimate(stdClass $row, array $passportData, array $screeningData, ?EstimateType $estType): VerifiableEstimate
    {
        $estimateId = $this->intVal($row->id ?? null);
        $subtype = is_string($passportData['estimate_subtype'] ?? null)
            ? $passportData['estimate_subtype']
            : (is_string($screeningData['estimate_subtype'] ?? null) ? $screeningData['estimate_subtype'] : null);

        $rawCalcMethod = $this->nullableStr($row->calc_method ?? null);
        $rawTaxRegime = $this->nullableStr($row->tax_regime ?? null);
        $rawVatRate = $passportData['vat_rate'] ?? null;

        $passport = new VerifiablePassport(
            estimateType: $estType,
            formVariant: is_string($passportData['form_variant'] ?? null) ? EstimateFormVariant::tryFrom($passportData['form_variant']) : null,
            calcMethod: $rawCalcMethod !== null
                ? CalcMethod::tryFrom($rawCalcMethod)
                : ($subtype !== null ? VerifiableEstimate::calcMethodFromSubtype($subtype) : null),
            taxRegime: $rawTaxRegime !== null ? TaxRegime::tryFrom($rawTaxRegime) : null,
            vatRate: is_string($rawVatRate) || is_int($rawVatRate) || is_float($rawVatRate) ? (string) $rawVatRate : null,
            baseYear: $this->nullableInt($row->base_year ?? null),
            documentDate: $this->nullableStr($row->document_date ?? null),
            periodStart: $this->nullableStr($row->period_start ?? null),
            periodEnd: $this->nullableStr($row->period_end ?? null),
            unitScaleRub: is_int($passportData['unit_scale_rub'] ?? null) ? $passportData['unit_scale_rub'] : 1,
            rowsExpected: $this->nullableInt($row->rows_expected ?? null),
            regulatoryBase: $this->nullableStr($row->regulatory_base ?? null),
        );

        /** @var list<stdClass> $itemRows */
        $itemRows = DB::select(
            'SELECT i.id, i.row_index, i.code, i.name, i.unit,
                    i.quantity::text AS quantity,
                    i.unit_price_base::text AS unit_price_base,
                    i.unit_price_curr::text AS unit_price_curr,
                    i.total_price_base::text AS total_price_base,
                    i.total_price_curr::text AS total_price_curr,
                    i.index_code, i.index_value::text AS index_value,
                    i.source_position_number,
                    i.attributes::text AS attributes,
                    s.title AS section_title
             FROM prc_estimate_items i
             LEFT JOIN prc_estimate_sections s ON s.id = i.section_id
             WHERE i.estimate_id = ?
             ORDER BY i.row_index ASC, i.id ASC',
            [$estimateId],
        );

        /** @var array<int, list<VerifiableResource>> $resourcesByItem */
        $resourcesByItem = [];
        if (Schema::hasTable('prc_estimate_resources')) {
            /** @var list<stdClass> $resourceRows */
            $resourceRows = DB::select(
                'SELECT r.estimate_item_id, r.resource_type, r.code, r.name, r.unit,
                        r.quantity::text AS quantity,
                        r.price_base::text AS price_base,
                        r.price_curr::text AS price_curr,
                        r.index_code,
                        r.index_value::text AS index_value
                 FROM prc_estimate_resources r
                 JOIN prc_estimate_items i ON i.id = r.estimate_item_id
                 WHERE i.estimate_id = ?
                 ORDER BY r.id ASC',
                [$estimateId],
            );
            foreach ($resourceRows as $res) {
                $itemId = $this->intVal($res->estimate_item_id ?? null);
                $resourcesByItem[$itemId][] = new VerifiableResource(
                    resourceType: ResourceType::tryFrom($this->nullableStr($res->resource_type ?? null) ?? '') ?? ResourceType::Other,
                    name: $this->nullableStr($res->name ?? null) ?? '',
                    code: $this->nullableStr($res->code ?? null),
                    unit: $this->nullableStr($res->unit ?? null),
                    quantity: $this->nullableStr($res->quantity ?? null),
                    priceBase: $this->nullableStr($res->price_base ?? null),
                    priceCurr: $this->nullableStr($res->price_curr ?? null),
                    indexCode: $this->nullableStr($res->index_code ?? null),
                    indexValue: $this->nullableStr($res->index_value ?? null),
                );
            }
        }

        $verifiableRows = [];
        foreach ($itemRows as $item) {
            $itemId = $this->intVal($item->id ?? null);
            $attrs = $this->decodeJsonArray($item->attributes ?? null);
            $rawRowType = is_string($attrs['row_type'] ?? null)
                ? $attrs['row_type']
                : ($estType === EstimateType::SummaryCertificate ? RowType::SummaryRow->value : RowType::Item->value);
            $ks3 = is_array($attrs['ks3_amounts'] ?? null) ? $attrs['ks3_amounts'] : null;

            $ks3SinceStart = is_string($attrs['amount_since_start'] ?? null)
                ? $attrs['amount_since_start']
                : (is_string($ks3['since_start'] ?? null) ? $ks3['since_start'] : (is_string($ks3['cum_from_start'] ?? null) ? $ks3['cum_from_start'] : null));
            $ks3SinceYearStart = is_string($attrs['amount_since_year_start'] ?? null)
                ? $attrs['amount_since_year_start']
                : (is_string($ks3['since_year_start'] ?? null) ? $ks3['since_year_start'] : (is_string($ks3['cum_ytd'] ?? null) ? $ks3['cum_ytd'] : null));
            $ks3ReportingPeriod = is_string($attrs['amount_reporting_period'] ?? null)
                ? $attrs['amount_reporting_period']
                : (is_string($ks3['reporting_period'] ?? null) ? $ks3['reporting_period'] : (is_string($ks3['period_curr'] ?? null) ? $ks3['period_curr'] : null));

            $verifiableRows[] = new VerifiableRow(
                rowIndex: $this->intVal($item->row_index ?? null),
                rowType: RowType::tryFrom($rawRowType) ?? RowType::Item,
                name: $this->nullableStr($item->name ?? null) ?? '',
                sourcePositionNumber: $this->nullableStr($item->source_position_number ?? null),
                code: $this->nullableStr($item->code ?? null),
                unit: $this->nullableStr($item->unit ?? null),
                quantity: $this->nullableStr($item->quantity ?? null),
                unitPriceBase: $this->nullableStr($item->unit_price_base ?? null),
                unitPriceCurr: $this->nullableStr($item->unit_price_curr ?? null),
                totalPriceBase: $this->nullableStr($item->total_price_base ?? null),
                totalPriceCurr: $this->nullableStr($item->total_price_curr ?? null),
                indexCode: $this->nullableStr($item->index_code ?? null),
                indexValue: $this->nullableStr($item->index_value ?? null),
                sectionTitle: $this->nullableStr($item->section_title ?? null),
                isDeductible: (bool) ($attrs['is_deductible'] ?? false),
                vorFormula: is_string($attrs['vor_formula'] ?? null) ? $attrs['vor_formula'] : null,
                vorProjectLink: is_string($attrs['vor_project_link'] ?? null) ? $attrs['vor_project_link'] : null,
                equipmentTransportCost: is_string($attrs['equipment_transport_cost'] ?? null) ? $attrs['equipment_transport_cost'] : null,
                equipmentZsrCost: is_string($attrs['equipment_zsr_cost'] ?? null) ? $attrs['equipment_zsr_cost'] : null,
                resources: $resourcesByItem[$itemId] ?? [],
                ks3SinceStart: $ks3SinceStart,
                ks3SinceYearStart: $ks3SinceYearStart,
                ks3ReportingPeriod: $ks3ReportingPeriod,
            );
        }

        /** @var list<stdClass> $totalRows */
        $totalRows = DB::select(
            'SELECT t.id, t.parent_id, t.position, t.label, t.kind, t.amount::text AS amount, t.rate::text AS rate
             FROM prc_estimate_totals t
             WHERE t.estimate_id = ?
             ORDER BY t.position ASC, t.id ASC',
            [$estimateId],
        );

        $verifiableTotals = [];
        foreach ($totalRows as $tot) {
            $totId = $this->intVal($tot->id ?? null);
            $parentId = $this->nullableInt($tot->parent_id ?? null);
            $kindRaw = $this->nullableStr($tot->kind ?? null);

            $verifiableTotals[] = new VerifiableTotal(
                nodeId: 'tot_'.$totId,
                parentId: $parentId !== null ? 'tot_'.$parentId : null,
                label: $this->nullableStr($tot->label ?? null) ?? '',
                value: $this->nullableStr($tot->amount ?? null),
                kind: $kindRaw !== null ? TotalKind::tryFrom($kindRaw) : null,
                rate: $this->nullableStr($tot->rate ?? null),
            );
        }

        $currency = $this->nullableStr($row->currency ?? null);

        return new VerifiableEstimate(
            rows: $verifiableRows,
            totals: $verifiableTotals,
            passport: $passport,
            totalAmount: $this->nullableStr($row->total_amount ?? null),
            ordinal: max(1, $this->intVal($row->ordinal ?? 1)),
            currency: $currency !== null && $currency !== '' ? $currency : 'RUB',
            estimateNumber: $this->nullableStr($row->estimate_number ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $passportData
     * @param  array<string, mixed>  $screeningData
     */
    private function resolveEstimateType(array $passportData, array $screeningData): ?EstimateType
    {
        if (is_string($passportData['estimate_type'] ?? null)) {
            $type = EstimateType::tryFrom($passportData['estimate_type']);
            if ($type !== null) {
                return $type;
            }
        }

        $subtype = is_string($passportData['estimate_subtype'] ?? null)
            ? $passportData['estimate_subtype']
            : (is_string($screeningData['estimate_subtype'] ?? null) ? $screeningData['estimate_subtype'] : null);

        return VerifiableEstimate::estimateTypeFromSubtype($subtype);
    }

    /** @return array<string, mixed> */
    private function decodeJsonArray(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function intVal(mixed $value): int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : 0;
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : null;
    }

    private function nullableStr(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
