<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;

/**
 * Единая чистая политика допуска ТЗ для ScreeningHandler и ScreeningFinalizer (03.2).
 *
 * Проверяет все 9 границ допуска (игнор, confidence/review, unknown, подозрение на смету,
 * флаг, наличие пайплайна, пилотный allowlist, запрет text_grid/не-text, размер <= max_text_bytes,
 * наличие маршрута). При отказе возвращает Retain + ScreeningDecisionReason::KnownTypeNoAnalyzer
 * с под-пояснением без маркеров сметы, сохраняя BlobRetentionPolicy::agreeOnNonEstimate() нетронутым.
 */
final readonly class TechSpecEligibilityPolicy
{
    public const string REASON_FLAG_DISABLED = 'flag_disabled';

    public const string REASON_NO_PIPELINE = 'no_pipeline';

    public const string REASON_OUTSIDE_PILOT = 'outside_pilot';

    public const string REASON_NO_ROUTE = 'no_route';

    public const string REASON_GRID_ONLY = 'grid_only';

    public const string REASON_UNSUPPORTED_REPRESENTATION = 'unsupported_representation';

    public const string REASON_EMPTY_TEXT = 'empty_text';

    public const string REASON_TEXT_TOO_LARGE = 'text_too_large';

    public const int DEFAULT_MAX_TEXT_BYTES = 262_144;

    private const int MAX_CLASSIFICATION_NOTE_LENGTH = 500;

    /**
     * @param  list<int>|null  $pilotProcurementIds
     * @param  list<int>|null  $pilotDocumentIds
     * @return array{decision: ScreeningDecision, reason_code: ?string, note_suffix: ?string}
     */
    public function evaluate(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        ScreeningPolicySnapshot $policySnapshot,
        bool $flagEnabled,
        bool $hasPipeline,
        ?int $procurementId,
        ?int $documentId,
        ?string $representationKind,
        ?int $representationSizeBytes,
        bool $routeAvailable,
        ?array $pilotProcurementIds = null,
        ?array $pilotDocumentIds = null,
        ?int $maxTextBytes = null,
    ): array {
        if ($policySnapshot->ignoredByRule) {
            return $this->verdict(ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule);
        }

        if ($screening->confidence < $policySnapshot->confidenceLow) {
            return $this->verdict(ScreeningDisposition::Review, ScreeningDecisionReason::LowConfidence);
        }

        if ($screening->confidence <= $policySnapshot->confidenceHigh) {
            return $this->verdict(ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence);
        }

        if ($screening->document_type === AiDocumentType::Unknown) {
            if ($screening instanceof ScreeningOutputV2 && $screening->is_estimate_candidate) {
                return $this->verdict(ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence);
            }

            return $this->verdict(ScreeningDisposition::Ignore, ScreeningDecisionReason::UnknownType);
        }

        if ($screening->document_type !== AiDocumentType::TechSpec) {
            return $this->verdict(ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer);
        }

        // Любое подозрение на смету отправляется в Review и никогда не идёт в ветку TechSpec.
        if (self::isEstimateSuspect($screening)) {
            return $this->verdict(ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence);
        }

        if (! $flagEnabled) {
            return $this->retainIneligible(self::REASON_FLAG_DISABLED);
        }

        if (! $hasPipeline) {
            return $this->retainIneligible(self::REASON_NO_PIPELINE);
        }

        if (! $this->isPilotAllowed($procurementId, $documentId, $pilotProcurementIds, $pilotDocumentIds)) {
            return $this->retainIneligible(self::REASON_OUTSIDE_PILOT);
        }

        if ($representationKind === RepresentationKind::TextGrid->value) {
            return $this->retainIneligible(self::REASON_GRID_ONLY);
        }

        if ($representationKind !== RepresentationKind::Text->value) {
            return $this->retainIneligible(self::REASON_UNSUPPORTED_REPRESENTATION);
        }

        if ($representationSizeBytes === null || $representationSizeBytes <= 0) {
            return $this->retainIneligible(self::REASON_EMPTY_TEXT);
        }

        $limit = $maxTextBytes ?? $this->maxTextBytes();
        if ($representationSizeBytes > $limit) {
            return $this->retainIneligible(self::REASON_TEXT_TOO_LARGE);
        }

        if (! $routeAvailable) {
            return $this->retainIneligible(self::REASON_NO_ROUTE);
        }

        return $this->verdict(ScreeningDisposition::Extract, ScreeningDecisionReason::AnalyzerAvailable);
    }

    public static function isEstimateSuspect(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
    ): bool {
        if ($screening instanceof ScreeningOutputV2 && $screening->is_estimate_candidate) {
            return true;
        }

        return $screening->estimate_cardinality !== EstimateCardinality::None;
    }

    public function isFlagEnabled(): bool
    {
        return (bool) config('ai.tech_spec_extraction_enabled', false);
    }

    /**
     * @param  list<int>|null  $pilotProcurementIds
     * @param  list<int>|null  $pilotDocumentIds
     */
    public function isPilotAllowed(
        ?int $procurementId,
        ?int $documentId,
        ?array $pilotProcurementIds = null,
        ?array $pilotDocumentIds = null,
    ): bool {
        $procurements = $pilotProcurementIds ?? $this->pilotProcurementIds();
        $documents = $pilotDocumentIds ?? $this->pilotDocumentIds();

        if ($procurements === [] && $documents === []) {
            return false;
        }

        if ($procurementId !== null && in_array($procurementId, $procurements, true)) {
            return true;
        }

        return $documentId !== null && in_array($documentId, $documents, true);
    }

    /** @return list<int> */
    public function pilotProcurementIds(): array
    {
        return self::normalizeIdList(config('ai.tech_spec.pilot_procurement_ids', []));
    }

    /** @return list<int> */
    public function pilotDocumentIds(): array
    {
        return self::normalizeIdList(config('ai.tech_spec.pilot_document_ids', []));
    }

    public function maxTextBytes(): int
    {
        $configured = config('ai.tech_spec.max_text_bytes', self::DEFAULT_MAX_TEXT_BYTES);

        return is_int($configured) && $configured > 0
            ? $configured
            : (is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_MAX_TEXT_BYTES);
    }

    public function buildTargetRequest(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        PrepareRoutingMetrics $metrics,
    ): TargetSelectionRequest {
        $tier = ComplexityTier::Low;
        if ($screening instanceof ScreeningOutputV2 || $screening instanceof ScreeningResult) {
            $tier = match ($screening->complexity_tier) {
                ScreeningComplexityTier::Low => ComplexityTier::Low,
                ScreeningComplexityTier::Medium => ComplexityTier::Medium,
                ScreeningComplexityTier::High => ComplexityTier::High,
            };
        }

        $estimatedTokens = max(1, $metrics->estimatedInputTokens);

        return new TargetSelectionRequest(
            docType: AiDocumentType::TechSpec->value,
            purpose: TaskPurpose::ExtractTechSpecProposal,
            tier: $tier,
            requiresRawPdfVision: false,
            estimatedInputTokens: $estimatedTokens,
            pageCount: max(1, $metrics->pageCount),
            isScanned: false,
            expectedPrefixReuses: 1,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );
    }

    public static function appendNote(?string $existingNote, ?string $noteSuffix): ?string
    {
        if ($noteSuffix === null || trim($noteSuffix) === '') {
            return $existingNote;
        }

        $tag = '['.trim($noteSuffix).']';
        $base = $existingNote !== null ? trim($existingNote) : '';
        if ($base === '') {
            return mb_substr($tag, 0, self::MAX_CLASSIFICATION_NOTE_LENGTH, 'UTF-8');
        }

        if (str_contains($base, $tag)) {
            return mb_substr($base, 0, self::MAX_CLASSIFICATION_NOTE_LENGTH, 'UTF-8');
        }

        $combined = $base.' '.$tag;
        if (mb_strlen($combined, 'UTF-8') <= self::MAX_CLASSIFICATION_NOTE_LENGTH) {
            return $combined;
        }

        $budget = max(0, self::MAX_CLASSIFICATION_NOTE_LENGTH - mb_strlen($tag, 'UTF-8') - 1);

        return rtrim(mb_substr($base, 0, $budget, 'UTF-8')).' '.$tag;
    }

    /**
     * @return array{decision: ScreeningDecision, reason_code: ?string, note_suffix: ?string}
     */
    private function verdict(ScreeningDisposition $disposition, ScreeningDecisionReason $reason): array
    {
        return [
            'decision' => new ScreeningDecision(
                disposition: $disposition,
                reason: $reason,
                extractionDispatched: $disposition === ScreeningDisposition::Extract,
            ),
            'reason_code' => null,
            'note_suffix' => null,
        ];
    }

    /**
     * @return array{decision: ScreeningDecision, reason_code: string, note_suffix: string}
     */
    private function retainIneligible(string $reasonCode): array
    {
        return [
            'decision' => new ScreeningDecision(
                disposition: ScreeningDisposition::Retain,
                reason: ScreeningDecisionReason::KnownTypeNoAnalyzer,
                extractionDispatched: false,
            ),
            'reason_code' => $reasonCode,
            'note_suffix' => 'tech_spec_ineligible:'.$reasonCode,
        ];
    }

    /**
     * @return list<int>
     */
    private static function normalizeIdList(mixed $raw): array
    {
        $items = is_array($raw)
            ? $raw
            : (preg_split('/[\s,;]+/', is_scalar($raw) ? (string) $raw : '', -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $ids = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $value = filter_var(trim((string) $item), FILTER_VALIDATE_INT);
            if (is_int($value) && $value > 0) {
                $ids[$value] = $value;
            }
        }

        return array_values($ids);
    }
}
