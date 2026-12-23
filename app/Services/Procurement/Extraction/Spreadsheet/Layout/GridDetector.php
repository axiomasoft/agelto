<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Prepare\Spreadsheet\Column10InspectionResult;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

final readonly class GridDetector
{
    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return array{
     *     grid: string,
     *     form_variant: EstimateFormVariant,
     *     calc_method: ?CalcMethod,
     *     columns: ColumnMapperColumns,
     *     inspection: ?Column10InspectionResult,
     *     mds_swapped: bool,
     *     data_start_position: int,
     *     header_signatures: array<string, true>,
     *     header_positional_signatures: array<string, true>,
     *     header_rows: list<list<string>>,
     *     initial_numbering: array{start: int, width: int}|null
     * }|null
     */
    public function detectStandaloneGrid(array $rows, Column10SwapInspector $inspector): ?array
    {
        $limit = min(count($rows), 80);
        $labelled = LabelledHeader::detect($rows);

        for ($i = 0; $i < $limit; $i++) {
            $row = $rows[$i] ?? throw new \LogicException("Missing grid row at index {$i}.");
            $act = $i > 0 ? ActHeader::columns($row['cells'], $rows[$i - 2]['cells'] ?? [], $rows[$i - 1]['cells'] ?? []) : null;
            if ($act !== null) {
                $count = $act->estimate_position_no === null ? 1 : 2;
                $headerRows = array_column(array_slice($rows, $i - $count, $count + 1), 'cells');

                return [
                    'grid' => 'act',
                    'form_variant' => EstimateFormVariant::Other,
                    'calc_method' => null,
                    'columns' => $act,
                    'inspection' => null,
                    'mds_swapped' => false,
                    'data_start_position' => $i + 1,
                    'header_signatures' => HeaderBaseline::buildHeaderRepeatSignatures($headerRows),
                    'header_positional_signatures' => HeaderBaseline::buildHeaderPositionalSignatures($headerRows),
                    'header_rows' => $headerRows,
                    'initial_numbering' => ColumnNumbering::numberingSpan($row['cells']),
                ];
            }

            $physical = ColumnNumbering::spacedTwelve($row['cells']);
            $numbering = $physical === null ? ColumnNumbering::numbering($row['cells']) : ['order_421_12', $physical[0]];
            // Неполная форма акта 1..12 не становится 12-графкой ЛСР.
            if ($numbering !== null && $i > 0 && ActHeader::hasDualNumbers($rows[$i - 1]['cells'] ?? [])) {
                return null;
            }
            if ($numbering === null) {
                continue;
            }

            [$gridCode, $offset] = $numbering;
            // Ширина в 10–12 граф сама по себе не отличает ЛСР от ведомости,
            // сводной сметы или коммерческой формы с примечаниями.
            if ($labelled !== null && $labelled['end'] <= $i
                && (in_array($labelled['grid'], ['quantities', 'summary', 'ks3'], true)
                    || $labelled['columns']->name !== ($physical[2] ?? $offset + 2)
                    || $labelled['columns']->unit !== ($physical[3] ?? $offset + 3))) {
                break;
            }
            // Разрыв внутри строки номеров не превращает длинную таблицу в форму
            // из 10–12 граф. Читать по смещениям можно только полную нумерацию.
            $span = ColumnNumbering::numberingSpan($row['cells']);
            if ($physical === null && $span !== null && array_any(array_slice($row['cells'], $offset + $span['width']),
                static fn (string $value): bool => CellValue::number($value) !== null)) {
                continue;
            }
            $initialNumbering = [
                'start' => $offset,
                'width' => match ($gridCode) {
                    'order_421_12' => 12,
                    'mds_81_35_11' => 11,
                    default => 10,
                },
            ];
            $headerRows = [];
            for ($h = max(0, $i - 3); $h < $i; $h++) {
                $headerRow = $rows[$h] ?? throw new \LogicException("Missing header row at index {$h}.");
                $headerRows[] = $headerRow['cells'];
            }
            $mergedHeaders = Column10SwapInspector::flattenMergedHeaders($headerRows);
            if ($physical !== null) {
                $name = $mergedHeaders[$physical[2] ?? -1] ?? '';
                $unit = $mergedHeaders[$physical[3] ?? -1] ?? '';
                $total = $mergedHeaders[$physical[11] ?? -1] ?? '';
                if (! preg_match('/наименован/iu', $name)
                    || ! preg_match('/\bед(?:иниц[аы])?\b/iu', $unit)
                    || ! preg_match('/всего|итого|стоимост|сумма/iu', $total)) {
                    continue;
                }
                $headerRows[] = $row['cells'];
                $initialNumbering['width'] = max($physical) - $offset + 1;
            }
            $headerSignatures = HeaderBaseline::buildHeaderRepeatSignatures($headerRows);
            $headerPositionalSignatures = HeaderBaseline::buildHeaderPositionalSignatures($headerRows);

            $sampleData = [];
            for ($d = $i + 1; $d < count($rows) && count($sampleData) < 40; $d++) {
                $sampleData[] = $rows[$d]['cells'];
            }

            if ($gridCode === 'order_421_12') {
                $inspection = $inspector->inspect12ColumnGrid(
                    $mergedHeaders, $sampleData, $offset,
                    $physical[6] ?? null, $physical[7] ?? null, $physical[8] ?? null,
                    $physical[9] ?? null, $physical[10] ?? null, $physical[11] ?? null,
                );
                $variant = $inspection->detectedVariant ?? EstimateFormVariant::Bim421_12Col;
                $method = $inspection->detectedCalcMethod ?? ($variant === EstimateFormVariant::Rim421_12Col ? CalcMethod::ResourceIndex : CalcMethod::BaseIndex);
                if ($variant === EstimateFormVariant::Rim421_12Col) {
                    $columns = ColumnMapperColumns::forRim421_12Col($offset);
                } elseif ($inspection->detectedBimLayout === 'unit_indexed') {
                    $columns = ColumnMapperColumns::forBim421_12ColUnitIndexed($offset);
                } else {
                    $columns = ColumnMapperColumns::forBim421_12Col($offset);
                }

                if ($physical !== null) {
                    $columns = ColumnMapperColumns::fromPartial(array_map(
                        static fn (?int $index): ?int => $index === null ? null : ($physical[$index - $offset] ?? throw new \LogicException('Missing printed column.')),
                        $columns->asMap(),
                    ));
                }

                return [
                    'grid' => $variant === EstimateFormVariant::Rim421_12Col ? 'order_421_12_rim' : 'order_421_12',
                    'form_variant' => $variant,
                    'calc_method' => $method,
                    'columns' => $columns,
                    'inspection' => $inspection,
                    'mds_swapped' => false,
                    'data_start_position' => $i + 1,
                    'header_signatures' => $headerSignatures,
                    'header_positional_signatures' => $headerPositionalSignatures,
                    'header_rows' => $headerRows,
                    'initial_numbering' => $initialNumbering,
                ];
            }

            if ($gridCode === 'mds_81_35_11') {
                $mds = $inspector->inspectMds11ColHeaders($mergedHeaders, $offset);
                $columns = ColumnMapperColumns::forMds8135_11Col($offset);
                // Форма с двухстрочной ценой и оплатой труда под ней имеет
                // две графы на единицу и три графы общей стоимости.
                $laborHeader = $mergedHeaders[$offset + 7] ?? '';
                if (preg_match('/общая\s+стоимост|стоимость\s+всего/iu', $mergedHeaders[$offset + 6] ?? '')
                    && preg_match('/оплат[аы]\s+труда|зарплат|\bот\b/iu', $laborHeader)
                    && ! preg_match('/общая\s+стоимост/iu', $laborHeader)
                    && preg_match('/машин|экспл\.|\bэм\b/iu', $mergedHeaders[$offset + 5] ?? '')) {
                    $columns = $columns->withOverrides(['total_price_base' => $offset + 6]);
                }

                return [
                    'grid' => 'mds_81_35_11',
                    'form_variant' => EstimateFormVariant::Mds8135_11Col,
                    'calc_method' => CalcMethod::BaseIndex,
                    'columns' => $columns,
                    'inspection' => null,
                    'mds_swapped' => $mds['swapped'],
                    'data_start_position' => $i + 1,
                    'header_signatures' => $headerSignatures,
                    'header_positional_signatures' => $headerPositionalSignatures,
                    'header_rows' => $headerRows,
                    'initial_numbering' => $initialNumbering,
                ];
            }

            return [
                'grid' => 'order_421_resource_10',
                'form_variant' => EstimateFormVariant::Resource421_10Col,
                'calc_method' => CalcMethod::Resource,
                'columns' => ColumnMapperColumns::forResource421_10Col($offset),
                'inspection' => null,
                'mds_swapped' => false,
                'data_start_position' => $i + 1,
                'header_signatures' => $headerSignatures,
                'header_positional_signatures' => $headerPositionalSignatures,
                'header_rows' => $headerRows,
                'initial_numbering' => $initialNumbering,
            ];
        }

        if ($labelled === null) {
            return null;
        }
        $start = $labelled['start'];
        $end = $labelled['end'];
        $headerRows = array_column(array_slice($rows, $start, $end - $start + 1), 'cells');

        return [
            'grid' => $labelled['grid'],
            'form_variant' => $labelled['grid'] === 'ks3' ? EstimateFormVariant::Ks3Okud0322001 : EstimateFormVariant::Other,
            'calc_method' => null,
            'columns' => $labelled['columns'],
            'inspection' => null,
            'mds_swapped' => false,
            'data_start_position' => $end + 1,
            'header_signatures' => HeaderBaseline::buildHeaderRepeatSignatures($headerRows),
            'header_positional_signatures' => HeaderBaseline::buildHeaderPositionalSignatures($headerRows),
            'header_rows' => $headerRows,
            'initial_numbering' => ColumnNumbering::numberingSpan($rows[$end]['cells'] ?? []),
        ];
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return list<list<string>>
     */
    public function collectHeaderRowsForMappedSheet(array $rows, ColumnMapperSheet $sheet): array
    {
        $start = $sheet->header_row_start;
        $end = $sheet->header_row_end;
        $collected = [];

        if ($start !== null || $end !== null) {
            $minZero = $start ?? 0;
            $maxZero = $end ?? $minZero;

            foreach ($rows as $entry) {
                $zero = $entry['excel_row'] - 1;
                if ($zero >= $minZero && $zero <= $maxZero && ColumnNumbering::numberingSpan($entry['cells']) === null) {
                    $collected[] = $entry['cells'];
                }
            }
        }

        if ($collected === [] && $sheet->data_row_start !== null) {
            $minZero = max(0, $sheet->data_row_start - 4);
            foreach ($rows as $entry) {
                $zero = $entry['excel_row'] - 1;
                if ($zero >= $minZero && $zero < $sheet->data_row_start && ColumnNumbering::numberingSpan($entry['cells']) === null) {
                    $collected[] = $entry['cells'];
                }
            }
        }

        return $collected;
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     */
    public function findDataStartPosition(array $rows, ColumnMapperSheet $sheet): int
    {
        $targetZero = $sheet->data_row_start ?? ($sheet->header_row_end !== null ? $sheet->header_row_end + 1 : 0);

        foreach ($rows as $idx => $entry) {
            if (($entry['excel_row'] - 1) >= $targetZero) {
                return $idx;
            }
        }

        return count($rows);
    }

    public function gridCodeForVariant(?EstimateFormVariant $variant): string
    {
        return match ($variant) {
            EstimateFormVariant::Bim421_12Col => 'order_421_12',
            EstimateFormVariant::Rim421_12Col => 'order_421_12_rim',
            EstimateFormVariant::Mds8135_11Col => 'mds_81_35_11',
            EstimateFormVariant::Resource421_10Col => 'order_421_resource_10',
            null => 'mapped_custom',
            default => $variant->value,
        };
    }

    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     */
    public function isEstimateLikeSheet(array $rows, Column10SwapInspector $inspector): bool
    {
        if ($this->detectStandaloneGrid($rows, $inspector) !== null) {
            return true;
        }

        $headerLikeRows = 0;
        $numericDataRows = 0;
        $numericTwoColRows = 0;

        foreach (array_slice($rows, 0, 60) as $row) {
            $cells = $row['cells'];
            if ($this->hasEstimateHeaderSignals($cells)) {
                $headerLikeRows++;
            }
            if ($this->isNumericEstimateDataRow($cells)) {
                $numericDataRows++;
                $numericTwoColRows++;
            } elseif ($this->isNumericEstimateDataRow($cells, minNonEmpty: 2)) {
                $numericTwoColRows++;
            }
        }

        return ($headerLikeRows >= 1 && $numericTwoColRows >= 1) || $numericDataRows >= 3;
    }

    /**
     * @param  list<string>  $cells
     */
    private function hasEstimateHeaderSignals(array $cells): bool
    {
        $joined = mb_strtolower(implode(' ', $cells), 'UTF-8');
        $headerSignals = 0;
        foreach (['наименование', 'обоснование', 'шифр', 'ед.', 'единица', 'количество', 'кол-во', 'цена', 'стоимость', 'всего', 'итого', '№'] as $kw) {
            if (str_contains($joined, $kw)) {
                $headerSignals++;
            }
        }

        return $headerSignals >= 2;
    }

    /**
     * @param  list<string>  $cells
     */
    private function isNumericEstimateDataRow(array $cells, int $minNonEmpty = 3): bool
    {
        $nonEmpty = 0;
        $numericCount = 0;
        $hasText = false;
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed === '') {
                continue;
            }
            $nonEmpty++;
            if (CellValue::number($trimmed) !== null) {
                $numericCount++;
            } elseif (! CellValue::isFormulaError($trimmed)) {
                $hasText = true;
            }
        }

        return $nonEmpty >= $minNonEmpty && $numericCount >= 1 && $hasText;
    }
}
