<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class SheetAssessment
{
    public const string ESCALATION_ERROR_THRESHOLD = '0.050000';

    /**
     * @param  array<string,mixed>|null  $data
     * @param  list<string>  $triggers
     * @param  array<string,mixed>  $telemetry
     * @param  array<array-key,mixed>  $diagnostics
     * @param  array<array-key,mixed>  $anomalousRanges
     */
    private function __construct(
        public ?array $data,
        public array $triggers,
        public array $telemetry,
        public ?SheetTaxResult $tax = null,
        public bool $canReuse = false,
        public int $itemCount = 0,
        public int $unparsedCount = 0,
        public int $anomalyCount = 0,
        public array $diagnostics = [],
        private array $anomalousRanges = [],
        private ?int $cut = null,
    ) {}

    /** @param array<string,mixed>|null $sheetData */
    public static function evaluate(ColumnMapperSheet $mappedSheet, ?array $sheetData): self
    {
        $triggers = [];
        $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;
        $isKs3 = $estimateType === EstimateType::SummaryCertificate
            || $mappedSheet->form_variant === EstimateFormVariant::Ks3Okud0322001;

        // Critical columns check per form variant (costed estimates require quantity & line total)
        $missingCritical = ! self::hasRequiredColumnsForSheet($mappedSheet, $estimateType, $isKs3);

        if ($missingCritical) {
            $triggers[] = 'missing_critical_columns';
        }

        if ($sheetData === null) {
            $triggers[] = 'zero_rows_extracted';
            $telemetry = [
                'rows_extracted' => 0,
                'unparsed_rows' => 0,
                'arithmetic_anomalies' => 0,
                'error_rate' => '1.000000',
            ];

            return new self(null, $triggers, $telemetry);
        }

        if (($sheetData['column10_ambiguous'] ?? false) === true) {
            $triggers[] = 'column10_unresolved_conflict';
        }

        if (($sheetData['row_limit_exceeded'] ?? false) === true) {
            $triggers[] = 'row_limit_exceeded';
        }

        // Validate usable item names BEFORE counting rows or summing item money so an
        // unnamed row can never contribute money and then get dropped during canonical build.
        $rawItems = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
        $partitioned = self::partitionEmittableItems($rawItems);
        $items = $partitioned['emittable'];
        $droppedUnnamedWithValues = $partitioned['dropped_with_values'];
        $sheetData['items'] = $items;

        $itemCount = count($items);
        $unparsedCount = (is_int($sheetData['unparsed_rows'] ?? null) ? $sheetData['unparsed_rows'] : 0) + $droppedUnnamedWithValues;
        $anomalousRanges = is_array($sheetData['anomalous_ranges'] ?? null) ? $sheetData['anomalous_ranges'] : [];
        $anomalyCount = count($anomalousRanges);
        $sheetDiagnostics = is_array($sheetData['row_diagnostics'] ?? null) ? $sheetData['row_diagnostics'] : [];

        $evaluated = $itemCount + $unparsedCount;
        $problems = $unparsedCount + $anomalyCount;

        $sheetErrorRate = $evaluated > 0
            ? bcdiv((string) $problems, (string) $evaluated, 6)
            : '1.000000';
        $unparsedRate = $evaluated > 0
            ? bcdiv((string) $unparsedCount, (string) $evaluated, 6)
            : '0.000000';

        $layoutShiftDetected = ($sheetData['layout_shift_detected'] ?? false) === true;
        $layoutShiftRows = [];
        if (is_array($sheetData['layout_shift_rows'] ?? null)) {
            foreach ($sheetData['layout_shift_rows'] as $shiftRow) {
                if (is_int($shiftRow)) {
                    $layoutShiftRows[] = $shiftRow;
                }
            }
        }

        $telemetry = [
            'rows_extracted' => $itemCount,
            'unparsed_rows' => $unparsedCount,
            'unnamed_items_dropped' => $droppedUnnamedWithValues,
            'arithmetic_anomalies' => $anomalyCount,
            'total_evaluated_rows' => $evaluated,
            'error_rate' => $sheetErrorRate,
            'column10_swap_corrected' => ($sheetData['column10_swap_corrected'] ?? false) === true,
            'column10_ambiguous' => ($sheetData['column10_ambiguous'] ?? false) === true,
            'layout_shift_detected' => $layoutShiftDetected,
            'layout_shift_rows' => $layoutShiftRows,
            'row_diagnostics' => $sheetDiagnostics,
        ];

        if ($layoutShiftDetected) {
            $triggers[] = 'mid_sheet_layout_shift';
        }

        if ($itemCount === 0) {
            $triggers[] = 'zero_rows_extracted';
        }

        // Strictly > 5% error rate triggers escalation (5.00% passes, 5.01% escalates)
        if ($evaluated > 0 && bccomp($sheetErrorRate, self::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
            if (bccomp($unparsedRate, self::ESCALATION_ERROR_THRESHOLD, 6) === 1) {
                $triggers[] = 'unparsed_row_ratio_exceeded';
            }
            if ($anomalyCount > 0) {
                $triggers[] = 'arithmetic_error_ratio_exceeded';
            }
            if ($unparsedCount === 0 && $anomalyCount === 0) {
                $triggers[] = 'error_ratio_exceeded';
            }
        }

        // Totals & 425-FZ 5-regime tax verification
        $totalsCheck = (new SheetTotalsVerifier)->verify($sheetData, $mappedSheet);
        if (! $totalsCheck->valid()) {
            $triggers[] = 'totals_verification_failed';
            $telemetry['totals_error'] = $totalsCheck->reason;
            if ($totalsCheck->errorLocation !== null) {
                $telemetry['totals_error_location'] = $totalsCheck->errorLocation;
            }
        }

        // Ошибка другого листа не отменяет этот разбор. После смены
        // нумерации граф прежний маппинг доказан только до новой шапки.
        $cut = $layoutShiftRows === [] ? null : min($layoutShiftRows);
        $clean = ! $missingCritical && ! $isKs3 && $itemCount > 0
            && ! ($sheetData['column10_ambiguous'] ?? false) && ! ($sheetData['row_limit_exceeded'] ?? false);
        $canReuse = $clean && ($totalsCheck->valid() || $cut !== null);

        return new self(
            $sheetData, $triggers, $telemetry, $totalsCheck, $canReuse,
            $itemCount, $unparsedCount, $anomalyCount, $sheetDiagnostics, $anomalousRanges, $cut,
        );
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @return AttachedEstimate
     */
    public function reusableRows(array $estimate): array
    {
        $cut = $this->cut;
        // У нераспознанной позиции нет строки в items. Её отсутствие
        // в локальном индексе оставляет соответствующий ID в pending.
        $bad = array_fill_keys(array_filter($this->anomalousRanges, 'is_int'), true);
        foreach ($this->diagnostics as $diag) {
            if (is_array($diag) && is_int($diag['row'] ?? null)) {
                $bad[$diag['row']] = true;
            }
        }
        $estimate['rows'] = array_values(array_filter($estimate['rows'], static function (array $row) use ($cut, $bad): bool {
            if (! preg_match('/row:(\d+)$/D', $row['source_location'], $match)) {
                return false;
            }
            $index = (int) $match[1];

            return ($cut === null || $index < $cut) && ! isset($bad[$index]);
        }));
        if ($cut !== null) {
            $estimate['totals'] = [];
        }

        return $estimate;
    }

    /**
     * Filters parsed item rows to ONLY those with usable non-empty names BEFORE counting
     * rows or summing item money so an unnamed row can never contribute money and then get
     * dropped during canonical construction.
     *
     * @param  array<array-key, mixed>  $rawItems
     * @return array{emittable: list<array<string, mixed>>, dropped_with_values: int}
     */
    private static function partitionEmittableItems(array $rawItems): array
    {
        $emittable = [];
        $droppedWithValues = 0;

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $itemMap = TrackMetadata::toStringMap($item);
            $name = trim(is_string($itemMap['name'] ?? null) ? $itemMap['name'] : '');
            if ($name !== '') {
                $emittable[] = $itemMap;

                continue;
            }

            $hasSignificantValues = false;
            foreach (['total_price_curr', 'total_price_base', 'unit_price_curr', 'unit_price_base', 'quantity', 'amount', 'num'] as $field) {
                $val = $itemMap[$field] ?? null;
                if (is_string($val) && trim($val) !== '') {
                    $hasSignificantValues = true;
                    break;
                }
            }
            if ($hasSignificantValues) {
                $droppedWithValues++;
            }
        }

        return [
            'emittable' => $emittable,
            'dropped_with_values' => $droppedWithValues,
        ];
    }

    private static function hasRequiredColumnsForSheet(
        ColumnMapperSheet $mappedSheet,
        EstimateType $estimateType,
        bool $isKs3,
    ): bool {
        $cols = $mappedSheet->columns;
        if ($cols->name === null) {
            return false;
        }

        if ($isKs3) {
            return $cols->hasAnyKs3Column();
        }

        if (! $estimateType->hasCostTotals()) {
            return $cols->quantity !== null;
        }

        if (in_array($estimateType, [EstimateType::ObjectEstimate, EstimateType::SummaryEstimate], true)
            || in_array($mappedSheet->form_variant, [EstimateFormVariant::ObjectEstimate301, EstimateFormVariant::SummaryEstimate301], true)) {
            return $cols->total_price_curr !== null || $cols->total_price_base !== null;
        }

        if ($cols->quantity === null) {
            return false;
        }

        if (in_array($mappedSheet->form_variant, [
            EstimateFormVariant::Rim421_12Col,
            EstimateFormVariant::Resource421_10Col,
            EstimateFormVariant::Ks2Okud0322005,
        ], true)) {
            return $cols->total_price_curr !== null;
        }

        return $cols->total_price_curr !== null || $cols->total_price_base !== null;
    }
}
