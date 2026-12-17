<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Динамический селектор альтернативной или более сильной модели из `llm_routing_policies`
 * для второго мнения и эскалации без хардкода моделей и без ложных outage-алертов.
 */
final readonly class EscalationTargetSelector
{
    /** @var array<string, int> */
    private const array TIER_RANK = [
        'high' => 4,
        'medium' => 3,
        'low' => 2,
        'triage' => 1,
        'any' => 0,
    ];

    public function __construct(
        private ?SmartTargetResolver $resolver = null,
    ) {}

    public function resolveScreeningSecondOpinion(
        PinnedLlmContext $primary,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        ?PrepareRoutingMetrics $metrics,
        int $documentVersionId,
    ): ?PinnedLlmContext {
        $resolver = $this->resolver();
        if ($resolver === null || ! $this->hasCatalog()) {
            return null;
        }

        $docType = $screening->document_type->value;
        $policies = $this->activePoliciesFor(
            purposes: [TaskPurpose::Screening->value],
            docType: $docType,
            excludeModelKey: $primary->model,
        );
        if ($policies === []) {
            return null;
        }

        $preferSubscription = AgentHubAsyncGeneration::isSubscriptionCliContext($primary);
        $policies = $this->sortPolicies(
            policies: $policies,
            docType: $docType,
            preferPurpose: TaskPurpose::Screening->value,
            preferSubscription: $preferSubscription,
        );

        $estimatedInputTokens = $metrics !== null ? $metrics->estimatedInputTokens : 4096;
        $pageCount = $metrics !== null ? $metrics->pageCount : 1;

        foreach ($policies as $policy) {
            // Screening всегда работает по текстовому превью (не передаёт сырой PDF).
            $request = new TargetSelectionRequest(
                docType: $docType,
                purpose: $policy->purpose,
                tier: $policy->complexity_tier,
                requiresRawPdfVision: false,
                estimatedInputTokens: min(max(1024, $estimatedInputTokens), 32000),
                pageCount: max(1, $pageCount),
                expectedPrefixReuses: 1,
                isScanned: false,
                spendScopeKey: 'doc_ver:'.$documentVersionId,
            );
            $resolved = $resolver->resolveForCandidatePolicy($request, $policy);
            if (! $resolved instanceof ResolvedExecutionTarget) {
                continue;
            }
            $pinned = AnalysisContextFactory::fromTarget($resolved);
            if ($preferSubscription && ! AgentHubAsyncGeneration::isSubscriptionCliContext($pinned)) {
                continue;
            }

            return $pinned;
        }

        return null;
    }

    public function resolveExtractionEscalation(
        PinnedLlmContext $primary,
        string $docType,
        bool $attachedMode,
        bool $requiresRawPdfVision,
        int $estimatedInputTokens,
        int $pageCount,
        int $documentVersionId,
        bool $requireSubscriptionIfZeroBudget = false,
    ): ?PinnedLlmContext {
        $resolver = $this->resolver();
        if ($resolver === null || ! $this->hasCatalog()) {
            return null;
        }

        $policies = $this->activePoliciesFor(
            purposes: [
                TaskPurpose::Repair->value,
                'extraction',
                TaskPurpose::Rows->value,
                TaskPurpose::AttachedFull->value,
            ],
            docType: $docType,
            excludeModelKey: $primary->model,
            inputMode: $attachedMode ? AnalysisInputMode::AttachedDocumentDialogue->value : null,
        );
        if ($policies === []) {
            return null;
        }

        $preferSubscription = $requireSubscriptionIfZeroBudget || AgentHubAsyncGeneration::isSubscriptionCliContext($primary);
        $policies = $this->sortPolicies(
            policies: $policies,
            docType: $docType,
            preferPurpose: $requireSubscriptionIfZeroBudget ? 'extraction' : TaskPurpose::Repair->value,
            preferSubscription: $preferSubscription,
        );

        foreach ($policies as $policy) {
            $request = new TargetSelectionRequest(
                docType: $docType,
                purpose: $policy->purpose,
                tier: $policy->complexity_tier,
                requiresRawPdfVision: $requiresRawPdfVision,
                estimatedInputTokens: max(0, $estimatedInputTokens),
                pageCount: max(1, $pageCount),
                expectedPrefixReuses: 1,
                isScanned: $requiresRawPdfVision,
                spendScopeKey: 'doc_ver:'.$documentVersionId,
            );
            $resolved = $resolver->resolveForCandidatePolicy($request, $policy);
            if (! $resolved instanceof ResolvedExecutionTarget) {
                continue;
            }
            $pinned = AnalysisContextFactory::fromTarget($resolved);
            if ($attachedMode && $pinned->provider !== 'agenthub') {
                continue;
            }
            if ($requireSubscriptionIfZeroBudget && ! AgentHubAsyncGeneration::isSubscriptionCliContext($pinned)) {
                continue;
            }
            if ($attachedMode) {
                $pinned = $this->withAttachedContractOptions($pinned, $primary);
            }

            return $pinned;
        }

        return null;
    }

    /**
     * @param  list<string>  $purposes
     * @return list<LlmRoutingPolicy>
     */
    private function activePoliciesFor(
        array $purposes,
        string $docType,
        string $excludeModelKey,
        ?string $inputMode = null,
    ): array {
        $query = LlmRoutingPolicy::query()
            ->with(['model', 'pinnedAccount'])
            ->where('is_active', true)
            ->whereIn('purpose', $purposes)
            ->whereIn('scope_key', array_values(array_unique([$docType, 'any'])))
            ->whereHas('model', static function (Builder $modelQuery) use ($excludeModelKey): void {
                $modelQuery->where('is_active', true)
                    ->where('model_key', '<>', $excludeModelKey);
            });

        if ($inputMode !== null) {
            $query->where('input_mode', $inputMode);
        }

        /** @var list<LlmRoutingPolicy> $items */
        $items = $query->orderBy('priority')->orderBy('id')->get()->all();

        return $items;
    }

    /**
     * @param  list<LlmRoutingPolicy>  $policies
     * @return list<LlmRoutingPolicy>
     */
    private function sortPolicies(
        array $policies,
        string $docType,
        string $preferPurpose,
        bool $preferSubscription,
    ): array {
        usort($policies, static function (LlmRoutingPolicy $a, LlmRoutingPolicy $b) use ($docType, $preferPurpose, $preferSubscription): int {
            $aPurposeRank = $a->purpose === $preferPurpose ? 0 : 1;
            $bPurposeRank = $b->purpose === $preferPurpose ? 0 : 1;
            if ($aPurposeRank !== $bPurposeRank) {
                return $aPurposeRank <=> $bPurposeRank;
            }

            $aTier = self::TIER_RANK[$a->complexity_tier] ?? 0;
            $bTier = self::TIER_RANK[$b->complexity_tier] ?? 0;
            if ($aTier !== $bTier) {
                return $bTier <=> $aTier;
            }

            if ($preferSubscription) {
                $aCli = $a->preferred_execution_via === 'agenthub_cli' ? 0 : 1;
                $bCli = $b->preferred_execution_via === 'agenthub_cli' ? 0 : 1;
                if ($aCli !== $bCli) {
                    return $aCli <=> $bCli;
                }
            }

            $aScope = $a->scope_key === $docType ? 0 : 1;
            $bScope = $b->scope_key === $docType ? 0 : 1;
            if ($aScope !== $bScope) {
                return $aScope <=> $bScope;
            }

            if ($a->priority !== $b->priority) {
                return $a->priority <=> $b->priority;
            }

            return $a->id <=> $b->id;
        });

        return $policies;
    }

    private function withAttachedContractOptions(PinnedLlmContext $pinned, PinnedLlmContext $primary): PinnedLlmContext
    {
        if (isset($pinned->options['attached_schema'], $pinned->options['attached_system'], $pinned->options['attached_user'])) {
            return $pinned;
        }

        if (DB::table('llm_prompts')->where('key', 'extraction:attached_full')->where('is_active', true)->exists()) {
            return AnalysisContextFactory::withOptions($pinned, AttachedEstimateContract::snapshot());
        }

        $fallback = [];
        foreach (['attached_schema', 'attached_system', 'attached_user', 'attached_schema_name'] as $key) {
            if (is_string($primary->options[$key] ?? null)) {
                $fallback[$key] = $primary->options[$key];
            }
        }

        return $fallback === [] ? $pinned : AnalysisContextFactory::withOptions($pinned, $fallback);
    }

    private function resolver(): ?SmartTargetResolver
    {
        if ($this->resolver !== null) {
            return $this->resolver;
        }

        $container = Container::getInstance();

        return $container->bound(SmartTargetResolver::class)
            ? $container->make(SmartTargetResolver::class)
            : null;
    }

    private function hasCatalog(): bool
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return false;
        }

        try {
            return DB::table('llm_routing_policies')->where('is_active', true)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
