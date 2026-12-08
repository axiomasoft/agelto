<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderCall;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Requests\StructuredTask;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Dto\Llm\Routing\AllTargetsExhausted;
use App\Dto\Llm\Routing\ResolvedExecutionTarget;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\ComplexityTier;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ProviderErrorKind;
use App\Enums\Llm\ReceiptOutcome;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Models\Llm\LlmAccount;
use App\Repositories\Llm\Request\FinancialReservationRepository;
use App\Repositories\Llm\Request\RequestRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Llm\Execution\ProviderGenerationInput;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderTransportOutcome;
use App\Services\Llm\Execution\ReceiptStore;
use App\Services\Llm\Execution\SendClaimResult;
use App\Services\Llm\Execution\StructuredCallExecutor;
use App\Services\Llm\Routing\SmartTargetResolver;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\OpenAiStrictSchemaCompiler;
use App\Services\Llm\Schema\ProviderSchemaCompiler;
use App\Services\Llm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One explicit operation per subrange/reask; recovery never enters the authorization branch. */
final readonly class AnalysisGeneration
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private AnalysisCallCoordinator $coordinator,
        private StructuredCallExecutor $executor,
        private AnalysisProviderConnections $connections,
        private SourceCatalogRepository $targets,
        private AnalysisRepresentation $representation,
        private FinancialReservationRepository $finance,
        private AgentHubAsyncGeneration $agentHub,
        private ?SmartTargetResolver $smartResolver = null,
        private ?ScreeningPreviewBuilder $previewBuilder = null,
    ) {}

    /** @param StructuredTask<ExtractionOutput|PageExtractionOutput> $task */
    public function receipt(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange $range,
        int $ordinal,
        StructuredTask $task,
        ExecutionContext $context,
    ): VerifiedReceipt {
        return $this->operation(
            run: $window->run,
            inputHash: $window->subrangeInputHash($range),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [
                'range' => $range->fields(),
                'estimate_ordinal' => $window->estimateOrdinal,
                'anchors' => $window->sourceAnchors,
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ],
        );
    }

    /** @param StructuredTask<ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult> $task */
    public function screeningReceipt(AnalysisRunSnapshot $run, int $ordinal, StructuredTask $task, ExecutionContext $context): VerifiedReceipt
    {
        return $this->operation(
            run: $run,
            inputHash: $run->screeningInputHash(),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [],
        );
    }

    /** @param StructuredTask<PageDiscoveryOutput> $task */
    public function discoveryReceipt(AnalysisRunSnapshot $run, PageRange $range, int $ordinal, StructuredTask $task, ExecutionContext $context): VerifiedReceipt
    {
        return $this->operation(
            run: $run,
            inputHash: $run->discoveryInputHash($range),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: ['range' => $range->fields()],
        );
    }

    /** @param StructuredTask<ColumnMapperOutput> $task */
    public function columnMapperReceipt(AnalysisRunSnapshot $run, int $ordinal, StructuredTask $task, ExecutionContext $context): VerifiedReceipt
    {
        $this->ensureColumnMapperContextPinned($run);

        return $this->operation(
            run: $run,
            inputHash: $run->columnMapperInputHash(),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: ['task_purpose' => TaskPurpose::ColumnMapper->value],
        );
    }

    /**
     * @template T of \Spatie\LaravelData\Data
     *
     * @param  StructuredTask<T>  $task
     * @param  array<string,mixed>  $fields
     */
    private function operation(
        AnalysisRunSnapshot $run,
        ContentHash $inputHash,
        int $ordinal,
        StructuredTask $task,
        ExecutionContext $context,
        array $fields,
    ): VerifiedReceipt {
        $lease = $context->lease();
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $task->purpose);
        if ($task->purpose !== TaskPurpose::ColumnMapper && $llmContext->provider === 'deterministic' && $llmContext->account === 'native') {
            $llmContext = $this->resolveFallbackContext($run, $lease, $task->purpose);
        }
        $agentHub = $llmContext->provider === 'agenthub';
        $receipt = $agentHub ? $this->agentHub->resume($run, $context, $inputHash)
            : $this->recoveredReceipt(run: $run, inputHash: $inputHash, lease: $lease, purpose: $task->purpose);
        if ($receipt !== null) {
            return $receipt;
        }
        $connection = $this->connections->for($llmContext);
        if ($task->purpose === TaskPurpose::Screening) {
            $text = ($this->previewBuilder ?? new ScreeningPreviewBuilder($this->representation))->buildForRun($run, $context);
        } elseif ($task->purpose === TaskPurpose::ColumnMapper) {
            $text = (new HybridExcelTrack($this->representation))->buildMapperPreviewForRun($run, $context);
        } else {
            $text = $this->representation->text(run: $run, context: $context);
            if ($run->source !== null) {
                $range = match ($task->purpose) {
                    TaskPurpose::Discovery => $fields['range'],
                    TaskPurpose::Rows => $fields['context_range'] ?? $fields['range'] ?? null,
                    default => null,
                };
                if ($range !== null && (! is_array($range) || ! is_int($range['start'] ?? null) || ! is_int($range['end'] ?? null))) {
                    throw new OperationDenied('analysis_range_codec_drift');
                }
                $text = $this->representation->anchored(
                    text: $text,
                    range: $range === null ? null : new PageRange(start: $range['start'], end: $range['end']),
                    coverage: $this->representation->coverage(run: $run),
                );
            }
        }
        $token = substr(hash('sha256', $run->recipe->hash->hex.':'.$run->representationHash->hex), 0, 12);
        $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);
        $user = $document."\n\n".CanonicalJson::encode([...$fields, 'semantic_reask_ordinal' => $ordinal]);
        $identity = new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: $inputHash->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: $ordinal,
            replayIntentId: $this->mapping->effectiveReplayIntentId($run->id, $lease->workId, $task->purpose),
        );
        $generation = new ProviderGenerationInput(
            system: $task->prompt,
            user: $user,
            schema: (new ProviderSchemaCompiler)->compile($task->schema),
            purpose: $task->purpose,
        );
        $pricing = $this->tightenCatalogPricing($connection->pricing, $task->prompt->content, $user, $generation, $llmContext->provider);
        $plan = new ProviderOperationPlan(
            identity: $identity,
            context: $llmContext,
            pricing: $pricing,
            consumerCorrelationId: $lease->workId->value->value,
            generation: $generation,
            documentVersionId: $run->documentVersionId,
        );
        $wire = $this->executor->compileGeneration(plan: $plan, origin: $connection->origin);
        if ($agentHub) {
            $this->agentHub->submit($run, $context, $wire);
        }
        $target = $this->targets->targetForCall(
            platformId: null,
            providerKey: $plan->context->provider,
            capability: 'provider',
            origin: $connection->origin,
        ) ?? throw new OperationDenied('provider_target_missing');
        $period = $connection->periodId !== ''
            ? $connection->periodId
            : $this->finance->currentPeriod(account: $plan->context->account, currency: $plan->pricing->currency);
        $operation = $this->coordinator->authorize(
            lease: $lease,
            runId: $run->id,
            plan: $plan,
            periodId: $period,
            wire: $wire,
        );
        $gate = app()->make(
            abstract: AnalysisProviderSendGate::class,
            parameters: [
                'context' => $context,
                'runId' => $run->id,
                'target' => new ProcessUuid($target->string('id')),
                'profile' => $connection->profile,
                'urlPolicy' => $connection->urlPolicy,
                'apiKey' => $connection->credential(),
            ],
        );
        $executionResult = $this->executor->execute(operation: $operation, wire: $wire, gate: $gate);
        $call = $this->requests->get($operation->physicalCallId);
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            $headers = $executionResult instanceof ProviderTransportOutcome ? $executionResult->headers : [];
            $claimResult = $executionResult instanceof SendClaimResult ? $executionResult : null;
            $this->handleNonSuccessReceipt(
                llmContext: $llmContext,
                purpose: $task->purpose,
                run: $run,
                lease: $lease,
                call: $call,
                receipt: $receipt,
                claimResult: $claimResult,
                headers: $headers,
            );
        }

        $this->confirmSmartResolverLaunch($llmContext);

        return $receipt;
    }

    private function tightenCatalogPricing(
        PricingSnapshot $pricing,
        string $system,
        string $user,
        ProviderGenerationInput $generation,
        string $provider,
    ): PricingSnapshot {
        if (! str_starts_with($pricing->boundEvidence, 'catalog:')) {
            return $pricing;
        }

        $compiledSchema = $provider === 'openai'
            ? (new OpenAiStrictSchemaCompiler)->strictify($generation->schema->definition)
            : $generation->schema->definition;
        $schemaBytes = strlen(CanonicalJson::encode($compiledSchema));
        $framingBytes = 512;

        // Conservative UTF-8 byte-based token bound covers system, user, compiled schema, and framing.
        $tightInputMax = min($pricing->inputMaxTokens, max(4096, strlen($system) + strlen($user) + $schemaBytes + $framingBytes));
        if ($tightInputMax >= $pricing->inputMaxTokens) {
            return $pricing;
        }

        return new PricingSnapshot(
            currency: $pricing->currency,
            version: $pricing->version,
            purpose: $pricing->purpose,
            inputMaxTokens: $tightInputMax,
            outputMaxTokens: $pricing->outputMaxTokens,
            thinkingMaxTokens: $pricing->thinkingMaxTokens,
            thinkingIncludedInOutput: $pricing->thinkingIncludedInOutput,
            inputPerMillion: $pricing->inputPerMillion,
            outputPerMillion: $pricing->outputPerMillion,
            thinkingPerMillion: $pricing->thinkingPerMillion,
            fixedCharge: $pricing->fixedCharge,
            cacheCreateCharge: $pricing->cacheCreateCharge,
            storageTokenHoursMax: $pricing->storageTokenHoursMax,
            storagePerTokenHour: $pricing->storagePerTokenHour,
            boundEvidence: $pricing->boundEvidence,
            validUntil: $pricing->validUntil,
            cachedInputPerMillion: $pricing->cachedInputPerMillion,
            schemaVersion: $pricing->schemaVersion,
            cacheWrite30mPerMillion: $pricing->cacheWrite30mPerMillion,
            cacheWrite12hPerMillion: $pricing->cacheWrite12hPerMillion,
            longContextThresholdTokens: $pricing->longContextThresholdTokens,
            longContextInputMultiplier: $pricing->longContextInputMultiplier,
            longContextOutputMultiplier: $pricing->longContextOutputMultiplier,
            serviceTier: $pricing->serviceTier,
            tierMultiplier: $pricing->tierMultiplier,
            regionalMultiplier: $pricing->regionalMultiplier,
            plannedCacheTtl: $pricing->plannedCacheTtl,
        );
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function handleFailureAndFailover(
        PinnedLlmContext $context,
        TaskPurpose $purpose,
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        ProviderCall $call,
        VerifiedReceipt $receipt,
        array $headers,
    ): void {
        $resolver = $this->resolveSmartResolver();
        $classification = $resolver?->classifyProviderError(
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            headers: $headers,
        );

        if ($classification?->kind === ProviderErrorKind::FileProcessing) {
            $this->consumeSettledIfFinalized($lease, $call);

            throw new OperationDenied(
                'provider_file_processing',
                retryAfterSeconds: max(1, $classification->retryAfterSeconds ?? $receipt->assessment->retryAfterSeconds ?? 30),
            );
        }

        if ($classification?->kind === ProviderErrorKind::ContextLengthExceeded) {
            $this->consumeSettledIfFinalized($lease, $call);

            throw new OperationDenied('context_length_exceeded');
        }

        $account = $this->findCatalogAccount($context);
        if ($resolver === null || $account === null) {
            return;
        }

        $provenSafeFailure = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry
            || ($receipt->assessment->outcome === ReceiptOutcome::BilledError
                && $receipt->assessment->cost !== null
                && bccomp($receipt->assessment->cost, '0', 8) === 0);

        $priorState = $this->mapping->failoverState($lease->workId, $purpose);
        $hopCount = $priorState['hop_count'] ?? 0;
        $excludedIds = array_values(array_unique([...($priorState['excluded_account_ids'] ?? []), $account->id]));
        $maxHops = (new SafeLlmSettings)->routing()['max_failover_hops'];

        $failoverRequest = null;
        if ($provenSafeFailure && $hopCount < $maxHops) {
            $stored = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
            $failoverRequest = new TargetSelectionRequest(
                docType: $stored['doc_type'] ?? 'any',
                purpose: $purpose,
                tier: $stored['tier'] ?? ($purpose === TaskPurpose::Screening ? ComplexityTier::Triage : ComplexityTier::Any),
                requiresRawPdfVision: $stored['requires_raw_pdf_vision'] ?? false,
                estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
                pageCount: $stored['page_count'] ?? 1,
                isScanned: $stored['is_scanned'] ?? false,
                expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? 0,
                preferredMode: $stored['preferred_mode'] ?? null,
                excludedAccountIds: $excludedIds,
                documentVersionId: $run->documentVersionId,
            );
        }

        $failoverOutcome = $resolver->handleProviderFailure(
            account: $account,
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            headers: $headers,
            failoverRequest: $failoverRequest,
        );

        if ($provenSafeFailure && $hopCount >= $maxHops) {
            $this->consumeSettledIfFinalized($lease, $call);

            throw new OperationDenied('max_failover_hops_reached');
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            $this->consumeSettledIfFinalized($lease, $call);
            $this->mapping->persistFailoverState(
                workId: $lease->workId,
                context: SmartTargetResolver::toPinnedContext($failoverOutcome),
                hopCount: $hopCount + 1,
                excludedAccountIds: $excludedIds,
                purpose: $purpose,
            );

            throw new OperationDenied('provider_failover_retry', retryAfterSeconds: 1);
        }

        if ($failoverOutcome instanceof AllTargetsExhausted) {
            $this->consumeSettledIfFinalized($lease, $call);
            $retryAfterSeconds = max(1, $failoverOutcome->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }
    }

    private function consumeSettledIfFinalized(ExecutionLease $lease, ProviderCall $call): void
    {
        $latest = $this->requests->get($call->authorization->physicalCallId);
        if ($latest->receiptHash !== null && $latest->outcome !== 'unknown') {
            $this->coordinator->consumeSettledOperation($lease, $latest->authorization->physicalCallId);
        }
    }

    private function confirmSmartResolverLaunch(PinnedLlmContext $context): void
    {
        $resolver = $this->resolveSmartResolver();
        $account = $this->findCatalogAccount($context);
        if ($resolver === null || $account === null) {
            return;
        }

        $resolver->confirmLaunch($account->label, $context->model);
    }

    private function resolveFallbackContext(
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        TaskPurpose $purpose,
    ): PinnedLlmContext {
        $resolver = $this->resolveSmartResolver();
        if ($resolver === null || ! Schema::hasTable('llm_routing_policies')) {
            throw new OperationDenied('provider_configuration_hold');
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
            documentVersionId: $run->documentVersionId,
        );

        $resolved = $resolver->resolve($request);
        if ($resolved instanceof AllTargetsExhausted) {
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        $pinned = SmartTargetResolver::toPinnedContext($resolved);
        $this->mapping->persistFailoverState(
            workId: $lease->workId,
            context: $pinned,
            hopCount: 0,
            excludedAccountIds: [],
        );

        return $pinned;
    }

    private function resolveSmartResolver(): ?SmartTargetResolver
    {
        if ($this->smartResolver !== null) {
            return $this->smartResolver;
        }

        $container = Container::getInstance();

        return $container->bound(SmartTargetResolver::class)
            ? $container->make(SmartTargetResolver::class)
            : null;
    }

    private function findCatalogAccount(PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db') || ! Schema::hasTable('llm_accounts')) {
            return null;
        }

        if ($context->catalogAccountId !== null && $context->catalogAccountId !== '') {
            $exact = LlmAccount::query()->with('provider')->find($context->catalogAccountId);
            if ($exact !== null) {
                return $exact;
            }
        }

        return LlmAccount::query()
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider);
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function handleNonSuccessReceipt(
        PinnedLlmContext $llmContext,
        TaskPurpose $purpose,
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        ProviderCall $call,
        ?VerifiedReceipt $receipt,
        ?SendClaimResult $claimResult,
        array $headers,
    ): never {
        if ($receipt !== null) {
            $this->handleFailureAndFailover(
                context: $llmContext,
                purpose: $purpose,
                run: $run,
                lease: $lease,
                call: $call,
                receipt: $receipt,
                headers: $headers,
            );
        }
        if (in_array($call->outcome, ['not_sent', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable'], true)) {
            $control = $this->coordinator->pinKnownRetry(lease: $lease, operation: $call->authorization);
            if ($control !== null) {
                throw new OperationDenied($control);
            }
            if ($claimResult !== null) {
                throw new AnalysisSendDenied($claimResult);
            }

            throw new OperationDenied('provider_send_not_sent', retryAfterSeconds: $receipt?->assessment->retryAfterSeconds);
        }
        if ($receipt?->assessment->outcome === ReceiptOutcome::BilledError) {
            app(SmartTargetResolver::class)->handleBilledErrorReceipt($receipt);

            throw new OperationDenied('provider_error_review');
        }

        throw new OperationDenied('provider_result_unknown');
    }

    private function assertPinnedReceiptMatches(ProviderRecoveryPlan|NoProviderRecovery|null $pinned, ProviderCall $call, VerifiedReceipt $receipt): void
    {
        if (! $pinned instanceof ProviderRecoveryPlan) {
            return;
        }
        if ($pinned->physicalCallId->value !== $call->authorization->physicalCallId
            || $pinned->logicalRequestId->value !== $call->authorization->logicalRequestId
            || $pinned->requestEpoch !== $call->authorization->requestEpoch
            || $pinned->receipt?->sha256->hex !== $receipt->hash
            || $pinned->receipt->id->value !== $call->receiptId
            || $pinned->receipt->disk !== $call->receiptDisk
            || $pinned->receipt->key !== $call->receiptUploadKey) {
            throw new OperationDenied('pinned_receipt_drift');
        }
    }

    private function ensureColumnMapperContextPinned(AnalysisRunSnapshot $run): void
    {
        if ($this->mapping->columnMapperContext($run->id) !== null) {
            return;
        }

        if (! Schema::hasTable('llm_routing_policies')) {
            return;
        }

        $prior = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        $docType = $prior['doc_type'] ?? 'estimate';

        $hasActivePolicy = DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::ColumnMapper->value)
            ->whereIn('document_type', [$docType, 'any'])
            ->where('is_active', true)
            ->exists();

        if (! $hasActivePolicy) {
            return;
        }

        $resolver = $this->resolveSmartResolver();
        if ($resolver === null) {
            return;
        }

        $resolved = $resolver->resolve(new TargetSelectionRequest(
            docType: $docType,
            purpose: TaskPurpose::ColumnMapper,
            tier: ComplexityTier::Low,
            requiresRawPdfVision: false,
            estimatedInputTokens: $prior['estimated_input_tokens'] ?? 0,
            pageCount: 1,
            isScanned: false,
            expectedPrefixReuses: 1,
            preferredMode: null,
            documentVersionId: $run->documentVersionId,
        ));

        if ($resolved instanceof AllTargetsExhausted) {
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        $this->mapping->storeColumnMapperContext($run->id, SmartTargetResolver::toPinnedContext($resolved));
    }

    private function recoveredReceipt(AnalysisRunSnapshot $run, ContentHash $inputHash, ExecutionLease $lease, TaskPurpose $purpose): ?VerifiedReceipt
    {
        $pinned = $lease->checkpoint?->providerRecoveryPlan;
        $mapping = $this->mapping->active($lease->workId);
        if ($pinned instanceof ProviderRecoveryPlan && $pinned->mode !== ProviderRecoveryMode::ResumeFromReceipt
            && $pinned->mode !== ProviderRecoveryMode::KnownRetryEligible) {
            throw new OperationDenied('non_generation_recovery');
        }
        if ($mapping !== null) {
            $call = $this->requests->get($mapping->physicalCallId);
            $expectedLlm = $this->mapping->effectiveContext($run, $lease->workId, $purpose);
            if ($mapping->analysisRunId->value !== $run->id->value || $mapping->expectedWorkInputHash->hex !== $lease->inputHash->hex
                || $call->recipeHash !== $run->recipe->hash->hex || $call->context != $expectedLlm
                || $call->inputHash !== $inputHash->hex || $call->purpose !== OperationPurpose::Generate) {
                throw new OperationDenied('provider_receipt_identity_drift');
            }
            $receipt = $this->receipts->inspect($call);
            if ($receipt !== null && $receipt->assessment->outcome === ReceiptOutcome::Success) {
                $this->assertPinnedReceiptMatches($pinned, $call, $receipt);

                return $receipt;
            }
            if ($receipt !== null && $receipt->assessment->outcome === ReceiptOutcome::BilledError) {
                $this->assertPinnedReceiptMatches($pinned, $call, $receipt);
                $this->handleNonSuccessReceipt(
                    llmContext: $expectedLlm,
                    purpose: $purpose,
                    run: $run,
                    lease: $lease,
                    call: $call,
                    receipt: $receipt,
                    claimResult: null,
                    headers: [],
                );
            }
            if ($call->claimed && ! in_array($call->outcome, ['not_sent', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable'], true)) {
                throw new OperationDenied('provider_result_unknown');
            }
        } elseif ($pinned instanceof ProviderRecoveryPlan) {
            throw new OperationDenied('pinned_mapping_missing');
        }

        return null;
    }
}
