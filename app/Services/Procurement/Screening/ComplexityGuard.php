<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ComplexityGuardResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Settings\EstimateParsingSettings;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Deterministic 6-signal Backend Guard (04 §2.3).
 *
 * Can ONLY escalate LLM screening complexity_tier monotonically (low < medium < high)
 * and set requires_raw_pdf_vision / authoritative analysis_track based on objective
 * Prepare metrics + LLM screening signals. Native structured_xml (Track 1) bypasses
 * LLM extraction directly with zero cost ($0).
 */
final readonly class ComplexityGuard
{
    public const string TRACK_1_NATIVE = AnalysisTrack::Track1Native->value;

    public const string TRACK_2A_HYBRID_EXCEL = AnalysisTrack::Track2aHybridExcel->value;

    public const string TRACK_2A_SMETA_RU_STRUCTURED = AnalysisTrack::Track2aSmetaRuStructured->value;

    public const string TRACK_2B_EXCEL_LLM = AnalysisTrack::Track2bExcelLlm->value;

    public const string TRACK_3_LLM = AnalysisTrack::Track3Llm->value;

    public const string TRACK_NON_ESTIMATE = AnalysisTrack::NonEstimate->value;

    private const array TIER_RANK = [
        ComplexityTier::Low->value => 1,
        ComplexityTier::Medium->value => 2,
        ComplexityTier::High->value => 3,
    ];

    /** @var list<EstimateSubtype> */
    private const array TYPICAL_SPREADSHEET_SUBTYPES = [
        EstimateSubtype::LsrBim,
        EstimateSubtype::LsrRim,
        EstimateSubtype::LsrResource,
        EstimateSubtype::Ks2,
        EstimateSubtype::Ks3,
        EstimateSubtype::Vor,
        EstimateSubtype::OsSsrss,
    ];

    /** @var list<EstimateFormVariant> */
    private const array NON_TYPICAL_FORM_VARIANTS = [
        EstimateFormVariant::MarketAnalysis402,
        EstimateFormVariant::CommercialFreeform,
        EstimateFormVariant::Other,
    ];

    public function __construct(
        private ?EstimateParsingSettings $settings = null,
    ) {}

    public function evaluate(
        ScreeningResult|ScreeningOutputV2 $screening,
        PrepareRoutingMetrics $metrics,
        bool $allowNativeTrack = true,
        bool $nativeAlreadyCommitted = false,
    ): ComplexityGuardResult {
        $settings = $this->resolveSettings();
        $deterministicNativeEnabled = $settings !== null ? $settings->deterministic_native_enabled : true;
        $hybridExcelEnabled = $settings !== null ? $settings->hybrid_excel_mapper_enabled : true;
        $confidenceHigh = $settings !== null ? $settings->screening_confidence_high : 0.75;
        $ocrThreshold = $settings !== null ? $settings->pdf_vision_ocr_ratio_threshold : 0.50;

        $signals = $screening->complexity_signals;
        $triggered = [];
        $tier = $this->fromScreeningTier($screening->complexity_tier);
        $requiresRawPdfVision = $signals->requires_raw_pdf_vision;

        // Signal 6 (Native XML fast-path): structured_xml -> Track 1 ($0, low complexity).
        if ($allowNativeTrack && $metrics->representationKind === RepresentationKind::StructuredXml->value && ($deterministicNativeEnabled || $nativeAlreadyCommitted)) {
            return new ComplexityGuardResult(
                complexityTier: ComplexityTier::Low,
                requiresRawPdfVision: false,
                analysisTrack: self::TRACK_1_NATIVE,
                triggeredSignals: ['native_structured_xml'],
                signalValues: $this->snapshotSignals($screening, $metrics),
            );
        }

        // Signal 1: OCR ratio / degraded scan / missing vector text layer (PDF).
        if ($metrics->extension === 'pdf') {
            if ($metrics->ocrPageRatio >= $ocrThreshold || $metrics->lowConfidencePages > 0 || $signals->ocr_degraded) {
                $tier = $this->escalate($tier, ComplexityTier::High);
                $requiresRawPdfVision = true;
                $triggered[] = 'ocr_high_or_degraded';
            } elseif ($metrics->ocrPageRatio >= 0.15) {
                $tier = $this->escalate($tier, ComplexityTier::Medium);
                $requiresRawPdfVision = true;
                $triggered[] = 'ocr_partial_scan';
            } elseif (! $metrics->hasVectorTextLayer && $metrics->ocrPageRatio > 0.0) {
                $requiresRawPdfVision = true;
                $triggered[] = 'pdf_no_vector_layer';
            }
            // Доля OCR повышает сложность даже при полном постраничном тексте.
            // При сомнительном распознавании или явном запросе vision оставляем исходный PDF.
            if ($requiresRawPdfVision && $metrics->hasCompletePageText && $metrics->lowConfidencePages === 0
                && ! $signals->ocr_degraded && ! $signals->requires_raw_pdf_vision) {
                $requiresRawPdfVision = false;
                $triggered[] = 'pdf_text_windows';
            }
        } elseif ($signals->ocr_degraded) {
            $tier = $this->escalate($tier, ComplexityTier::Medium);
            $triggered[] = 'ocr_degraded_non_pdf';
        }

        if ($signals->requires_raw_pdf_vision && ! in_array('ocr_high_or_degraded', $triggered, true) && ! in_array('ocr_partial_scan', $triggered, true)) {
            $triggered[] = 'llm_requires_raw_pdf_vision';
        }

        // Число физических строк не увеличивает ответ маппера: он видит
        // ограниченное превью, а позиции типовой таблицы разбираются локально.
        $typicalGrid = $metrics->representationKind === RepresentationKind::TextGrid->value
            && $hybridExcelEnabled && $this->isTypicalSpreadsheetTemplate($screening);
        if (! $typicalGrid && ($metrics->pageCount > 60 || $metrics->excelTotalRows > 1500 || $signals->estimated_positions_bucket === EstimatedPositionsBucket::Huge)) {
            $tier = $this->escalate($tier, ComplexityTier::High);
            $triggered[] = 'scale_huge';
        }

        // Signal 3: Multi-sheet / multi-estimate / multi-section structure.
        if ($screening->estimate_cardinality === EstimateCardinality::Multiple
            || $signals->has_multiple_estimates
            || $metrics->excelVisibleSheets > 3
            || $metrics->sectionCount > 10) {
            $tier = $this->escalate($tier, ComplexityTier::Medium);
            $triggered[] = 'multi_structure';
        }

        // Signal 4: Two-level pricing / mixed tax or BIM-RIM signals.
        if ($signals->has_two_level_pricing || $metrics->mixedTaxOrMethodSignals) {
            $tier = $this->escalate($tier, ComplexityTier::Medium);
            $triggered[] = 'pricing_two_level_or_mixed';
        }

        // Signal 5: Low confidence or dense/multi-row header tables.
        if (($metrics->extension !== 'pdf' && $metrics->lowConfidencePages > 0)
            || $screening->confidence < $confidenceHigh
            || ($signals->has_multi_row_headers && $metrics->excelMaxCols > 15)) {
            $tier = $this->escalate($tier, ComplexityTier::Medium);
            $triggered[] = 'low_confidence_or_dense_table';
        }

        // Signal 6 (Spreadsheet & Track selection):
        // xlsm — тот же OOXML-контейнер, что и xlsx (estimates-kit разбирает их одним путём). Расширение
        // берётся из имени файла, поэтому без него табличная смета .xlsm уходила в Track 3.
        $isSpreadsheet = in_array($metrics->extension, ['xlsx', 'xlsm', 'xls', 'ods', 'xlsb'], true);
        $isTextGrid = $metrics->representationKind === RepresentationKind::TextGrid->value;
        if ($screening->document_type !== AiDocumentType::Estimate) {
            $track = self::TRACK_NON_ESTIMATE;
        } elseif ($isSpreadsheet && $isTextGrid && $metrics->excelVisibleSheets === 0 && $metrics->hasSmetaRuSourceSheets) {
            // Единственное осознанное понижение: скрытые исходные листы Smeta.ru разбираются
            // детерминированно, LLM нужен только как дешёвый ColumnMapper.
            $tier = ComplexityTier::Low;
            $track = self::TRACK_2A_SMETA_RU_STRUCTURED;
            $triggered[] = 'smeta_ru_hidden_structured';
        } elseif ($isSpreadsheet
            && $isTextGrid
            && in_array($tier, [ComplexityTier::Low, ComplexityTier::Medium], true)
            && $hybridExcelEnabled
            && $this->isTypicalSpreadsheetTemplate($screening)) {
            $track = self::TRACK_2A_HYBRID_EXCEL;
            $triggered[] = 'hybrid_excel_eligible';
        } elseif ($isSpreadsheet) {
            $track = self::TRACK_2B_EXCEL_LLM;
        } else {
            $track = self::TRACK_3_LLM;
        }

        return new ComplexityGuardResult(
            complexityTier: $tier,
            requiresRawPdfVision: $requiresRawPdfVision,
            analysisTrack: $track,
            triggeredSignals: array_values(array_unique($triggered)),
            signalValues: $this->snapshotSignals($screening, $metrics),
        );
    }

    public function buildExtractionTargetRequest(
        ScreeningResult|ScreeningOutputV2 $screening,
        ComplexityGuardResult $guard,
        PrepareRoutingMetrics $metrics,
        int $documentVersionId,
        int $expectedPrefixReuses = 1,
        ?string $effectiveTrack = null,
    ): TargetSelectionRequest {
        $resolvedTrack = $effectiveTrack ?? $guard->analysisTrack;
        $purpose = in_array($resolvedTrack, [self::TRACK_2A_HYBRID_EXCEL, self::TRACK_2A_SMETA_RU_STRUCTURED], true)
            ? TaskPurpose::ColumnMapper
            : TaskPurpose::Rows;

        $textWindows = in_array('pdf_text_windows', $guard->triggeredSignals, true);

        return new TargetSelectionRequest(
            docType: $screening->document_type->value,
            purpose: $purpose,
            tier: $guard->complexityTier,
            requiresRawPdfVision: $guard->requiresRawPdfVision,
            estimatedInputTokens: $metrics->estimatedInputTokens,
            pageCount: max(1, $metrics->pageCount),
            expectedPrefixReuses: max(1, $expectedPrefixReuses),
            preferredMode: $textWindows ? AnalysisInputMode::WindowedStructured->value : null,
            isScanned: $textWindows || $guard->requiresRawPdfVision || $metrics->ocrPageRatio >= 0.50,
            spendScopeKey: DocumentSpendScope::forVersion($documentVersionId)->value,
        );
    }

    private function isTypicalSpreadsheetTemplate(ScreeningResult|ScreeningOutputV2 $screening): bool
    {
        if ($screening instanceof ScreeningOutputV2
            && in_array($screening->estimate_form_variant, self::NON_TYPICAL_FORM_VARIANTS, true)) {
            return false;
        }

        if ($screening->estimate_subtype !== null) {
            return in_array($screening->estimate_subtype, self::TYPICAL_SPREADSHEET_SUBTYPES, true);
        }

        return $screening instanceof ScreeningOutputV2 && $screening->estimate_form_variant !== null;
    }

    private function fromScreeningTier(ScreeningComplexityTier $tier): ComplexityTier
    {
        return match ($tier) {
            ScreeningComplexityTier::Low => ComplexityTier::Low,
            ScreeningComplexityTier::Medium => ComplexityTier::Medium,
            ScreeningComplexityTier::High => ComplexityTier::High,
        };
    }

    private function escalate(ComplexityTier $current, ComplexityTier $minimum): ComplexityTier
    {
        $currentRank = self::TIER_RANK[$current->value] ?? 1;
        $minRank = self::TIER_RANK[$minimum->value] ?? 1;

        return $minRank > $currentRank ? $minimum : $current;
    }

    private function resolveSettings(): ?EstimateParsingSettings
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        try {
            return app(EstimateParsingSettings::class);
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotSignals(ScreeningResult|ScreeningOutputV2 $screening, PrepareRoutingMetrics $metrics): array
    {
        return [
            'llm_tier' => $screening->complexity_tier->value,
            'confidence' => $screening->confidence,
            'estimate_cardinality' => $screening->estimate_cardinality->value,
            'extension' => $metrics->extension,
            'representation_kind' => $metrics->representationKind,
            'page_count' => $metrics->pageCount,
            'ocr_page_ratio' => $metrics->ocrPageRatio,
            'low_confidence_pages' => $metrics->lowConfidencePages,
            'excel_total_rows' => $metrics->excelTotalRows,
            'excel_visible_sheets' => $metrics->excelVisibleSheets,
            'excel_max_cols' => $metrics->excelMaxCols,
            'has_smeta_ru_source_sheets' => $metrics->hasSmetaRuSourceSheets,
            'section_count' => $metrics->sectionCount,
            'mixed_tax_or_method' => $metrics->mixedTaxOrMethodSignals,
        ];
    }
}
