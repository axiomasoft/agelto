<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 */
final readonly class SheetEstimateMapper
{
    /**
     * Builds a canonical `AttachedEstimate` v2 array for a single verified spreadsheet sheet.
     *
     * @param  array<string, mixed>  $sheetData
     * @param  array<string, mixed>  $meta
     * @return array{AttachedEstimate, array<string, string>}
     */
    public function map(
        int $ordinal,
        ColumnMapperSheet $mappedSheet,
        array $sheetData,
        SheetTaxResult $taxCheck,
        array $meta,
        ?string $filename,
    ): array {
        $passportMap = $mappedSheet->passportMap();
        $sheetNumber = is_int($sheetData['sheet_number'] ?? null) ? $sheetData['sheet_number'] : $ordinal;
        $unitScaleRub = $mappedSheet->unit_scale_rub;

        [$rows, $itemCount, $locations] = (new SheetRows)->map($ordinal, $sheetNumber, $mappedSheet, $sheetData);

        /** @var list<AttachedTotal> $totals */
        $totals = [];
        $rawTotals = is_array($sheetData['totals'] ?? null) ? $sheetData['totals'] : [];
        foreach ($rawTotals as $idx => $tot) {
            if (! is_array($tot)) {
                continue;
            }
            $label = trim(is_string($tot['name'] ?? null) ? $tot['name'] : '');
            if ($label === '') {
                continue;
            }
            $r = is_int($tot['row'] ?? null) ? $tot['row'] : ($idx + 1);
            $rawKind = is_string($tot['total_kind'] ?? null) ? $tot['total_kind'] : TotalKind::Other->value;
            $totalKind = TotalKind::tryFrom($rawKind) ?? TotalKind::Other;
            // Provider/attached v2 schema excludes legacy TotalKind::Total
            if ($totalKind === TotalKind::Total) {
                $totalKind = TotalKind::GrandTotal;
            }
            $chapterNumber = is_int($tot['chapter_number'] ?? null) && $tot['chapter_number'] >= 1
                ? $tot['chapter_number']
                : null;
            $totals[] = [
                'node_id' => "s{$sheetNumber}_t".($idx + 1),
                'parent_id' => null,
                'label' => $label,
                'value' => SheetDecimal::scaleMoney(TrackMetadata::nullableString($tot['amount'] ?? null), $unitScaleRub, SheetDecimal::MONEY_SCALE),
                'source_location' => is_string($tot['source_location'] ?? null) ? $tot['source_location'] : "sheet:{$sheetNumber}:row:{$r}",
                'kind' => $totalKind->value,
                'rate' => SheetDecimal::roundScale(TrackMetadata::nullableString($tot['rate'] ?? null), SheetDecimal::QUANTITY_SCALE),
                'chapter_number' => $chapterNumber,
            ];
        }

        $effectiveFormVariant = is_string($sheetData['form_variant'] ?? null)
            ? (EstimateFormVariant::tryFrom($sheetData['form_variant']) ?? $mappedSheet->form_variant)
            : $mappedSheet->form_variant;
        $effectiveCalcMethod = is_string($sheetData['calc_method'] ?? null)
            ? (CalcMethod::tryFrom($sheetData['calc_method']) ?? $mappedSheet->calc_method)
            : $mappedSheet->calc_method;
        $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;

        $passport = [
            'estimate_type' => $estimateType->value,
            'reference' => TrackMetadata::nullableString($passportMap['reference'] ?? null),
            'target' => null,
            'form_variant' => $effectiveFormVariant?->value,
            'calc_method' => $effectiveCalcMethod?->value,
            'tax_regime' => $taxCheck->taxRegime?->value,
            'vat_rate' => $taxCheck->vatRate,
            'input_vat_compensation_amount' => $taxCheck->compensationAmount,
            'base_year' => TrackMetadata::extractYear($passportMap['base_year'] ?? $passportMap['regulatory_base'] ?? null),
            'price_level' => TrackMetadata::nullableString($passportMap['price_level'] ?? null),
            'regulatory_base' => TrackMetadata::nullableString($passportMap['regulatory_base'] ?? null),
            'regulatory_amendments' => TrackMetadata::nullableString($passportMap['regulatory_amendments'] ?? null),
            'frsn_date' => $this->extractIsoDate($passportMap['frsn_date'] ?? null),
            'index_letter' => TrackMetadata::nullableString($passportMap['index_letter'] ?? null),
            'estimate_guid' => TrackMetadata::nullableString($passportMap['estimate_guid'] ?? null),
            'object_name' => TrackMetadata::nullableString($passportMap['object_name'] ?? null),
            'address' => TrackMetadata::nullableString($passportMap['address'] ?? null),
            'software' => TrackMetadata::nullableString($passportMap['software'] ?? ($meta['software'] ?? null)),
            'document_number' => TrackMetadata::nullableString($passportMap['document_number'] ?? null),
            'document_date' => $this->extractIsoDate($passportMap['document_date'] ?? null),
            'period_start' => $this->extractIsoDate($passportMap['period_start'] ?? null),
            'period_end' => $this->extractIsoDate($passportMap['period_end'] ?? null),
            'contract_number' => TrackMetadata::nullableString($passportMap['contract_number'] ?? null),
            'contract_date' => $this->extractIsoDate($passportMap['contract_date'] ?? null),
            'labor_hours_workers' => SheetDecimal::roundScale(TrackMetadata::nullableString($passportMap['labor_hours_workers'] ?? null), SheetDecimal::QUANTITY_SCALE),
            'labor_hours_machinists' => SheetDecimal::roundScale(TrackMetadata::nullableString($passportMap['labor_hours_machinists'] ?? null), SheetDecimal::QUANTITY_SCALE),
            'unit_scale_rub' => $mappedSheet->unit_scale_rub,
            'rows_expected' => $itemCount,
        ];

        $sourceRowStart = is_int($sheetData['source_row_start'] ?? null) && $sheetData['source_row_start'] >= 1
            ? $sheetData['source_row_start']
            : null;
        $sourceRowEnd = is_int($sheetData['source_row_end'] ?? null) && $sheetData['source_row_end'] >= 1
            ? $sheetData['source_row_end']
            : null;

        $estimate = [
            'ordinal' => $ordinal,
            'currency' => 'RUB',
            'estimate_number' => TrackMetadata::nullableString($passportMap['estimate_number'] ?? $passportMap['document_number'] ?? $filename),
            'source_sheet_name' => $mappedSheet->sheet_name,
            'source_row_start' => $sourceRowStart,
            'source_row_end' => $sourceRowEnd !== null && $sourceRowStart !== null ? max($sourceRowStart, $sourceRowEnd) : $sourceRowEnd,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $taxCheck->totalAmount,
            'passport' => $passport,
            'rows' => $rows,
            'totals' => $totals,
        ];

        return [$estimate, $locations];
    }

    private function extractIsoDate(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $trimmed = trim($text);
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})$/', $trimmed, $m) === 1) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);

            return $dt !== false && $dt->format('Y-m-d') === $m[1] ? $m[1] : null;
        }

        if (preg_match('/^([0-9]{2})\.([0-9]{2})\.([0-9]{4})$/', $trimmed, $m) === 1) {
            $iso = "{$m[3]}-{$m[2]}-{$m[1]}";
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);

            return $dt !== false && $dt->format('Y-m-d') === $iso ? $iso : null;
        }

        return null;
    }
}
