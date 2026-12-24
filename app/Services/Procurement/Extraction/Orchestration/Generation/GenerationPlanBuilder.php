<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Execution\GenerationRequest;
use App\Dto\Procurement\Ai\Execution\PreparedGeneration;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Procurement\Analysis\Recovery\LogicalRetry;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;

final readonly class GenerationPlanBuilder
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private GeminiInteractions $interactions,
        private GenerationPricing $pricing,
        private GenerationAttachments $attachments,
        private GenerationPrompt $prompts,
    ) {}

    /**
     * @template T of \Spatie\LaravelData\Data
     *
     * @param  GenerationRequest<T>  $request
     */
    public function prepare(
        GenerationRequest $request,
        ExecutionLease $lease,
        PinnedLlmContext $llmContext,
        AnalysisProviderConnection $connection,
        TaskPurpose $purpose,
        TaskPurpose|string $effectiveScope,
        ?string $taskPurpose,
        bool $isGeminiInteractions,
    ): PreparedGeneration {
        $run = $request->run;
        $context = $request->context;
        $isTechSpecProposal = $purpose === TaskPurpose::ExtractTechSpecProposal;
        $routingInputs = $purpose === TaskPurpose::Screening
            ? null
            : $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        // Для ТЗ (03.2) используется строго bounded text без Gemini/OpenAI raw PDF vision.
        $requiresRawPdfVision = ! $isTechSpecProposal
            && $purpose !== TaskPurpose::Screening
            && ($request->requiresRawPdfVisionFlag
                || (($routingInputs['requires_raw_pdf_vision'] ?? false) === true));

        $isolated = $run->usesPositionPlan() && in_array($purpose, [TaskPurpose::Rows, TaskPurpose::Repair], true);
        $previousInteractionId = null;
        $predecessorUsedTokens = null;
        if (! $isolated && ! $isTechSpecProposal && $isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
            $predecessor = $this->interactions->resolveScopedPredecessorInteraction(
                run: $run,
                llmContext: $llmContext,
                lease: $lease,
                purpose: $purpose,
            );
            $previousInteractionId = $predecessor['interaction_id'];
            $predecessorUsedTokens = $predecessor['used_tokens'];
        }

        $targetRange = $this->prompts->resolveTargetRange($run, $purpose, $request->fields);

        // У кандидата на старой основе может не быть координат. Отсутствие
        // среза не должно превращать добор в отправку целого представления.
        if ($isolated && ($run->source === null || $targetRange === null)) {
            throw new OperationDenied('analysis_range_codec_drift');
        }
        [$geminiFiles, $inlineFiles, $capabilities, $actualAttachmentPages, $visionRange] = $this->attachments->prepare(
            $run, $context, $llmContext, $connection, $purpose, $targetRange,
            $isolated, $requiresRawPdfVision, $isGeminiInteractions, $routingInputs['page_count'] ?? 1,
        );

        $user = $this->prompts->compose($run, $context, $purpose, $targetRange, $isolated, $request->fields, $request->ordinal);
        $replayIntentId = $this->mapping->effectiveReplayIntentId($run->id, $lease->workId, $effectiveScope);
        $identity = new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: $request->inputHash->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: $request->ordinal,
            replayIntentId: $replayIntentId,
            taskPurpose: $taskPurpose,
            targetIdentity: $request->targetIdentity,
        );
        if ($taskPurpose !== null && $this->mapping->logicalRequestIdForKey($identity->logicalKey) === null) {
            $legacyIdentity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $request->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $request->ordinal,
                replayIntentId: $replayIntentId,
                taskPurpose: null,
                targetIdentity: $request->targetIdentity,
            );
            if ($this->mapping->logicalRequestIdForKey($legacyIdentity->logicalKey) !== null) {
                $identity = $legacyIdentity;
            }
        }
        $identity = LogicalRetry::forRequest($lease->workId, $identity);
        $generation = new ProviderGenerationInput(
            system: $request->task->prompt,
            user: $user,
            schema: (new ProviderSchemaCompiler)->compile($request->task->schema),
            files: $geminiFiles,
            capabilities: $capabilities,
            purpose: $purpose,
            inlineFiles: $inlineFiles,
        );
        $pricing = $this->pricing->tightenCatalogPricing(
            pricing: $connection->pricing,
            system: $request->task->prompt->content,
            user: $user,
            generation: $generation,
            provider: $llmContext->provider,
            targetRange: $targetRange,
            previousInteractionId: $previousInteractionId,
            routingEstimatedTokens: $routingInputs['estimated_input_tokens'] ?? 0,
            actualAttachmentPages: $actualAttachmentPages,
            predecessorUsedTokens: $predecessorUsedTokens,
            purpose: $purpose,
            fallbackPageCount: $run->source !== null ? $run->source->pageCount : ($routingInputs['page_count'] ?? 1),
        );
        $plan = new ProviderOperationPlan(
            identity: $identity,
            context: $llmContext,
            pricing: $pricing,
            consumerCorrelationId: $lease->workId->value->value,
            generation: $generation,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );

        return new PreparedGeneration(
            plan: $plan,
            targetRange: $targetRange,
            visionRange: $visionRange,
            geminiFiles: $geminiFiles,
            previousInteractionId: $previousInteractionId,
            isolated: $isolated,
            requiresRawPdfVision: $requiresRawPdfVision,
        );
    }
}
