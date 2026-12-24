<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class GsfxEstimateMapper
{
    public function __construct(
        private GsfxPositionMapper $positions = new GsfxPositionMapper,
        private GsfxTotals $totals = new GsfxTotals,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return AttachedEstimate
     */
    public function map(array $payload, ?string $filename): array
    {
        try {
            $doc = GsfxDocument::from($payload);
        } catch (\Throwable $failure) {
            throw new NativeParseException('invalid_gsfx_payload', 'Cannot hydrate GsfxDocument from JSON.', $failure);
        }

        $workTypeIndex = [];
        foreach ($doc->work_type_groups as $group) {
            foreach ($group->work_types as $wt) {
                if ($wt->id !== null && $wt->id !== '') {
                    $workTypeIndex[$wt->id] = $wt->caption;
                }
            }
        }

        $chapters = new GsfxChapterRows($doc, $workTypeIndex, $this->positions);
        if ($chapters->itemCount === 0) {
            throw new NativeParseException('empty_native_items', 'GSFX document contains no estimate items.');
        }

        [$totals, $taxRegime, $vatRate, $compensationAmount, $grandTotal] = $this->totals->map($doc, $chapters->computedCurrSum, $chapters->chapterTotals);

        $rawDocType = strtolower(trim((string) ($doc->passport->doc_type ?? '')));
        $estimateType = match (true) {
            str_contains($rawDocType, 'conscalc'), str_contains($rawDocType, 'summary') => EstimateType::SummaryEstimate,
            str_contains($rawDocType, 'objcalc'), str_contains($rawDocType, 'object') => EstimateType::ObjectEstimate,
            default => EstimateType::LocalEstimate,
        };

        $passportCalcMethod = match ($doc->passport->calc_method) {
            'Res' => CalcMethod::Resource,
            'Rim' => CalcMethod::ResourceIndex,
            null => CalcMethod::BaseIndex,
            default => CalcMethod::BaseIndex,
        };
        $formVariant = match ($estimateType) {
            EstimateType::SummaryEstimate => EstimateFormVariant::SummaryEstimate301,
            EstimateType::ObjectEstimate => EstimateFormVariant::ObjectEstimate301,
            default => match ($passportCalcMethod) {
                CalcMethod::Resource => EstimateFormVariant::Resource421_10Col,
                CalcMethod::ResourceIndex => EstimateFormVariant::Rim421_12Col,
                CalcMethod::BaseIndex => EstimateFormVariant::Bim421_12Col,
            },
        };

        $software = $doc->passport->program_version !== null && $doc->passport->program_version !== ''
            ? 'Гранд-Смета '.$doc->passport->program_version
            : 'Гранд-Смета';

        return [
            'ordinal' => 1,
            'estimate_number' => $doc->passport->loc_num,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => count($chapters->rows),
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $grandTotal,
            'passport' => NativeLayout::makePassport(
                estimateType: $estimateType,
                formVariant: $formVariant,
                calcMethod: $passportCalcMethod,
                taxRegime: $taxRegime,
                vatRate: $vatRate,
                compensationAmount: $compensationAmount,
                baseYear: TrackMetadata::extractYear($doc->passport->normative_base),
                priceLevel: $doc->passport->normative_base,
                regulatoryBase: $doc->passport->normative_base,
                objectName: $doc->passport->object_name,
                software: $software,
                laborWorkers: NativeDecimal::normalizeScale($chapters->laborWorkers, NativeDecimal::QUANTITY_SCALE),
                laborMachinists: NativeDecimal::normalizeScale($chapters->laborMachinists, NativeDecimal::QUANTITY_SCALE),
                rowsExpected: $chapters->itemCount,
            ),
            'rows' => $chapters->rows,
            'totals' => $totals,
        ];
    }
}
