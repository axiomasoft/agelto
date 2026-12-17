<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ScreeningDisposition;

/**
 * Детерминированная сверка первичного скрининга и независимого второго мнения другой модели.
 */
final readonly class ScreeningSecondOpinionReconciler
{
    /**
     * @return array{
     *     result: ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult,
     *     needs_review: bool,
     *     branch_reason: ?string,
     *     agreed: bool,
     *     outcome: string,
     * }
     */
    public function reconcile(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $primary,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $secondOpinion,
        ScreeningPolicySnapshot $policySnapshot,
        ScreeningPolicy $policy = new ScreeningPolicy,
    ): array {
        $primaryDecision = $policy->decide($primary, $policySnapshot);
        $secondDecision = $policy->decide($secondOpinion, $policySnapshot);

        $primaryType = $primary->document_type;
        $secondType = $secondOpinion->document_type;
        $primaryCandidate = self::isEstimateCandidate($primary);
        $secondCandidate = self::isEstimateCandidate($secondOpinion);

        // 1. Второе мнение уверенно подтвердило смету.
        if ($secondDecision->disposition === ScreeningDisposition::Extract) {
            return [
                'result' => $secondOpinion,
                'needs_review' => $primaryType !== AiDocumentType::Estimate && $primaryType !== AiDocumentType::Unknown,
                'branch_reason' => $primaryType === AiDocumentType::Estimate || $primaryType === AiDocumentType::Unknown
                    ? null
                    : 'second_opinion_resolved_conflict',
                'agreed' => $primaryType === AiDocumentType::Estimate,
                'outcome' => 'confirmed_estimate',
            ];
        }

        // 2. Обе модели считают документ сметой, но одна/обе дали пограничную уверенность — отправляем в извлечение с пометкой проверки.
        if ($primaryType === AiDocumentType::Estimate && $secondType === AiDocumentType::Estimate) {
            $adopted = $this->withMinimumDispatchConfidence($primary->confidence >= $secondOpinion->confidence ? $primary : $secondOpinion, $policySnapshot);

            return [
                'result' => $adopted,
                'needs_review' => true,
                'branch_reason' => 'consensus_borderline_estimate',
                'agreed' => true,
                'outcome' => 'consensus_estimate_needs_review',
            ];
        }

        // 3. Первичный был unknown/сомнительная несметная классификация, второе мнение уверенно классифицировало не-смету.
        if ($primaryType !== AiDocumentType::Estimate
            && ! $primaryCandidate
            && in_array($secondDecision->disposition, [ScreeningDisposition::Retain, ScreeningDisposition::Ignore], true)
            && $secondType !== AiDocumentType::Unknown
            && ! $secondCandidate) {
            return [
                'result' => $secondOpinion,
                'needs_review' => false,
                'branch_reason' => null,
                'agreed' => $primaryType === $secondType,
                'outcome' => 'confirmed_non_estimate',
            ];
        }

        // 4. Конфликт (одна смета / кандидат, другая не-смета или unknown) -> обязательно ручная проверка, ничего не теряем!
        if ($primaryType !== $secondType || $primaryCandidate !== $secondCandidate) {
            $reviewResult = ($primaryCandidate || $primaryType === AiDocumentType::Estimate) ? $primary : $secondOpinion;

            return [
                'result' => $this->clampToReviewIfNeeded($reviewResult, $policySnapshot),
                'needs_review' => true,
                'branch_reason' => 'second_opinion_conflict',
                'agreed' => false,
                'outcome' => 'conflict',
            ];
        }

        // 5. Обе модели не уверены (обе в Review / Unknown-кандидат).
        return [
            'result' => $this->clampToReviewIfNeeded($secondOpinion->confidence >= $primary->confidence ? $secondOpinion : $primary, $policySnapshot),
            'needs_review' => true,
            'branch_reason' => 'second_opinion_still_uncertain',
            'agreed' => true,
            'outcome' => 'still_uncertain',
        ];
    }

    private static function isEstimateCandidate(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
    ): bool {
        if ($result instanceof ScreeningOutputV2) {
            return $result->is_estimate_candidate;
        }

        return $result->document_type === AiDocumentType::Estimate;
    }

    private function withMinimumDispatchConfidence(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        ScreeningPolicySnapshot $policy,
    ): ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult {
        $target = min(1.0, max($result->confidence, $policy->confidenceHigh + 0.01));

        return $this->withConfidence($result, $target);
    }

    private function clampToReviewIfNeeded(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        ScreeningPolicySnapshot $policy,
    ): ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult {
        if ($result->confidence <= $policy->confidenceHigh) {
            return $result;
        }

        if ($result->document_type === AiDocumentType::Unknown && $result instanceof ScreeningOutputV2 && $result->is_estimate_candidate) {
            return $result;
        }

        $capped = max(0.0, min($policy->confidenceHigh, ($policy->confidenceLow + $policy->confidenceHigh) / 2.0));

        return $this->withConfidence($result, $capped);
    }

    private function withConfidence(
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        float $confidence,
    ): ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult {
        /** @var array<string, mixed> $payload */
        $payload = [];
        foreach ($result->toArray() as $key => $value) {
            $payload[(string) $key] = $value;
        }
        $payload['confidence'] = round($confidence, 4);

        return $result::validateAndCreate($payload);
    }
}
