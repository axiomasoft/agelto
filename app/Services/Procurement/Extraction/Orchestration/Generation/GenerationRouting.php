<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRoutingLookup;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Errors\OperationDenied;

final readonly class GenerationRouting
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private ?SmartTargetResolver $smartResolver,
        private AnalysisCatalogRepository $catalog,
        private AnalysisInputRepository $inputs,
    ) {}

    public function confirmSmartResolverLaunch(PinnedLlmContext $context): void
    {
        $resolver = AnalysisRoutingLookup::resolver($this->smartResolver);
        $account = AnalysisRoutingLookup::account($this->catalog, $context);
        if ($resolver === null || $account === null) {
            return;
        }

        $resolver->confirmLaunch($account->label, $context->model);
    }

    public function resolveFallbackContext(
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        TaskPurpose $purpose,
    ): PinnedLlmContext {
        $resolver = AnalysisRoutingLookup::resolver($this->smartResolver);
        if ($resolver === null) {
            throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
        }

        $stored = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        $request = new TargetSelectionRequest(
            docType: $stored['doc_type'] ?? 'any',
            purpose: $purpose,
            tier: $stored['tier'] ?? ($purpose === TaskPurpose::Screening ? ComplexityTier::Triage : ComplexityTier::Any),
            requiresRawPdfVision: $stored['requires_raw_pdf_vision'] ?? false,
            estimatedInputTokens: $stored['estimated_input_tokens'] ?? 4096,
            pageCount: $stored['page_count'] ?? 1,
            isScanned: $stored['is_scanned'] ?? false,
            expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? 1,
            preferredMode: $stored['preferred_mode'] ?? null,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );

        $resolved = $resolver->resolve($request);
        if ($resolved instanceof AllTargetsExhausted) {
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied(OperationDenialCode::LlmAllRoutesExhausted->value, retryAfterSeconds: $retryAfterSeconds);
        }

        $pinned = AnalysisContextFactory::fromTarget($resolved);
        $this->mapping->persistFailoverState(
            workId: $lease->workId,
            context: $pinned,
            hopCount: 0,
            excludedAccountIds: [],
        );

        return $pinned;
    }

    public function ensureColumnMapperContextPinned(AnalysisRunSnapshot $run): void
    {
        if ($this->mapping->columnMapperContext($run->id) !== null) {
            return;
        }

        $prior = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        $runMeta = null;
        if ($prior === null
            || $prior['doc_type'] === 'any'
            || ! in_array($prior['tier'], [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true)) {
            $runMeta = $this->inputs->screeningMetadata($run->id->value);
        }

        $runDocType = $runMeta?->nullableString('doc_type');
        $docType = match (true) {
            $prior !== null && $prior['doc_type'] !== 'any' => $prior['doc_type'],
            $runDocType !== null && $runDocType !== '' && $runDocType !== 'any' => $runDocType,
            default => 'estimate',
        };

        $runTierValue = $runMeta?->nullableString('complexity_tier') ?? $runMeta?->nullableString('result_tier');
        $resolvedTier = match (true) {
            $prior !== null && in_array($prior['tier'], [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true) => $prior['tier'],
            $runTierValue !== null => ComplexityTier::tryFrom($runTierValue) ?? ComplexityTier::Low,
            default => ComplexityTier::Low,
        };
        if (! in_array($resolvedTier, [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true)) {
            $resolvedTier = ComplexityTier::Low;
        }

        $mapperRequest = new TargetSelectionRequest(
            docType: $docType,
            purpose: TaskPurpose::ColumnMapper,
            tier: $resolvedTier,
            requiresRawPdfVision: false,
            estimatedInputTokens: $prior['estimated_input_tokens'] ?? 0,
            pageCount: 1,
            isScanned: false,
            expectedPrefixReuses: 1,
            preferredMode: null,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );

        if ($prior === null
            || $prior['doc_type'] === 'any'
            || ! in_array($prior['tier'], [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true)) {
            $this->mapping->storeDocumentRoutingInputs($run->documentVersionId, $mapperRequest);
        }

        $hasActivePolicy = $this->catalog->hasColumnMapperPolicy($docType, $resolvedTier);

        if (! $hasActivePolicy) {
            throw new OperationDenied(OperationDenialCode::ColumnMapperRouteMissing->value);
        }

        $resolver = AnalysisRoutingLookup::resolver($this->smartResolver);
        if ($resolver === null) {
            return;
        }

        $resolved = $resolver->resolve($mapperRequest);

        if ($resolved instanceof AllTargetsExhausted) {
            if (($resolved->diagnostics['policy_count'] ?? null) === 0) {
                throw new OperationDenied(OperationDenialCode::ColumnMapperRouteMissing->value);
            }
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied(OperationDenialCode::LlmAllRoutesExhausted->value, retryAfterSeconds: $retryAfterSeconds);
        }

        $this->mapping->storeColumnMapperContext($run->id, AnalysisContextFactory::fromTarget($resolved));
    }
}
