<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use Illuminate\Container\Container;

/** Model confidence never declares an estimate verified; no route/model escalation on resume. */
final readonly class ScreeningPolicy
{
    public function __construct(
        private ?DocumentAnalyzerRegistry $analyzers = null,
        private TechSpecEligibilityPolicy $techSpecEligibility = new TechSpecEligibilityPolicy,
    ) {}

    public function decide(ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result, ScreeningPolicySnapshot $policy): ScreeningDecision
    {
        $hasAnalyzer = $this->hasExtractionAnalyzer($result->document_type);

        [$disposition, $reason] = match (true) {
            $policy->ignoredByRule => [ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule],
            $result->confidence < $policy->confidenceLow => [ScreeningDisposition::Review, ScreeningDecisionReason::LowConfidence],
            $result->confidence <= $policy->confidenceHigh => [ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence],
            $result->document_type === AiDocumentType::Unknown && $result instanceof ScreeningOutputV2 && $result->is_estimate_candidate => [ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence],
            $result->document_type === AiDocumentType::Unknown => [ScreeningDisposition::Ignore, ScreeningDecisionReason::UnknownType],
            $result->document_type === AiDocumentType::TechSpec && TechSpecEligibilityPolicy::isEstimateSuspect($result) => [ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence],
            $hasAnalyzer => [ScreeningDisposition::Extract, ScreeningDecisionReason::AnalyzerAvailable],
            default => [ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer],
        };

        return new ScreeningDecision($disposition, $reason, $disposition === ScreeningDisposition::Extract);
    }

    /** Определяет, требует ли первичный скрининг независимой второй проверки другой моделью. */
    public function requiresSecondOpinion(ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result, ScreeningPolicySnapshot $policy): bool
    {
        if ($policy->ignoredByRule) {
            return false;
        }

        if ($result->confidence <= $policy->confidenceHigh) {
            return true;
        }

        if ($result->document_type === AiDocumentType::Unknown && $result instanceof ScreeningOutputV2 && $result->is_estimate_candidate) {
            return true;
        }

        if ($result->document_type === AiDocumentType::TechSpec && TechSpecEligibilityPolicy::isEstimateSuspect($result)) {
            return true;
        }

        if ($result instanceof ScreeningOutputV2) {
            foreach ($result->detected_signals as $signal) {
                $normalized = strtolower(trim($signal));
                if (in_array($normalized, ['uncertain_classification', 'needs_second_opinion', 'ambiguous_document'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Учитывает доступность исполнителя и фиксации результата в Process Core. */
    public function decideForRun(ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result, ScreeningPolicySnapshot $policy): ScreeningDecision
    {
        $decision = $this->decide($result, $policy);
        if ($decision->disposition === ScreeningDisposition::Extract && $this->pipeline($result->document_type) === null) {
            return new ScreeningDecision(ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, false);
        }

        if ($decision->disposition === ScreeningDisposition::Extract
            && $result->document_type === AiDocumentType::TechSpec
            && $this->techSpecEligibility->pilotProcurementIds() === []
            && $this->techSpecEligibility->pilotDocumentIds() === []) {
            return new ScreeningDecision(ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, false);
        }

        return $decision;
    }

    /**
     * Единая оценка допуска для ScreeningHandler и ScreeningFinalizer с учётом всех 9 границ ТЗ.
     *
     * @return array{
     *     decision: ScreeningDecision,
     *     reason_code: ?string,
     *     note_suffix: ?string,
     *     resolved_target: ?ResolvedExecutionTarget,
     *     deferred_exhausted: ?AllTargetsExhausted
     * }
     */
    public function evaluateForRun(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        ?int $procurementId,
        ?int $documentId,
        PrepareRoutingMetrics $metrics,
        ?int $representationSizeBytes = null,
        ?SmartTargetResolver $smartResolver = null,
        ?AnalysisCatalogRepository $catalog = null,
        ?bool $routeAvailableOverride = null,
    ): array {
        // Отрицательный ответ по компактному срезу не опровергает признаки
        // в полном представлении. Сохраняем ответ модели без подмены confidence.
        $review = match (true) {
            $metrics->hasLocalEstimateSignals => ['local_estimate_signal', 'Проверить найденные при подготовке признаки сметы.'],
            $metrics->hasScreeningGaps => ['screening_coverage_gap', 'Проверить неполное покрытие документа.'],
            $metrics->hasUnverifiedOcr => ['screening_unverified_ocr', 'Проверить страницы, прочитанные через OCR.'],
            default => null,
        };
        if ($result->document_type !== AiDocumentType::Estimate && $review !== null) {
            return [
                'decision' => new ScreeningDecision(ScreeningDisposition::Review, ScreeningDecisionReason::BorderlineConfidence, false),
                'reason_code' => $review[0],
                'note_suffix' => $review[1],
                'resolved_target' => null,
                'deferred_exhausted' => null,
            ];
        }
        if ($result->document_type !== AiDocumentType::TechSpec) {
            return [
                'decision' => $this->decideForRun($result, $run->recipe->screening),
                'reason_code' => null,
                'note_suffix' => null,
                'resolved_target' => null,
                'deferred_exhausted' => null,
            ];
        }

        $flagEnabled = $this->techSpecEligibility->isFlagEnabled();
        $hasPipeline = $this->pipeline(AiDocumentType::TechSpec) !== null;

        // Проверяем маршрут только если остальные 8 условий допуска пройдены, чтобы не делать лишних резолвов.
        $preliminary = $this->techSpecEligibility->evaluate(
            screening: $result,
            policySnapshot: $run->recipe->screening,
            flagEnabled: $flagEnabled,
            hasPipeline: $hasPipeline,
            procurementId: $procurementId,
            documentId: $documentId,
            representationKind: $metrics->representationKind,
            representationSizeBytes: $representationSizeBytes,
            routeAvailable: true,
        );

        if ($preliminary['decision']->disposition !== ScreeningDisposition::Extract) {
            return [
                ...$preliminary,
                'resolved_target' => null,
                'deferred_exhausted' => null,
            ];
        }

        $resolvedTarget = null;
        $deferredExhausted = null;
        $routeAvailable = $routeAvailableOverride;

        if ($routeAvailable === null) {
            [$routeAvailable, $resolvedTarget, $deferredExhausted] = $this->resolveTechSpecRoute(
                run: $run,
                screening: $result,
                metrics: $metrics,
                smartResolver: $smartResolver,
                catalog: $catalog,
            );
        }

        $final = $this->techSpecEligibility->evaluate(
            screening: $result,
            policySnapshot: $run->recipe->screening,
            flagEnabled: $flagEnabled,
            hasPipeline: $hasPipeline,
            procurementId: $procurementId,
            documentId: $documentId,
            representationKind: $metrics->representationKind,
            representationSizeBytes: $representationSizeBytes,
            routeAvailable: $routeAvailable,
        );

        return [
            ...$final,
            'resolved_target' => $resolvedTarget,
            'deferred_exhausted' => $deferredExhausted,
        ];
    }

    public function techSpecEligibility(): TechSpecEligibilityPolicy
    {
        return $this->techSpecEligibility;
    }

    public function pipeline(AiDocumentType $type): ?SupportsAnalysisPipeline
    {
        return ($this->analyzers ?? app(DocumentAnalyzerRegistry::class))->pipeline($type);
    }

    /**
     * @return array{0: bool, 1: ?ResolvedExecutionTarget, 2: ?AllTargetsExhausted}
     */
    private function resolveTechSpecRoute(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        PrepareRoutingMetrics $metrics,
        ?SmartTargetResolver $smartResolver,
        ?AnalysisCatalogRepository $catalog,
    ): array {
        $catalogRepo = $catalog ?? new AnalysisCatalogRepository;
        $hasCatalog = $catalogRepo->hasActivePolicy()
            || $catalogRepo->model($run->recipe->llm) !== null
            || $catalogRepo->catalogAccount($run->recipe->llm) !== null;

        if (! $hasCatalog) {
            $hasPinnedLlm = $run->recipe->llm->provider !== '' && $run->recipe->llm->model !== '';

            return [$hasPinnedLlm, null, null];
        }

        $container = Container::getInstance();
        $resolver = $smartResolver ?? ($container->bound(SmartTargetResolver::class) ? $container->make(SmartTargetResolver::class) : null);
        if ($resolver === null) {
            return [false, null, null];
        }

        $request = $this->techSpecEligibility->buildTargetRequest($run, $screening, $metrics);
        $resolved = $resolver->resolve($request);

        if ($resolved instanceof ResolvedExecutionTarget) {
            return [true, $resolved, null];
        }

        $policyCount = $resolved->diagnostics['policy_count'] ?? 0;
        if (! is_int($policyCount) || $policyCount === 0) {
            return [false, null, null];
        }

        // Временное исчерпание активного маршрута (cooldown/квота) обрабатывается как отсутствие немедленного маршрута
        // с передачей AllTargetsExhausted в ScreeningFinalizer (Retain/Deferred, 0 LLM вызовов).
        return [false, null, $resolved];
    }

    private function hasExtractionAnalyzer(AiDocumentType $type): bool
    {
        if ($this->analyzers !== null) {
            return $this->analyzers->for($type)?->hasExtraction() === true;
        }

        if ($type === AiDocumentType::Estimate) {
            return true;
        }

        if ($type === AiDocumentType::TechSpec) {
            return (bool) config('ai.tech_spec_extraction_enabled', false);
        }

        return $type === AiDocumentType::ContractDraft && (bool) config('ai.contract_draft_extraction_enabled', false);
    }
}
