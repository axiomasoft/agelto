<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Extraction\HybridExcelExtractionOutcome;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;
use App\Services\Procurement\Screening\ComplexityGuard;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class WorkbookEvaluator
{
    public function __construct(
        private ?AttachedEstimateContract $contract = null,
        private SheetEstimateMapper $estimates = new SheetEstimateMapper,
    ) {}

    /**
     * Core deterministic verifier + canonical mapper + `>5%` auto-escalation gate.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $meta
     */
    public function evaluate(
        array $parsed,
        ColumnMapperOutput $mapperOutput,
        array $meta,
        ?string $filename,
    ): HybridExcelExtractionOutcome {
        $triggers = [];
        $column10Inspections = [];
        $swapCorrectedSheets = [];
        $sheetTelemetry = [];

        /** @var array<string, array<string, mixed>> $parsedBySheet */
        $parsedBySheet = [];
        $rawSheets = is_array($parsed['sheets'] ?? null) ? $parsed['sheets'] : [];
        foreach ($rawSheets as $sheetData) {
            if (! is_array($sheetData)) {
                continue;
            }
            $sMap = TrackMetadata::toStringMap($sheetData);
            $sName = is_string($sMap['sheet_name'] ?? null) ? $sMap['sheet_name'] : '';
            if ($sName !== '') {
                $parsedBySheet[mb_strtolower(trim($sName), 'UTF-8')] = $sMap;
            }
            if (is_array($sMap['column10_inspection'] ?? null)) {
                $column10Inspections[$sName] = TrackMetadata::toStringMap($sMap['column10_inspection']);
            }
            if (($sMap['column10_swap_corrected'] ?? false) === true) {
                $swapCorrectedSheets[] = $sName;
            }
        }

        if (($parsed['row_limit_exceeded'] ?? false) === true) {
            $triggers[] = 'row_limit_exceeded';
        }

        $declaredEstimateSheets = $mapperOutput->estimateSheets();
        if ($declaredEstimateSheets === []) {
            $triggers[] = 'no_estimate_sheets_mapped';
        }

        // Reconcile mapper dispositions against EVERY non-empty, non-service sheet in the workbook.
        $omittedEstimateSheets = [];
        $candidateSheets = is_array($parsed['candidate_sheets'] ?? null) ? $parsed['candidate_sheets'] : [];
        foreach ($candidateSheets as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            $candidateName = is_string($candidate['sheet_name'] ?? null) ? $candidate['sheet_name'] : '';
            if ($candidateName === '') {
                continue;
            }
            $mappedCandidate = $mapperOutput->sheetByName($candidateName);
            $isEstimateLike = ($candidate['is_estimate_like'] ?? false) === true;
            if ($mappedCandidate === null || ($isEstimateLike && ! $mappedCandidate->is_estimate_sheet)) {
                $omittedEstimateSheets[] = $candidateName;
            }
        }
        if ($omittedEstimateSheets !== []) {
            $triggers[] = 'omitted_estimate_sheet';
        }

        $totalEvaluatedRows = 0;
        $totalUnparsedRows = 0;
        $totalArithmeticAnomalies = 0;
        $totalItemsExtracted = 0;

        /** @var list<AttachedEstimate> $estimates */
        $estimates = [];
        /** @var array<string, string> $resourceSourceLocations */
        $resourceSourceLocations = [];
        /** @var list<array<string, mixed>> $allRowDiagnostics */
        $allRowDiagnostics = [];
        /** @var list<string> $anomalousRowLocations */
        $anomalousRowLocations = [];
        $ordinal = 0;
        $localSheets = [];

        foreach ($declaredEstimateSheets as $mappedSheet) {
            $key = mb_strtolower(trim($mappedSheet->sheet_name), 'UTF-8');
            $sheetData = $parsedBySheet[$key] ?? null;

            $sheet = SheetAssessment::evaluate($mappedSheet, $sheetData);
            array_push($triggers, ...$sheet->triggers);
            $sheetTelemetry[$mappedSheet->sheet_name] = $sheet->telemetry;
            if ($sheet->data === null || $sheet->tax === null) {
                continue;
            }

            $totalEvaluatedRows += $sheet->itemCount + $sheet->unparsedCount;
            $totalUnparsedRows += $sheet->unparsedCount;
            $totalArithmeticAnomalies += $sheet->anomalyCount;
            $totalItemsExtracted += $sheet->itemCount;

            foreach ($sheet->diagnostics as $diag) {
                if (is_array($diag)) {
                    $allRowDiagnostics[] = $diag;
                    if (is_string($diag['source_location'] ?? null) && $diag['source_location'] !== '') {
                        $anomalousRowLocations[] = $diag['source_location'];
                    }
                }
            }

            if ($triggers !== [] && ! $sheet->canReuse) {
                continue;
            }
            [$estimate, $locations] = $this->estimates->map(
                ordinal: ++$ordinal,
                mappedSheet: $mappedSheet,
                sheetData: $sheet->data,
                taxCheck: $sheet->tax,
                meta: $meta,
                filename: $filename,
            );
            $resourceSourceLocations += $locations;
            if ($triggers === []) {
                $estimates[] = $estimate;
            }
            if ($sheet->canReuse) {
                $localSheets[] = $sheet->reusableRows($estimate);
            }
        }

        $aggregateProblems = $totalUnparsedRows + $totalArithmeticAnomalies;
        $aggregateErrorRate = $totalEvaluatedRows > 0
            ? bcdiv((string) $aggregateProblems, (string) $totalEvaluatedRows, 6)
            : '1.000000';

        if ($totalEvaluatedRows > 0 && bccomp($aggregateErrorRate, SheetAssessment::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
            $triggers[] = 'aggregate_error_ratio_exceeded';
        }

        if ($estimates === [] && $triggers === []) {
            $triggers[] = 'no_estimates_extracted';
        }

        $telemetry = [
            'track' => ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
            'sheets_declared' => count($declaredEstimateSheets),
            'sheets_extracted' => count($estimates),
            'omitted_estimate_sheets' => $omittedEstimateSheets,
            'rows_extracted' => $totalItemsExtracted,
            'unparsed_rows' => $totalUnparsedRows,
            'arithmetic_anomalies' => $totalArithmeticAnomalies,
            'total_evaluated_rows' => $totalEvaluatedRows,
            'error_rate' => $aggregateErrorRate,
            'threshold' => SheetAssessment::ESCALATION_ERROR_THRESHOLD,
            'column10_swap_corrected_sheets' => $swapCorrectedSheets,
            'filtered_service_sheets' => is_array($parsed['filtered_service_sheets'] ?? null) ? $parsed['filtered_service_sheets'] : [],
            'hidden_structured_sheets' => is_array($parsed['hidden_structured_sheets'] ?? null) ? $parsed['hidden_structured_sheets'] : [],
            'row_diagnostics' => $allRowDiagnostics,
            'sheets' => $sheetTelemetry,
        ];

        if ($triggers !== []) {
            $uniqueTriggers = array_values(array_unique($triggers));

            return HybridExcelExtractionOutcome::escalated(
                triggers: $uniqueTriggers,
                localSheets: $localSheets,
                telemetry: $telemetry,
                column10Inspections: $column10Inspections,
            );
        }

        /** @var non-empty-list<AttachedEstimate> $estimates */
        $payload = ['estimates' => $estimates];

        try {
            $contract = $this->contract ?? new AttachedEstimateContract;
            $validated = $contract->validateLocalPayload(
                payload: AttachedEstimateContract::withSourceRowCounts($payload, $meta),
                schema: AttachedEstimateContract::schema(),
                arithmetic: new ExtractionArithmeticPolicy(roundingTolerance: '0.05', coefficientTolerance: '0.05'),
                anomalousRowLocations: array_values(array_unique($anomalousRowLocations)),
            );
        } catch (\Throwable $failure) {
            $telemetry['contract_error'] = $failure->getMessage();

            return HybridExcelExtractionOutcome::escalated(
                triggers: ['canonical_contract_failed'],
                localSheets: $localSheets,
                telemetry: $telemetry,
                column10Inspections: $column10Inspections,
            );
        }

        return HybridExcelExtractionOutcome::succeeded(
            attachedResult: $validated,
            telemetry: $telemetry,
            column10Inspections: $column10Inspections,
            resourceSourceLocations: $resourceSourceLocations,
        );
    }
}
