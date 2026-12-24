<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\GenerationRequest;
use App\Dto\Procurement\Ai\Execution\InteractionScope;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\ProviderApiSurface;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchCoordinator;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Extraction\Orchestration\Generation\GeminiAssetPreparation;
use App\Services\Procurement\Extraction\Orchestration\Generation\GeminiInteractions;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationAttachments;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationEvents;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationFailureHandler;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPlanBuilder;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPricing;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPrompt;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationReceiptRecovery;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationRouting;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationSourceFiles;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationWireCompiler;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Spatie\LaravelData\Data;

/** One explicit operation per subrange/reask; recovery never enters the authorization branch. */
final readonly class AnalysisGeneration
{
    private GeminiInteractions $interactions;

    private GenerationPricing $pricing;

    private GenerationSourceFiles $files;

    private GeminiAssetPreparation $gemini;

    private GenerationPlanBuilder $plans;

    private GenerationRouting $routing;

    private GenerationEvents $events;

    private GenerationFailureHandler $failures;

    private GenerationReceiptRecovery $recovery;

    private GenerationWireCompiler $wire;

    public function __construct(
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private AnalysisCallCoordinator $coordinator,
        private StructuredCallExecutor $executor,
        private AnalysisProviderConnections $connections,
        private SourceCatalogRepository $targets,
        AnalysisRepresentation $representation,
        private FinancialReservationRepository $finance,
        private AgentHubAsyncGeneration $agentHub,
        ?SmartTargetResolver $smartResolver = null,
        ?ScreeningPreviewBuilder $previewBuilder = null,
        ?PdfPageSlicer $pdfSlicer = null,
        ?AssetRepository $assets = null,
        AnalysisCatalogRepository $catalog = new AnalysisCatalogRepository,
        AnalysisInputRepository $inputs = new AnalysisInputRepository,
        private ?DirectBatchCoordinator $directBatch = null,
        private ?DirectBatchPolicy $directBatchPolicy = null,
        ?AnalysisAttemptJournal $journal = null,
    ) {
        $this->interactions = new GeminiInteractions($mapping, $executor, $catalog);
        $this->pricing = new GenerationPricing($mapping, $connections, $representation);
        $this->files = new GenerationSourceFiles($pdfSlicer, $inputs);
        $this->gemini = new GeminiAssetPreparation(
            $mapping,
            $requests,
            $receipts,
            $coordinator,
            $executor,
            $connections,
            $targets,
            $finance,
            $assets,
            $inputs,
            $this->files,
        );
        $attachments = new GenerationAttachments($catalog, $this->files, $this->gemini);
        $prompts = new GenerationPrompt($representation, $previewBuilder);
        $this->plans = new GenerationPlanBuilder(
            $mapping,
            $this->interactions,
            $this->pricing,
            $attachments,
            $prompts,
        );
        $this->routing = new GenerationRouting($mapping, $smartResolver, $catalog, $inputs);
        $this->events = new GenerationEvents($journal);
        $this->failures = new GenerationFailureHandler(
            $mapping,
            $requests,
            $coordinator,
            $smartResolver,
            $catalog,
            $this->events,
        );
        $this->recovery = new GenerationReceiptRecovery($mapping, $requests, $receipts, $this->failures);
        $this->wire = new GenerationWireCompiler($executor);
    }

    /** @param StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> $task */
    public function receipt(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
        int $ordinal,
        StructuredTask $task,
        ExecutionContext $context,
    ): VerifiedReceipt {
        return $this->operation(new GenerationRequest(
            run: $window->run,
            inputHash: $window->subrangeInputHash($range),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [
                'range' => $range->fields(),
                'estimate_ordinal' => $window->estimateOrdinal,
                'anchors' => $window->anchorsFor($range),
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ],
        ));
    }

    /**
     * @param  StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $task
     * @param  array<string, mixed>  $repairPayload
     */
    public function repairReceipt(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
        int $repairOrdinal,
        StructuredTask $task,
        ExecutionContext $context,
        array $repairPayload,
    ): VerifiedReceipt {
        $targetIdentity = SectionRepairTarget::payloadTargetIdentity($repairPayload);

        return $this->operation(new GenerationRequest(
            run: $window->run,
            inputHash: $window->subrangeInputHash($range, TaskPurpose::Repair, $targetIdentity),
            ordinal: $repairOrdinal,
            task: $task,
            context: $context,
            fields: [
                'range' => $range->fields(),
                'estimate_ordinal' => $window->estimateOrdinal,
                'anchors' => $window->anchorsFor($range),
                'repair_payload' => $repairPayload,
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ],
            taskPurpose: TaskPurpose::fromPurpose($task->purpose)->value,
            targetIdentity: $targetIdentity,
        ));
    }

    /**
     * Computes the priced upper bound (USD, scale 8) for a proposed repair request before sending.
     *
     * @param  StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2>  $task
     * @param  array<string, mixed>  $repairPayload
     */
    public function prepareRepairUpperBound(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
        int $repairOrdinal,
        StructuredTask $task,
        ExecutionContext $context,
        array $repairPayload,
    ): ?string {
        return $this->pricing->prepareRepairUpperBound($window, $range, $repairOrdinal, $task, $context, $repairPayload);
    }

    /** @param StructuredTask<ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult> $task */
    public function screeningReceipt(AnalysisRunSnapshot $run, int $ordinal, StructuredTask $task, ExecutionContext $context): VerifiedReceipt
    {
        return $this->operation(new GenerationRequest(
            run: $run,
            inputHash: $run->screeningInputHash(),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [],
        ));
    }

    /**
     * @param  StructuredTask<ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>  $task
     * @param  array<string, mixed>  $primarySummary
     */
    public function screeningSecondOpinionReceipt(
        AnalysisRunSnapshot $run,
        StructuredTask $task,
        ExecutionContext $context,
        array $primarySummary,
    ): VerifiedReceipt {
        return $this->operation(new GenerationRequest(
            run: $run,
            inputHash: $run->screeningSecondOpinionInputHash(),
            ordinal: 0,
            task: $task,
            context: $context,
            fields: [
                'second_opinion' => true,
                'instruction' => 'Независимая вторая проверка (second_opinion): перепроверь превью документа с нуля, не полагаясь на предварительную оценку.',
                'primary_hypothesis' => $primarySummary,
            ],
            taskPurpose: EscalatedPurpose::ScreeningSecondOpinion->value,
            contextScope: FailoverScope::ScreeningSecondOpinion->value,
        ));
    }

    /** @param StructuredTask<PageDiscoveryOutput> $task */
    public function discoveryReceipt(
        AnalysisRunSnapshot $run,
        PageRange $range,
        int $ordinal,
        StructuredTask $task,
        ExecutionContext $context,
        bool $requiresRawPdfVision = false,
    ): VerifiedReceipt {
        return $this->operation(new GenerationRequest(
            run: $run,
            inputHash: $run->discoveryInputHash($range),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [
                'range' => $range->fields(),
            ],
            requiresRawPdfVisionFlag: $requiresRawPdfVision,
        ));
    }

    /**
     * @param  array{fragments: list<array{id: string, kind: string, is_context_only: bool, text: string}>, coverage: array<string, mixed>}  $manifest
     * @param  StructuredTask<Data>  $task
     */
    public function techSpecProposalReceipt(
        AnalysisRunSnapshot $run,
        array $manifest,
        int $ordinal,
        StructuredTask $task,
        ExecutionContext $context,
    ): VerifiedReceipt {
        return $this->operation(new GenerationRequest(
            run: $run,
            inputHash: $run->techSpecProposalInputHash(),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [
                'task_purpose' => TaskPurpose::ExtractTechSpecProposal->value,
                'document_version_id' => $run->documentVersionId,
                'representation_id' => $run->representationId,
                'fragments' => $manifest['fragments'],
                'coverage' => $manifest['coverage'],
            ],
            requiresRawPdfVisionFlag: false,
            taskPurpose: TaskPurpose::ExtractTechSpecProposal->value,
        ));
    }

    /** @param StructuredTask<ColumnMapperOutput> $task */
    public function columnMapperReceipt(AnalysisRunSnapshot $run, int $ordinal, StructuredTask $task, ExecutionContext $context): VerifiedReceipt
    {
        $this->routing->ensureColumnMapperContextPinned($run);

        return $this->operation(new GenerationRequest(
            run: $run,
            inputHash: $run->columnMapperInputHash(),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: ['task_purpose' => TaskPurpose::ColumnMapper->value],
            taskPurpose: TaskPurpose::ColumnMapper->value,
            contextScope: TaskPurpose::ColumnMapper->value,
        ));
    }

    /**
     * @return ?array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int}
     */
    public function continuationForReceipt(
        AnalysisRunSnapshot $run,
        VerifiedReceipt $receipt,
        WorkId $workId,
        TaskPurpose $purpose,
    ): ?array {
        return $this->interactions->continuationForReceipt($run, $receipt, $workId, $purpose);
    }

    /**
     * @template T of \Spatie\LaravelData\Data
     *
     * @param  GenerationRequest<T>  $request
     */
    private function operation(GenerationRequest $request): VerifiedReceipt
    {
        $run = $request->run;
        $context = $request->context;
        $inputHash = $request->inputHash;
        $contextScope = $request->contextScope;
        $taskPurpose = $request->taskPurpose;
        $lease = $context->lease();
        $purpose = TaskPurpose::fromPurpose($request->task->purpose);
        $effectiveScope = $contextScope ?? $purpose;
        if ($run->usesPositionPlan()) {
            $taskPurpose ??= $purpose->value;
        }
        $journalPurpose = $taskPurpose ?? $purpose->value;
        $this->events->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $hadSandboxAtEntry = $this->events->journal()->hasSandbox($run->id->value);
        try {
            $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $effectiveScope);
            if ($purpose !== TaskPurpose::ColumnMapper && $contextScope === null && $llmContext->provider === 'deterministic' && $llmContext->account === 'native') {
                $llmContext = $this->routing->resolveFallbackContext($run, $lease, $purpose);
            }
        } catch (OperationDenied $denied) {
            if ($hadSandboxAtEntry) {
                $desc = AnalysisSendPolicy::describeFailure($denied);
                $nowIso = gmdate('c');
                $this->events->journal()->recordSafely(
                    analysisRunId: $run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    outcome: $desc['outcome'],
                    stage: $lease->stage->value,
                    purpose: $journalPurpose,
                    startedAt: $nowIso,
                    finishedAt: $nowIso,
                    errorCode: $desc['error_code'],
                    errorSummary: $desc['error_summary'],
                    failoverHop: $this->mapping->failoverState($lease->workId, $effectiveScope)['hop_count'] ?? 0,
                    event: AnalysisAttemptEvent::AttemptDenied->value,
                );
            }

            throw $denied;
        }
        $agentHub = $llmContext->provider === BuiltinProvider::AgentHub->value;
        $trackJournal = $agentHub || $hadSandboxAtEntry;
        $hop = $trackJournal ? ($this->mapping->failoverState($lease->workId, $effectiveScope)['hop_count'] ?? 0) : 0;
        $isGeminiInteractions = $llmContext->provider === BuiltinProvider::Gemini->value
            && ($llmContext->options['api_surface'] ?? null) === ProviderApiSurface::Interactions->value;
        $interactionScope = $purpose === TaskPurpose::Discovery ? InteractionScope::discovery()->value : InteractionScope::work($lease->workId)->value;
        $startedAt = null;
        $directPhysicalCallId = null;

        try {
            $batchReceipt = ($this->directBatch ?? app(DirectBatchCoordinator::class))->resume(
                run: $run,
                execution: $context,
                inputHash: $inputHash,
                purpose: $purpose,
            );
            if ($batchReceipt !== null) {
                return $batchReceipt;
            }
            $receipt = $agentHub ? $this->agentHub->resume($run, $context, $inputHash, $effectiveScope)
                : $this->recovery->recoveredReceipt(run: $run, inputHash: $inputHash, lease: $lease, purpose: $purpose, execution: $context, contextScope: $effectiveScope);
            if ($receipt !== null) {
                if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening && $purpose !== TaskPurpose::ExtractTechSpecProposal) {
                    $this->interactions->restoreInteractionFromReceipt($run, $llmContext, $lease->workId, $purpose, $receipt);
                }
                if (! $agentHub && $hadSandboxAtEntry) {
                    $this->events->recordDirectContextEvent(
                        run: $run,
                        lease: $lease,
                        llmContext: $llmContext,
                        purpose: $purpose->value,
                        outcome: AnalysisAttemptOutcome::Completed->value,
                        physicalCallId: $receipt->call->authorization->physicalCallId,
                        finishedAt: gmdate('c'),
                        failoverHop: $hop,
                        event: AnalysisAttemptEvent::AttemptCompleted->value,
                    );
                }

                return $receipt;
            }
            $connection = $this->connections->for($llmContext);
            $this->connections->assertCatalogEligibleForSend($llmContext);
            $prepared = $this->plans->prepare(
                $request, $lease, $llmContext, $connection, $purpose, $effectiveScope, $taskPurpose, $isGeminiInteractions,
            );
            $plan = $prepared->plan;
            if ($agentHub && $run->usesPositionPlan() && ($prepared->isolated || $prepared->requiresRawPdfVision)) {
                // На AgentHub текст идёт прямо в сообщении. Бинарник допустим
                // только для явно запрошенного vision и только после qpdf.
                $pdf = null;
                if ($prepared->requiresRawPdfVision) {
                    if (! $prepared->visionRange instanceof PageRange) {
                        throw new OperationDenied('raw_pdf_vision_source_unavailable');
                    }
                    $pdf = $this->files->sliceWindowPdf($run->documentVersionId, $prepared->visionRange, null,
                        microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0), $context)
                        ?? throw new OperationDenied('raw_pdf_vision_source_unavailable');
                }
                $this->agentHub->submitWindow($run, $context, $plan, $connection->origin, $effectiveScope, $pdf, $prepared->isolated);
            }
            $wire = $this->wire->compileGenerationWire(
                isGeminiInteractions: $isGeminiInteractions,
                purpose: $purpose,
                plan: $plan,
                origin: $connection->origin,
                geminiFiles: $prepared->geminiFiles,
                // Физически нарезанный PDF начинается с локальной страницы 1.
                targetRange: $prepared->isolated ? null : $prepared->targetRange,
                previousInteractionId: $prepared->previousInteractionId,
            );
            if ($agentHub) {
                $this->agentHub->submit($run, $context, $wire, scope: $effectiveScope);
            }
            $batchPolicy = $this->directBatchPolicy ?? app(DirectBatchPolicy::class);
            if ($batchPolicy->isEligible($wire)) {
                ($this->directBatch ?? app(DirectBatchCoordinator::class))->enqueue(
                    run: $run,
                    execution: $context,
                    plan: $plan,
                    wire: $wire,
                    purpose: $purpose,
                );
            }
            $target = $this->targets->targetForCall(
                platformId: null,
                providerKey: $plan->context->provider,
                capability: 'provider',
                origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
            ) ?? throw new OperationDenied(OperationDenialCode::ProviderTargetMissing->value);
            $period = $connection->periodId !== ''
                ? $connection->periodId
                : $this->finance->currentPeriod(account: $plan->context->account, currency: $plan->pricing->currency);
            $operation = $this->coordinator->authorize(
                lease: $context->lease(),
                runId: $run->id,
                plan: $plan,
                periodId: $period,
                wire: $wire,
                execution: $context,
            );
            $directPhysicalCallId = $operation->physicalCallId;
            if ($hadSandboxAtEntry) {
                $startedAt = gmdate('c');
                $this->events->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $llmContext,
                    purpose: $purpose->value,
                    outcome: AnalysisAttemptOutcome::Started->value,
                    physicalCallId: $directPhysicalCallId,
                    startedAt: $startedAt,
                    failoverHop: $hop,
                    event: AnalysisAttemptEvent::AttemptStarted->value,
                );
            }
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
                $this->failures->handleNonSuccessReceipt(
                    llmContext: $llmContext,
                    purpose: $purpose,
                    run: $run,
                    lease: $context->lease(),
                    call: $call,
                    receipt: $receipt,
                    claimResult: $claimResult,
                    headers: $headers,
                    execution: $context,
                );
            }

            $this->routing->confirmSmartResolverLaunch($llmContext);
            if ($hadSandboxAtEntry) {
                $this->events->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $llmContext,
                    purpose: $purpose->value,
                    outcome: AnalysisAttemptOutcome::Completed->value,
                    physicalCallId: $call->authorization->physicalCallId,
                    startedAt: $startedAt,
                    finishedAt: gmdate('c'),
                    failoverHop: $hop,
                    event: AnalysisAttemptEvent::AttemptCompleted->value,
                );
            }

            if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening && $purpose !== TaskPurpose::ExtractTechSpecProposal) {
                $this->interactions->captureInteraction($receipt, $run, $llmContext, $prepared->previousInteractionId, $interactionScope);
            }

            return $receipt;
        } catch (AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($trackJournal && ! $this->events->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                $desc = AnalysisSendPolicy::describeFailure($failure);
                $this->events->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $llmContext,
                    purpose: $purpose->value,
                    outcome: $desc['outcome'],
                    physicalCallId: $directPhysicalCallId,
                    startedAt: $startedAt ?? gmdate('c'),
                    finishedAt: gmdate('c'),
                    errorCode: $desc['error_code'],
                    errorSummary: $desc['error_summary'],
                    failoverHop: $hop,
                    event: AnalysisAttemptEvent::AttemptFailed->value,
                );
            }

            throw $failure;
        }
    }

    /**
     * Uploads or reuses a Gemini Files API asset (`ACTIVE` state, 48h TTL) using GA `/upload/v1/files`
     * and free Implicit Caching (-95%) ONLY — NEVER creates or refreshes `cachedContents`.
     */
    public function prepareGeminiAssets(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionContext $context,
        ?AnalysisProviderConnection $connection = null,
        bool $requirePdfMagic = false,
        ?int $sliceStart = null,
        ?int $sliceEnd = null,
    ): ?ProviderFileAsset {
        return $this->gemini->prepareGeminiAssets(
            $run,
            $llmContext,
            $context,
            $connection,
            $requirePdfMagic,
            $sliceStart,
            $sliceEnd,
        );
    }
}
