<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Core;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableModifier;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\EstimateTotalsBlock;
use App\Dto\Procurement\Analyzers\Estimate\TotalLine;
use App\Dto\Procurement\Analyzers\Estimate\ValidationReport;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;

/**
 * Адаптер обратной совместимости поверх единого 4-уровневого `EstimateArithmeticVerifier` (04 §5).
 *
 * Сохраняет контракт `validate(int $rowsExpected, array $rows, ?EstimateTotalsBlock $totals): ValidationReport`
 * для `EstimateDiffReport` и legacy-тестов, устраняя баги EV-1:
 * - иерархический стек `[section_acc, subsection_acc]` вместо сброса раздела на каждом подразделе;
 * - приоритетный поиск итогов (не принимает «Итого прямые затраты» за grand total);
 * - безопасный разбор нечисловых строк без выброса `UnexpectedValueException`.
 */
final readonly class EstimateValidator
{
    public function __construct(
        private EstimateArithmeticVerifier $verifier = new EstimateArithmeticVerifier,
    ) {}

    /**
     * @param  list<EstimateRow>  $rows
     */
    public function validate(int $rowsExpected, array $rows, ?EstimateTotalsBlock $totals): ValidationReport
    {
        $verifiableRows = array_map($this->mapRow(...), $rows);
        $verifiableTotals = $totals !== null ? $this->flattenTotals($totals) : [];

        $estimate = new VerifiableEstimate(
            rows: $verifiableRows,
            totals: $verifiableTotals,
            passport: new VerifiablePassport(rowsExpected: $rowsExpected > 0 ? $rowsExpected : null),
        );

        $result = $this->verifier->verify(
            estimate: $estimate,
            context: new VerificationContext(
                checkRequiredFields: true,
                checkRowIndexMonotonicity: true,
                overrideSectionToleranceRub: '0.01',
            ),
        );

        return new ValidationReport(
            status: $result->status,
            anomalousRowIndexes: $result->anomalousRowIndexes,
            rowReasons: $result->rowReasons,
            rowNotes: $result->rowNotes,
            notes: $result->notes,
        );
    }

    private function mapRow(EstimateRow $row): VerifiableRow
    {
        $attrs = $row->attributes;
        $modifiers = [];
        foreach ($attrs->modifiers ?? [] as $modifier) {
            $modifiers[] = new VerifiableModifier(
                value: $modifier->value,
                code: $modifier->code,
                kind: $modifier->kind,
                name: $modifier->name,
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

        return new VerifiableRow(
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
            isDeductible: $attrs->is_deductible ?? false,
            vorFormula: $attrs?->vor_formula,
            vorProjectLink: $attrs?->vor_project_link,
            equipmentTransportCost: $attrs?->equipment_transport_cost,
            equipmentZsrCost: $attrs?->equipment_zsr_cost,
            modifiers: $modifiers,
            resources: $resources,
            ks3SinceStart: $attrs?->amount_since_start,
            ks3SinceYearStart: $attrs?->amount_since_year_start,
            ks3ReportingPeriod: $attrs?->amount_reporting_period,
        );
    }

    /**
     * @return list<VerifiableTotal>
     */
    private function flattenTotals(EstimateTotalsBlock $totals): array
    {
        $nodes = [];
        $seq = 0;

        $walk = static function (array $lines, ?string $parentId) use (&$walk, &$nodes, &$seq): void {
            /** @var TotalLine $line */
            foreach ($lines as $line) {
                $seq++;
                $nodeId = "footer-{$seq}";
                $nodes[] = new VerifiableTotal(
                    nodeId: $nodeId,
                    parentId: $parentId,
                    label: $line->label,
                    value: $line->value,
                    kind: $line->kind,
                    rate: $line->rate,
                    chapterNumber: $line->chapter_number,
                );
                if ($line->children !== []) {
                    $walk($line->children, $nodeId);
                }
            }
        };

        $walk(array_values($totals->footer), null);

        return $nodes;
    }
}
