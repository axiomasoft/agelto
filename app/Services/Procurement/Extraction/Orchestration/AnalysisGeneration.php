<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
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
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Batch\DirectBatchCoordinator;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Providers\GeminiAssetClient;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\GeminiInteractionsClient;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Storage;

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
        private ?PdfPageSlicer $pdfSlicer = null,
        private ?AssetRepository $assets = null,
        private AnalysisCatalogRepository $catalog = new AnalysisCatalogRepository,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
        private ?DirectBatchCoordinator $directBatch = null,
        private ?DirectBatchPolicy $directBatchPolicy = null,
        private ?AnalysisAttemptJournal $journal = null,
    ) {}

    /** @param StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> $task */
    public function receipt(
        AnalysisWindowSnapshot $window,
        RowRange|PageRange|PositionRange $range,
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
                'anchors' => $window->anchorsFor($range),
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ],
        );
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

        return $this->operation(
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
        );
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
        try {
            $lease = $context->lease();
            $purpose = TaskPurpose::fromPurpose($task->purpose);
            $llmContext = $this->mapping->effectiveContext($window->run, $lease->workId, $purpose);
            $connection = $this->connections->for($llmContext);
            $fields = [
                'range' => $range->fields(),
                'estimate_ordinal' => $window->estimateOrdinal,
                'anchors' => $window->anchorsFor($range),
                'repair_payload' => $repairPayload,
                ...($window->range instanceof PageRange ? ['context_range' => $window->range->fields()] : []),
            ];
            $text = $this->representation->text(run: $window->run, context: $context);
            if ($window->run->source !== null) {
                $coverage = $this->representation->coverage(run: $window->run);
                $text = match (true) {
                    $range instanceof PositionRange => $this->representation->positionSlice($text, $coverage, $window->run->source, $range),
                    $range instanceof RowRange => $this->representation->gridSlice($text, $window->run->source, $range),
                    default => $this->representation->anchored(text: $text, range: $range, coverage: $coverage, size: $window->run->source->logicalPageLines),
                };
            }
            $token = substr(hash('sha256', $window->run->recipe->hash->hex.':'.$window->run->representationHash->hex), 0, 12);
            $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);
            $user = $document."\n\n".CanonicalJson::encode([...$fields, 'semantic_reask_ordinal' => $repairOrdinal]);
            $generation = new ProviderGenerationInput(
                system: $task->prompt,
                user: $user,
                schema: (new ProviderSchemaCompiler)->compile($task->schema),
                files: [],
                capabilities: null,
                purpose: $task->purpose,
                inlineFiles: [],
            );
            $pricing = $this->tightenCatalogPricing($connection->pricing, $task->prompt->content, $user, $generation, $llmContext->provider);

            return $pricing->upperBound;
        } catch (\Throwable) {
            return null;
        }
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
        return $this->operation(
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
            taskPurpose: 'screening:second_opinion',
            contextScope: 'screening_second_opinion',
        );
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
        return $this->operation(
            run: $run,
            inputHash: $run->discoveryInputHash($range),
            ordinal: $ordinal,
            task: $task,
            context: $context,
            fields: [
                'range' => $range->fields(),
            ],
            requiresRawPdfVisionFlag: $requiresRawPdfVision,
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
            taskPurpose: TaskPurpose::ColumnMapper->value,
            contextScope: TaskPurpose::ColumnMapper->value,
        );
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
        if ($purpose === TaskPurpose::Screening) {
            return null;
        }
        $context = $receipt->call->context;
        if ($context->provider !== 'gemini' || ($context->options['api_surface'] ?? null) !== 'interactions') {
            return null;
        }

        $physicalCallId = $receipt->call->authorization->physicalCallId;
        $record = $this->mapping->callInteraction($physicalCallId);
        if ($record === null) {
            $this->restoreInteractionFromReceipt($run, $context, $workId, $purpose, $receipt);
            $record = $this->mapping->callInteraction($physicalCallId);
        }
        if ($record === null) {
            return null;
        }

        return [
            'account' => $record['account'],
            'catalog_account_id' => $record['catalog_account_id'],
            'model' => $record['model'],
            'predecessor_id' => $record['predecessor_id'],
            'interaction_id' => $record['interaction_id'],
            'document_bearing' => $record['document_bearing'],
            'scope' => $record['scope'],
            'used_tokens' => $record['used_tokens'],
        ];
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
        bool $requiresRawPdfVisionFlag = false,
        ?string $taskPurpose = null,
        ?string $targetIdentity = null,
        ?string $contextScope = null,
    ): VerifiedReceipt {
        $lease = $context->lease();
        $purpose = TaskPurpose::fromPurpose($task->purpose);
        $effectiveScope = $contextScope ?? $purpose;
        if ($run->usesPositionPlan()) {
            $taskPurpose ??= $purpose->value;
        }
        $journalPurpose = $taskPurpose ?? $purpose->value;
        $this->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $hadSandboxAtEntry = $this->journal()->hasSandbox($run->id->value);
        try {
            $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $effectiveScope);
            if ($purpose !== TaskPurpose::ColumnMapper && $contextScope === null && $llmContext->provider === 'deterministic' && $llmContext->account === 'native') {
                $llmContext = $this->resolveFallbackContext($run, $lease, $purpose);
            }
        } catch (OperationDenied $denied) {
            if ($hadSandboxAtEntry) {
                $desc = AnalysisSendPolicy::describeFailure($denied);
                $nowIso = gmdate('c');
                $this->journal()->recordSafely(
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
                    event: 'attempt_denied',
                );
            }

            throw $denied;
        }
        $agentHub = $llmContext->provider === 'agenthub';
        $trackJournal = $agentHub || $hadSandboxAtEntry;
        $hop = $trackJournal ? ($this->mapping->failoverState($lease->workId, $effectiveScope)['hop_count'] ?? 0) : 0;
        $isGeminiInteractions = $llmContext->provider === 'gemini'
            && ($llmContext->options['api_surface'] ?? null) === 'interactions';
        $interactionScope = $purpose === TaskPurpose::Discovery ? 'discovery' : 'work:'.$lease->workId->value->value;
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
                : $this->recoveredReceipt(run: $run, inputHash: $inputHash, lease: $lease, purpose: $purpose, execution: $context, contextScope: $effectiveScope);
            if ($receipt !== null) {
                if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
                    $this->restoreInteractionFromReceipt($run, $llmContext, $lease->workId, $purpose, $receipt);
                }
                if (! $agentHub && $hadSandboxAtEntry) {
                    $this->recordDirectContextEvent(
                        run: $run,
                        lease: $lease,
                        llmContext: $llmContext,
                        purpose: $purpose->value,
                        outcome: 'completed',
                        physicalCallId: $receipt->call->authorization->physicalCallId,
                        finishedAt: gmdate('c'),
                        failoverHop: $hop,
                        event: 'attempt_completed',
                    );
                }

                return $receipt;
            }
            $connection = $this->connections->for($llmContext);
            $this->connections->assertCatalogEligibleForSend($llmContext);
            $routingInputs = $purpose === TaskPurpose::Screening
                ? null
                : $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
            $requiresRawPdfVision = $purpose !== TaskPurpose::Screening
                && ($requiresRawPdfVisionFlag
                    || (($routingInputs['requires_raw_pdf_vision'] ?? false) === true));

            $isolated = $run->usesPositionPlan() && in_array($purpose, [TaskPurpose::Rows, TaskPurpose::Repair], true);
            $previousInteractionId = null;
            $predecessorUsedTokens = null;
            if (! $isolated && $isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
                $predecessor = $this->resolveScopedPredecessorInteraction(
                    run: $run,
                    llmContext: $llmContext,
                    lease: $lease,
                    purpose: $purpose,
                );
                $previousInteractionId = $predecessor['interaction_id'];
                $predecessorUsedTokens = $predecessor['used_tokens'];
            }

            $targetRange = $this->resolveTargetRange($run, $purpose, $fields);

            // У кандидата на старой основе может не быть координат. Отсутствие
            // среза не должно превращать добор в отправку целого представления.
            if ($isolated && ($run->source === null || $targetRange === null)) {
                throw new OperationDenied('analysis_range_codec_drift');
            }
            $visionRange = $targetRange;
            if ($targetRange instanceof PositionRange && $requiresRawPdfVision) {
                $owned = $run->source?->positionAnchors($targetRange) ?? throw new OperationDenied('raw_pdf_vision_source_unavailable');
                $visionRange = new PageRange(min($owned), max($owned) + 1);
            }
            $geminiFiles = [];
            $geminiCapabilities = null;
            $actualAttachmentPages = null;
            if ($llmContext->provider === 'gemini' && $purpose !== TaskPurpose::Screening) {
                if (($isGeminiInteractions && ! $run->usesPositionPlan()) || $requiresRawPdfVision) {
                    $geminiCapabilities = $this->geminiCapabilities(
                        $llmContext,
                        $isGeminiInteractions ? 'interactions' : 'generateContent',
                    );
                    $sliceStart = null;
                    $sliceEnd = null;
                    if (! $isGeminiInteractions || $isolated) {
                        if ($visionRange instanceof RowRange) {
                            throw new OperationDenied('gemini_page_capable_route_required');
                        }
                        if ($visionRange instanceof PageRange) {
                            $zeroStart = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                                ? $visionRange->start - 1
                                : $visionRange->start;
                            $sliceStart = max(1, $zeroStart + 1);
                            $sliceEnd = max($sliceStart, $visionRange->end);
                            $slicePages = $sliceEnd - $sliceStart + 1;
                            if ($slicePages > 120) {
                                throw new OperationDenied('gemini_page_capable_route_required');
                            }
                            if ($run->source !== null && $sliceStart === 1 && $sliceEnd === $run->source->pageCount) {
                                $sliceStart = null;
                                $sliceEnd = null;
                            }
                            $actualAttachmentPages = $slicePages;
                        } else {
                            $wholePages = $run->source !== null ? $run->source->pageCount : max(1, $routingInputs['page_count'] ?? 1);
                            if ($wholePages > 120) {
                                throw new OperationDenied('gemini_page_capable_route_required');
                            }
                            $actualAttachmentPages = $wholePages;
                        }
                    } elseif ($requiresRawPdfVision && $visionRange instanceof RowRange) {
                        throw new OperationDenied('gemini_page_capable_route_required');
                    }

                    $uploaded = $this->prepareGeminiAssets(
                        run: $run,
                        llmContext: $llmContext,
                        context: $context,
                        connection: $connection,
                        requirePdfMagic: $requiresRawPdfVision,
                        sliceStart: $sliceStart,
                        sliceEnd: $sliceEnd,
                    );
                    if ($uploaded !== null) {
                        $geminiFiles = [$uploaded];
                        if ($isGeminiInteractions && $uploaded->key->mime === 'application/pdf') {
                            if ($visionRange instanceof PageRange) {
                                $contextStart = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                                    ? $visionRange->start - 1
                                    : $visionRange->start;
                                $actualAttachmentPages = max(1, $visionRange->end - $contextStart);
                            } else {
                                $actualAttachmentPages = $run->source !== null ? $run->source->pageCount : max(1, $routingInputs['page_count'] ?? 1);
                            }
                        }
                    } elseif ($requiresRawPdfVision) {
                        throw new OperationDenied('raw_pdf_vision_source_unavailable');
                    }
                }
            }

            $inlineFiles = [];
            $openAiCapabilities = null;
            if ($llmContext->provider === 'openai') {
                $openAiCapabilities = $this->openAiCapabilities($llmContext);
                if ($purpose !== TaskPurpose::Screening
                    && $requiresRawPdfVision
                    && $visionRange instanceof PageRange) {
                    $contextPage = ! $isolated && $purpose === TaskPurpose::Rows && $visionRange->start > 0
                        ? $visionRange->start - 1
                        : null;
                    $zeroStart = $contextPage !== null ? min($visionRange->start, $contextPage) : $visionRange->start;
                    $actualAttachmentPages = max(1, $visionRange->end - $zeroStart);
                    $deadlineAt = microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0);
                    $inlineAttachment = $this->sliceWindowPdf(
                        documentVersionId: $run->documentVersionId,
                        range: $visionRange,
                        contextPage: $contextPage,
                        deadlineAt: $deadlineAt,
                        execution: $context,
                    );
                    if ($inlineAttachment === null) {
                        throw new OperationDenied('raw_pdf_vision_source_unavailable');
                    }
                    $inlineFiles[] = $inlineAttachment;
                } elseif ($purpose !== TaskPurpose::Screening && $requiresRawPdfVision) {
                    throw new OperationDenied('raw_pdf_vision_source_unavailable');
                }
            }

            if ($purpose === TaskPurpose::Screening) {
                $text = ($this->previewBuilder ?? new ScreeningPreviewBuilder($this->representation))->buildForRun($run, $context);
            } elseif ($purpose === TaskPurpose::ColumnMapper) {
                $text = (new HybridExcelTrack($this->representation))->buildMapperPreviewForRun($run, $context);
            } else {
                $text = $this->representation->text(run: $run, context: $context);
                if ($run->source !== null) {
                    $coverage = $this->representation->coverage(run: $run);
                    $anchoredTarget = match (true) {
                        $targetRange instanceof PositionRange => $this->representation->positionSlice($text, $coverage, $run->source, $targetRange),
                        $targetRange instanceof RowRange => $this->representation->gridSlice($text, $run->source, $targetRange),
                        default => $this->representation->anchored(
                            text: $text,
                            range: $targetRange instanceof PageRange ? $targetRange : null,
                            coverage: $coverage,
                            size: $run->source->logicalPageLines,
                        ),
                    };
                    $text = ! $isolated && $purpose === TaskPurpose::Rows && $targetRange instanceof PageRange && $targetRange->start > 0
                        ? $this->prependReadOnlyContextPage($text, $targetRange->start - 1, $coverage, $anchoredTarget)
                        : $anchoredTarget;
                }
            }
            $token = substr(hash('sha256', $run->recipe->hash->hex.':'.$run->representationHash->hex), 0, 12);
            $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);
            $user = $document."\n\n".CanonicalJson::encode([...$fields, 'semantic_reask_ordinal' => $ordinal]);
            if ($targetRange instanceof PositionRange) {
                $user .= "\nИзвлеки только позиции целевого диапазона [pos:k] и их итоги. read_only — только контекст. Используй source_anchor page:P:line:L и row_index из строки позиции. covered_pages — индексы страниц среза. Общие итоги не обязательны.";
            }
            $replayIntentId = $this->mapping->effectiveReplayIntentId($run->id, $lease->workId, $effectiveScope);
            $identity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $ordinal,
                replayIntentId: $replayIntentId,
                taskPurpose: $taskPurpose,
                targetIdentity: $targetIdentity,
            );
            if ($taskPurpose !== null && $this->mapping->logicalRequestIdForKey($identity->logicalKey) === null) {
                $legacyIdentity = new RequestIdentity(
                    recipeHash: $run->recipe->hash->hex,
                    inputHash: $inputHash->hex,
                    purpose: OperationPurpose::Generate,
                    semanticReaskOrdinal: $ordinal,
                    replayIntentId: $replayIntentId,
                    taskPurpose: null,
                    targetIdentity: $targetIdentity,
                );
                if ($this->mapping->logicalRequestIdForKey($legacyIdentity->logicalKey) !== null) {
                    $identity = $legacyIdentity;
                }
            }
            $generation = new ProviderGenerationInput(
                system: $task->prompt,
                user: $user,
                schema: (new ProviderSchemaCompiler)->compile($task->schema),
                files: $geminiFiles,
                capabilities: $geminiCapabilities ?? $openAiCapabilities,
                purpose: $purpose,
                inlineFiles: $inlineFiles,
            );
            $pricing = $this->tightenCatalogPricing(
                pricing: $connection->pricing,
                system: $task->prompt->content,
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
                spendScopeKey: 'doc_ver:'.$run->documentVersionId,
            );
            if ($agentHub && $run->usesPositionPlan() && ($isolated || $requiresRawPdfVision)) {
                // На AgentHub текст идёт прямо в сообщении. Бинарник допустим
                // только для явно запрошенного vision и только после qpdf.
                $pdf = null;
                if ($requiresRawPdfVision) {
                    if (! $visionRange instanceof PageRange) {
                        throw new OperationDenied('raw_pdf_vision_source_unavailable');
                    }
                    $pdf = $this->sliceWindowPdf($run->documentVersionId, $visionRange, null,
                        microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0), $context)
                        ?? throw new OperationDenied('raw_pdf_vision_source_unavailable');
                }
                $this->agentHub->submitWindow($run, $context, $plan, $connection->origin, $effectiveScope, $pdf, $isolated);
            }
            $wire = $this->compileGenerationWire(
                isGeminiInteractions: $isGeminiInteractions,
                purpose: $purpose,
                plan: $plan,
                origin: $connection->origin,
                geminiFiles: $geminiFiles,
                // Физически нарезанный PDF начинается с локальной страницы 1.
                targetRange: $isolated ? null : $targetRange,
                previousInteractionId: $previousInteractionId,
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
            ) ?? throw new OperationDenied('provider_target_missing');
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
                $this->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $llmContext,
                    purpose: $purpose->value,
                    outcome: 'started',
                    physicalCallId: $directPhysicalCallId,
                    startedAt: $startedAt,
                    failoverHop: $hop,
                    event: 'attempt_started',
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
                $this->handleNonSuccessReceipt(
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

            $this->confirmSmartResolverLaunch($llmContext);
            if ($hadSandboxAtEntry) {
                $this->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $llmContext,
                    purpose: $purpose->value,
                    outcome: 'completed',
                    physicalCallId: $call->authorization->physicalCallId,
                    startedAt: $startedAt,
                    finishedAt: gmdate('c'),
                    failoverHop: $hop,
                    event: 'attempt_completed',
                );
            }

            if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
                try {
                    $decoded = $this->executor->decodeGeneration($receipt);
                    if ($decoded->interactionId !== null) {
                        $this->mapping->storeCallInteraction(
                            physicalCallId: $receipt->call->authorization->physicalCallId,
                            runId: $run->id,
                            interactionId: $decoded->interactionId,
                            account: $llmContext->account,
                            catalogAccountId: $llmContext->catalogAccountId,
                            model: $llmContext->model,
                            predecessorId: $previousInteractionId,
                            scope: $interactionScope,
                            documentBearing: true,
                            usedTokens: $this->receiptUsedTokens($receipt),
                        );
                    }
                } catch (\Throwable) {
                    // Interaction ID capture is best-effort for multi-turn chaining; never fail a valid receipt.
                }
            }

            return $receipt;
        } catch (AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($trackJournal && ! $this->journal()->hasRecordedFailure($run->id->value, $lease->attemptId->value)) {
                $desc = AnalysisSendPolicy::describeFailure($failure);
                $this->recordDirectContextEvent(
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
                    event: 'attempt_failed',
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
        if ($llmContext->provider !== 'gemini') {
            return null;
        }
        if (GeminiGenerateContentClient::isGemini4($llmContext->model) && $llmContext->apiVersion !== 'v1') {
            throw new OperationDenied('gemini4_requires_ga_v1');
        }

        $blob = $this->inputs->sourceBlob($run->documentVersionId);
        if ($blob === null) {
            return null;
        }

        $mime = $this->assetMimeForFilename($blob->string('filename'));
        if ($mime === null) {
            return null;
        }
        if ($sliceStart !== null && $mime !== 'application/pdf') {
            return null;
        }

        $sizeBytes = $blob->int('size_bytes');
        if ($sizeBytes < 1 || ($sliceStart === null && $sizeBytes > ProviderCapabilities::MAX_ALLOWED_FILE_BYTES)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }

        $connection ??= $this->connections->for($llmContext);
        $uploadCapabilities = $this->geminiCapabilities($llmContext, 'generateContent');
        $assetRepo = $this->resolveAssetRepository();

        $sliceBytes = null;
        $contentHash = $blob->string('blob_hash');
        if ($sliceStart !== null && $sliceEnd !== null) {
            TransactionGuard::forbidActive('Gemini PDF slice object read');
            $deadlineAt = microtime(true) + max(1.0, $context->remainingSlice()->milliseconds / 1000.0);
            $sliceBytes = $this->slicePdfBytesForWindow(
                disk: $blob->string('disk'),
                objectKey: $blob->string('object_key'),
                expectedHash: $blob->string('blob_hash'),
                sliceStart: $sliceStart,
                sliceEnd: $sliceEnd,
                maxBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
                deadlineAt: $deadlineAt,
                execution: $context,
            );
            if ($sliceBytes === null) {
                return null;
            }
            $contentHash = hash('sha256', $sliceBytes);
        }

        $fileKey = new FileAssetKey($llmContext, $contentHash, $mime);

        $existing = $assetRepo->findFile($fileKey);
        if ($existing !== null && $existing->usable()) {
            return $existing;
        }

        $lease = $context->lease();
        $target = $this->targets->targetForCall(
            platformId: null,
            providerKey: $llmContext->provider,
            capability: 'provider',
            origin: CanonicalOrigin::fromUrl($connection->origin)->value(),
        ) ?? throw new OperationDenied('provider_target_missing');
        $period = $connection->periodId !== ''
            ? $connection->periodId
            : $this->finance->currentPeriod(account: $llmContext->account, currency: $connection->pricing->currency);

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
        $client = new GeminiAssetClient($connection->origin);

        if ($existing !== null && $existing->state === 'PROCESSING') {
            $pollOrdinal = $this->mapping->filePollOrdinal($run->id, $lease->workId, $fileKey->hash);
            if ($pollOrdinal >= 10) {
                throw new OperationDenied('file_asset_unavailable');
            }
            $resource = 'files/'.basename($existing->uri);
            $replayIntent = $this->mapping->filePollReplayIntentId($run->id, $lease->workId, $fileKey->hash, $pollOrdinal);
            $lookupPlan = $this->assetOperationPlan($run, $llmContext, $lease, $connection, OperationPurpose::Lookup, $fileKey->hash, $replayIntent);
            $lookupWire = $client->lookup($lookupPlan, $uploadCapabilities, $fileKey, $resource);
            $refreshed = $this->executeAssetWire(
                lease: $context->lease(),
                run: $run,
                plan: $lookupPlan,
                periodId: $period,
                wire: $lookupWire,
                gate: $gate,
                pollFileKeyHash: $fileKey->hash,
                completedPollOrdinal: $pollOrdinal,
                execution: $context,
            );
            if ($refreshed->usable()) {
                return $refreshed;
            }

            throw new OperationDenied('provider_file_processing', retryAfterSeconds: 3);
        }

        if ($sliceBytes === null) {
            TransactionGuard::forbidActive('Gemini Files API object read');
            $disk = $blob->string('disk');
            $objectKey = $blob->string('object_key');
            $sliceBytes = $this->streamVerifiedBlobBytes(
                disk: $disk,
                objectKey: $objectKey,
                expectedHash: $blob->string('blob_hash'),
                requirePdfMagic: $requirePdfMagic && $mime === 'application/pdf',
                execution: $context,
            );
            if ($sliceBytes === null) {
                return null;
            }
        }

        $uploadPlan = $this->assetOperationPlan($run, $llmContext, $lease, $connection, OperationPurpose::FileUpload, $fileKey->hash);
        $uploadWire = $client->upload($uploadPlan, $uploadCapabilities, $fileKey, $sliceBytes);
        $stored = $this->executeAssetWire(
            lease: $context->lease(),
            run: $run,
            plan: $uploadPlan,
            periodId: $period,
            wire: $uploadWire,
            gate: $gate,
            pollFileKeyHash: $fileKey->hash,
            completedPollOrdinal: null,
            execution: $context,
        );
        if ($stored->usable()) {
            return $stored;
        }
        if ($stored->state === 'PROCESSING') {
            throw new OperationDenied('provider_file_processing', retryAfterSeconds: 3);
        }

        throw new OperationDenied('file_asset_unavailable');
    }

    private function executeAssetWire(
        ExecutionLease $lease,
        AnalysisRunSnapshot $run,
        ProviderOperationPlan $plan,
        string $periodId,
        ProviderWireRequest $wire,
        AnalysisProviderSendGate $gate,
        string $pollFileKeyHash,
        ?int $completedPollOrdinal,
        ?ExecutionContext $execution = null,
    ): ProviderFileAsset {
        $operation = $this->coordinator->authorize(
            lease: $lease,
            runId: $run->id,
            plan: $plan,
            periodId: $periodId,
            wire: $wire,
            execution: $execution,
        );
        $executionResult = $this->executor->execute(operation: $operation, wire: $wire, gate: $gate, deferAssetRestore: true);
        $call = $this->requests->get($operation->physicalCallId);
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            if ($executionResult instanceof SendClaimResult) {
                throw new AnalysisSendDenied($executionResult);
            }

            throw new OperationDenied('provider_send_not_sent', retryAfterSeconds: $receipt?->assessment->retryAfterSeconds);
        }

        $asset = $this->coordinator->settleFileAssetOperation(
            lease: $execution?->lease() ?? $lease,
            call: $call,
            receipt: $receipt,
            assetManager: app(ProviderAssetManager::class),
            runId: $run->id,
            pollFileKeyHash: $pollFileKeyHash,
            completedPollOrdinal: $completedPollOrdinal,
            execution: $execution,
        );
        if (! $asset instanceof ProviderFileAsset) {
            throw new OperationDenied('file_asset_unavailable');
        }

        return $asset;
    }

    private function assetOperationPlan(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionLease $lease,
        AnalysisProviderConnection $connection,
        OperationPurpose $purpose,
        string $inputHash,
        ?string $replayIntentOverride = null,
    ): ProviderOperationPlan {
        $pinnedMaxOutput = is_int($llmContext->options['max_output_tokens'] ?? null)
            ? max(4096, $llmContext->options['max_output_tokens'])
            : 4096;
        $pricing = new PricingSnapshot(
            currency: $connection->pricing->currency,
            version: $connection->pricing->version,
            purpose: $purpose,
            inputMaxTokens: 0,
            outputMaxTokens: max($pinnedMaxOutput, $connection->pricing->outputMaxTokens),
            thinkingMaxTokens: 0,
            thinkingIncludedInOutput: true,
            inputPerMillion: 0,
            outputPerMillion: 0,
            thinkingPerMillion: 0,
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'gemini4:files_api_free_storage',
            validUntil: $connection->pricing->validUntil,
        );

        return new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $inputHash,
                purpose: $purpose,
                semanticReaskOrdinal: 0,
                replayIntentId: $replayIntentOverride ?? $this->mapping->effectiveReplayIntentId($run->id, $lease->workId),
            ),
            context: $llmContext,
            pricing: $pricing,
            consumerCorrelationId: $lease->workId->value->value,
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );
    }

    private function geminiCapabilities(PinnedLlmContext $context, string $apiSurface): ProviderCapabilities
    {
        return new ProviderCapabilities(
            context: $context,
            apiSurface: $apiSurface,
            version: 'catalog/2',
            validUntil: gmdate('c', time() + 86400),
            files: true,
            explicitCache: false,
            implicitCache: true,
            minimumCacheTokens: 4096,
            maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
            maximumTtlSeconds: 172800,
            evidence: 'gemini4:files_api_implicit_only',
        );
    }

    private function assetMimeForFilename(string $filename): ?string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            default => null,
        };
    }

    private function resolveAssetRepository(): AssetRepository
    {
        return $this->assets ?? new AssetRepository($this->requests);
    }

    private function sliceWindowPdf(
        int $documentVersionId,
        PageRange $range,
        ?int $contextPage = null,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
    ): ?InlineFileAttachment {
        $blob = $this->inputs->pdfSource($documentVersionId);
        if ($blob === null || strtolower(pathinfo($blob->string('filename'), PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }
        $disk = $blob->string('disk');
        $key = $blob->string('object_key');
        if (! Storage::disk($disk)->exists($key)) {
            return null;
        }

        TransactionGuard::forbidActive('Window PDF slice object read');
        $tmpInput = PipelineTemporaryFile::create('window_pdf_src_', 'pdf');
        $slicedPath = null;
        try {
            if (! $this->streamBlobToTempFile(
                disk: $disk,
                objectKey: $key,
                targetPath: $tmpInput,
                expectedHash: $blob->string('blob_hash'),
                requirePdfMagic: true,
                execution: $execution,
            )) {
                return null;
            }
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $zeroStart = ($contextPage !== null && $contextPage >= 0) ? min($range->start, $contextPage) : $range->start;
            $sliceStart = max(1, $zeroStart + 1);
            $sliceEnd = max($sliceStart, $range->end);
            $slicedPath = $slicer->sliceRange($tmpInput, $sliceStart, $sliceEnd, $deadlineAt, $execution);
            $sliceSize = @filesize($slicedPath);
            $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
            if (is_int($sliceSize) && $sliceSize <= InlineFileAttachment::MAX_DECODED_BYTES && $memoryLimit > 0) {
                // Reserve room for raw PDF bytes and concurrent base64, JSON and transport buffers.
                $encodedSize = 4 * intdiv($sliceSize + 2, 3);
                $required = $sliceSize + 4 * $encodedSize + 32 * 1024 * 1024;
                if ($required > $memoryLimit - memory_get_usage(true)) {
                    throw new OperationDenied('inline_pdf_memory_limit');
                }
            }
            $sliceBytes = $this->readBoundedFileBytes($slicedPath, InlineFileAttachment::MAX_DECODED_BYTES, $execution);
            if ($sliceBytes === null) {
                return null;
            }

            return InlineFileAttachment::fromBytes(
                filename: "window_{$sliceStart}_{$sliceEnd}.pdf",
                bytes: $sliceBytes,
                mimeType: 'application/pdf',
                detail: 'high',
            );
        } finally {
            if (is_string($slicedPath) && $slicedPath !== $tmpInput) {
                @unlink($slicedPath);
            }
            @unlink($tmpInput);
        }
    }

    private function slicePdfBytesForWindow(
        string $disk,
        string $objectKey,
        string $expectedHash,
        int $sliceStart,
        int $sliceEnd,
        int $maxBytes,
        ?float $deadlineAt,
        ?ExecutionContext $execution,
    ): ?string {
        if (! Storage::disk($disk)->exists($objectKey)) {
            return null;
        }
        $tmpInput = PipelineTemporaryFile::create('gem_pdf_src_', 'pdf');
        $slicedPath = null;
        try {
            if (! $this->streamBlobToTempFile(
                disk: $disk,
                objectKey: $objectKey,
                targetPath: $tmpInput,
                expectedHash: $expectedHash,
                requirePdfMagic: true,
                execution: $execution,
            )) {
                throw new OperationDenied('immutable_file_or_capability_mismatch');
            }
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $slicedPath = $slicer->sliceRange($tmpInput, $sliceStart, $sliceEnd, $deadlineAt, $execution);

            return $this->readBoundedFileBytes($slicedPath, $maxBytes, $execution);
        } finally {
            if (is_string($slicedPath) && $slicedPath !== $tmpInput) {
                @unlink($slicedPath);
            }
            @unlink($tmpInput);
        }
    }

    private function readBoundedFileBytes(string $path, int $maxBytes, ?ExecutionContext $execution = null): ?string
    {
        clearstatcache(true, $path);
        $fileSize = @filesize($path);
        if (! is_int($fileSize) || $fileSize < 1) {
            return null;
        }
        if ($fileSize > $maxBytes) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }
        $fp = @fopen($path, 'rb');
        if (! is_resource($fp)) {
            return null;
        }
        $buffer = '';
        $totalBytes = 0;
        try {
            while (! feof($fp)) {
                $execution?->tick();
                $chunk = fread($fp, 65_536);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    continue;
                }
                $totalBytes += strlen($chunk);
                if ($totalBytes > $maxBytes) {
                    throw new OperationDenied('immutable_file_or_capability_mismatch');
                }
                $buffer .= $chunk;
            }
        } finally {
            fclose($fp);
        }

        return $totalBytes > 0 ? $buffer : null;
    }

    private function prependReadOnlyContextPage(string $fullText, int $contextPage, string $coverage, string $targetAnchored): string
    {
        if ($contextPage < 0) {
            return $targetAnchored;
        }

        try {
            $contextAnchored = $this->representation->anchored(
                text: $fullText,
                range: new PageRange($contextPage, $contextPage + 1),
                coverage: $coverage,
            );
        } catch (\Throwable) {
            return $targetAnchored;
        }

        if ($contextAnchored === '') {
            return $targetAnchored;
        }

        return "[READ-ONLY CONTEXT PAGE {$contextPage} — ONLY for closing split boundary rows and inheriting section_header/work_type_name; DO NOT extract target rows from this page]\n"
            .$contextAnchored
            ."[TARGET WINDOW PAGES]\n"
            .$targetAnchored;
    }

    private function tightenCatalogPricing(
        PricingSnapshot $pricing,
        string $system,
        string $user,
        ProviderGenerationInput $generation,
        string $provider,
        RowRange|PageRange|PositionRange|null $targetRange = null,
        ?string $previousInteractionId = null,
        int $routingEstimatedTokens = 0,
        ?int $actualAttachmentPages = null,
        ?int $predecessorUsedTokens = null,
        ?TaskPurpose $purpose = null,
        int $fallbackPageCount = 1,
    ): PricingSnapshot {
        $compiledSchema = $provider === 'openai'
            ? (new OpenAiStrictSchemaCompiler)->strictify($generation->schema->definition)
            : $generation->schema->definition;
        $schemaBytes = strlen(CanonicalJson::encode($compiledSchema));
        $framingBytes = 512;

        if ($actualAttachmentPages !== null && $actualAttachmentPages > 0) {
            $pageCount = $actualAttachmentPages;
        } elseif ($targetRange instanceof PageRange) {
            $contextLead = $purpose === TaskPurpose::Rows && $targetRange->start > 0 ? 1 : 0;
            $pageCount = max(1, ($targetRange->end - $targetRange->start) + $contextLead);
        } else {
            $pageCount = max(1, $fallbackPageCount);
        }

        $multimodalTokens = 0;
        foreach ($generation->inlineFiles as $inline) {
            $multimodalTokens += max($pageCount * 3_000, intdiv($inline->decodedBytes, 64));
        }
        foreach ($generation->files as $file) {
            if ($file->key->mime === 'application/pdf') {
                $multimodalTokens += $pageCount * 1_500;
            } else {
                $byteEstimate = $file->fileSizeBytes !== null ? intdiv($file->fileSizeBytes, 4) : 0;
                $multimodalTokens += max(2_048, $byteEstimate, $routingEstimatedTokens);
            }
        }
        $inheritedTokens = ($previousInteractionId !== null && $previousInteractionId !== '')
            ? ($predecessorUsedTokens !== null && $predecessorUsedTokens > 0
                ? $predecessorUsedTokens
                : max(4_096, $routingEstimatedTokens))
            : 0;

        if (! str_starts_with($pricing->boundEvidence, 'catalog:') && $multimodalTokens === 0 && $inheritedTokens === 0) {
            return $pricing;
        }

        // Conservative UTF-8 byte-based token bound covers system, user, compiled schema, framing, and multimodal inputs.
        $textBound = max(4096, strlen($system) + strlen($user) + $schemaBytes + $framingBytes);
        $multimodalBound = $textBound + $multimodalTokens + $inheritedTokens;
        if (str_starts_with($pricing->boundEvidence, 'catalog:')) {
            $tightInputMax = ($multimodalTokens > 0 || $inheritedTokens > 0)
                ? max($pricing->inputMaxTokens, $multimodalBound)
                : min($pricing->inputMaxTokens, $textBound);
        } else {
            $tightInputMax = max($pricing->inputMaxTokens, $multimodalBound);
        }

        if ($tightInputMax === $pricing->inputMaxTokens) {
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
     * @param  list<ProviderFileAsset>  $geminiFiles
     */
    private function compileGenerationWire(
        bool $isGeminiInteractions,
        TaskPurpose $purpose,
        ProviderOperationPlan $plan,
        string $origin,
        array $geminiFiles,
        RowRange|PageRange|PositionRange|null $targetRange,
        ?string $previousInteractionId,
    ): ProviderWireRequest {
        if ($isGeminiInteractions && $purpose !== TaskPurpose::Screening) {
            $client = new GeminiInteractionsClient($origin);
            $uploaded = $geminiFiles[0] ?? null;
            if ($uploaded instanceof ProviderFileAsset && $uploaded->key->mime === 'application/pdf' && $targetRange instanceof PageRange) {
                $contextStart = $purpose === TaskPurpose::Rows && $targetRange->start > 0
                    ? $targetRange->start - 1
                    : $targetRange->start;
                $startPage = max(1, $contextStart + 1);
                $endPage = max($startPage, $targetRange->end);

                return $client->compilePageSlice(
                    plan: $plan,
                    file: $uploaded,
                    startPage: $startPage,
                    endPage: $endPage,
                    contentLayers: ['page_image', 'page_text'],
                    resolution: 'high',
                    mimeType: 'application/pdf',
                    previousInteractionId: $previousInteractionId,
                );
            }
            if ($previousInteractionId !== null) {
                return $client->compileContinuation($plan, $previousInteractionId, $origin);
            }
        }

        return $this->executor->compileGeneration(plan: $plan, origin: $origin);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function resolveTargetRange(AnalysisRunSnapshot $run, TaskPurpose $purpose, array $fields): RowRange|PageRange|PositionRange|null
    {
        if ($run->source === null) {
            $range = $fields['range'] ?? null;
            if (! is_array($range)) {
                return null;
            }
            if (! is_int($range['start'] ?? null) || ! is_int($range['end'] ?? null)) {
                throw new OperationDenied('analysis_range_codec_drift');
            }

            return ($range['unit'] ?? null) === 'page'
                ? new PageRange(start: $range['start'], end: $range['end'])
                : new RowRange(start: $range['start'], end: $range['end']);
        }
        $range = match ($purpose) {
            TaskPurpose::Discovery => $fields['range'] ?? null,
            TaskPurpose::Rows, TaskPurpose::Repair => $fields['range'] ?? $fields['context_range'] ?? null,
            default => null,
        };
        if ($range === null) {
            return null;
        }
        if (! is_array($range) || ! is_int($range['start'] ?? null) || ! is_int($range['end'] ?? null)) {
            throw new OperationDenied('analysis_range_codec_drift');
        }

        if (($range['unit'] ?? null) === 'position') {
            return new PositionRange($range['start'], $range['end']);
        }

        return ($range['unit'] ?? null) === 'page'
            ? new PageRange(start: $range['start'], end: $range['end'])
            : new RowRange(start: $range['start'], end: $range['end']);
    }

    /**
     * @return array{interaction_id: ?string, used_tokens: ?int}
     */
    private function resolveScopedPredecessorInteraction(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        ExecutionLease $lease,
        TaskPurpose $purpose,
    ): array {
        $stageProgress = $lease->checkpoint?->stageProgress;
        $checkpointContinuation = match (true) {
            $stageProgress instanceof ScreeningProgress => $stageProgress->geminiContinuation,
            $stageProgress instanceof ExtractionProgress => $stageProgress->geminiContinuation,
            default => null,
        };
        $expectedScope = $purpose === TaskPurpose::Discovery ? 'discovery' : 'work:'.$lease->workId->value->value;
        if (is_array($checkpointContinuation)
            && $checkpointContinuation['document_bearing'] === true
            && $checkpointContinuation['account'] === $llmContext->account
            && ($checkpointContinuation['catalog_account_id'] ?? null) === $llmContext->catalogAccountId
            && $checkpointContinuation['model'] === $llmContext->model
            && $checkpointContinuation['scope'] === $expectedScope
            && $checkpointContinuation['interaction_id'] !== '') {
            return [
                'interaction_id' => $checkpointContinuation['interaction_id'],
                'used_tokens' => is_int($checkpointContinuation['used_tokens'] ?? null)
                    ? $checkpointContinuation['used_tokens']
                    : null,
            ];
        }

        $record = $this->mapping->interactionRecord(
            runId: $run->id,
            account: $llmContext->account,
            model: $llmContext->model,
            scope: $expectedScope,
            catalogAccountId: $llmContext->catalogAccountId,
        );
        if ($record === null && $purpose !== TaskPurpose::Discovery) {
            $record = $this->mapping->interactionRecord(
                runId: $run->id,
                account: $llmContext->account,
                model: $llmContext->model,
                scope: 'discovery',
                catalogAccountId: $llmContext->catalogAccountId,
            );
        }

        return [
            'interaction_id' => $record['interaction_id'] ?? null,
            'used_tokens' => $record['used_tokens'] ?? null,
        ];
    }

    private function restoreInteractionFromReceipt(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        WorkId $workId,
        TaskPurpose $purpose,
        VerifiedReceipt $receipt,
    ): void {
        try {
            $physicalCallId = $receipt->call->authorization->physicalCallId;
            if ($this->mapping->callInteraction($physicalCallId) !== null) {
                return;
            }
            $decoded = $this->executor->decodeGeneration($receipt);
            if ($decoded->interactionId === null) {
                return;
            }
            $scope = $purpose === TaskPurpose::Discovery ? 'discovery' : 'work:'.$workId->value->value;
            $predecessorId = $this->extractPredecessorFromCallWire($physicalCallId);
            if ($predecessorId === null) {
                $acceptedPredecessor = $this->mapping->interactionRecord(
                    runId: $run->id,
                    account: $llmContext->account,
                    model: $llmContext->model,
                    scope: $scope,
                    catalogAccountId: $llmContext->catalogAccountId,
                );
                if ($acceptedPredecessor === null && $purpose !== TaskPurpose::Discovery) {
                    $acceptedPredecessor = $this->mapping->interactionRecord(
                        runId: $run->id,
                        account: $llmContext->account,
                        model: $llmContext->model,
                        scope: 'discovery',
                        catalogAccountId: $llmContext->catalogAccountId,
                    );
                }
                $predecessorId = $acceptedPredecessor['interaction_id'] ?? null;
                if ($predecessorId === $decoded->interactionId) {
                    $predecessorId = null;
                }
            }
            $this->mapping->storeCallInteraction(
                physicalCallId: $physicalCallId,
                runId: $run->id,
                interactionId: $decoded->interactionId,
                account: $llmContext->account,
                catalogAccountId: $llmContext->catalogAccountId,
                model: $llmContext->model,
                predecessorId: $predecessorId,
                scope: $scope,
                documentBearing: true,
                usedTokens: $this->receiptUsedTokens($receipt),
            );
        } catch (\Throwable) {
            // Interaction ID restore from receipt is best-effort.
        }
    }

    private function extractPredecessorFromCallWire(string $physicalCallId): ?string
    {
        $row = $this->catalog->requestWire($physicalCallId);
        $rawWire = $row?->nullableString('wire_json');
        if ($rawWire === null || $rawWire === '') {
            return null;
        }
        $wire = json_decode($rawWire, true);
        if (! is_array($wire)) {
            return null;
        }
        $body = $wire['body'] ?? null;
        if (is_string($body)) {
            $decodedBody = json_decode($body, true);
            $prev = is_array($decodedBody) ? ($decodedBody['previous_interaction_id'] ?? null) : null;

            return is_string($prev) && $prev !== '' ? $prev : null;
        }

        return null;
    }

    private function receiptUsedTokens(VerifiedReceipt $receipt): ?int
    {
        $usage = $receipt->assessment->usage;
        if ($usage === null || $usage->unknown) {
            return null;
        }
        $total = $usage->uncachedInput + $usage->cachedInput + $usage->output + $usage->thinking;

        return $total > 0 ? $total : null;
    }

    private function openAiCapabilities(PinnedLlmContext $context): ?ProviderCapabilities
    {
        $pinnedBreakpoints = $context->options['prompt_cache_breakpoints'] ?? null;
        $pinnedTtlsRaw = $context->options['prompt_cache_ttls'] ?? null;
        $hasPinnedBreakpoints = is_bool($pinnedBreakpoints);
        $hasPinnedTtls = is_string($pinnedTtlsRaw);

        $container = Container::getInstance();
        $model = $container->bound('db')
            ? $this->catalog->model($context)
            : null;
        if ($model === null && ! $hasPinnedBreakpoints && ! $hasPinnedTtls) {
            return null;
        }
        $caps = $model !== null ? $model->capabilities : [];
        $ttls = $hasPinnedTtls
            ? array_values(array_filter(explode(',', $pinnedTtlsRaw), static fn (string $v): bool => $v !== ''))
            : array_values(array_filter(
                is_array($caps['prompt_cache_ttls'] ?? null) ? $caps['prompt_cache_ttls'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            ));
        $breakpoints = $hasPinnedBreakpoints
            ? $pinnedBreakpoints
            : (($caps['prompt_cache_breakpoints'] ?? false) === true);
        $rawMinCacheTokens = $caps['prompt_cache_min_tokens'] ?? null;
        $minCacheTokens = is_int($rawMinCacheTokens) || is_numeric($rawMinCacheTokens)
            ? max(1, (int) $rawMinCacheTokens)
            : 4096;

        return new ProviderCapabilities(
            context: $context,
            apiSurface: 'responses',
            version: 'catalog/2',
            validUntil: gmdate('c', time() + 86400),
            files: (bool) ($caps['files_api'] ?? false),
            explicitCache: (bool) ($caps['explicit_context_cache'] ?? false),
            implicitCache: (bool) ($caps['implicit_context_cache'] ?? false),
            minimumCacheTokens: $minCacheTokens,
            maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
            maximumTtlSeconds: 172800,
            evidence: $model !== null ? 'catalog:'.$model->model_key : 'pinned:'.$context->model,
            promptCacheTtls: $ttls,
            promptCacheBreakpoints: $breakpoints,
        );
    }

    private function streamVerifiedBlobBytes(
        string $disk,
        string $objectKey,
        string $expectedHash,
        bool $requirePdfMagic,
        ExecutionContext $execution,
    ): ?string {
        if (! Storage::disk($disk)->exists($objectKey)) {
            return null;
        }
        $tmp = PipelineTemporaryFile::create('gemini_blob_', $requirePdfMagic ? 'pdf' : 'bin');
        try {
            if (! $this->streamBlobToTempFile($disk, $objectKey, $tmp, $expectedHash, $requirePdfMagic, $execution)) {
                throw new OperationDenied('immutable_file_or_capability_mismatch');
            }

            return $this->readBoundedFileBytes($tmp, ProviderCapabilities::MAX_ALLOWED_FILE_BYTES, $execution);
        } finally {
            @unlink($tmp);
        }
    }

    private function streamBlobToTempFile(
        string $disk,
        string $objectKey,
        string $targetPath,
        string $expectedHash,
        bool $requirePdfMagic,
        ?ExecutionContext $execution,
    ): bool {
        $stream = Storage::disk($disk)->readStream($objectKey);
        if (! is_resource($stream)) {
            return false;
        }
        $out = fopen($targetPath, 'wb');
        if (! is_resource($out)) {
            fclose($stream);

            return false;
        }
        $hashCtx = hash_init('sha256');
        $firstChunk = true;
        $totalBytes = 0;
        try {
            while (! feof($stream)) {
                $execution?->tick();
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    continue;
                }
                if ($firstChunk) {
                    $firstChunk = false;
                    if ($requirePdfMagic && ! str_starts_with($chunk, '%PDF-')) {
                        return false;
                    }
                }
                $totalBytes += strlen($chunk);
                hash_update($hashCtx, $chunk);
                if (fwrite($out, $chunk) === false) {
                    return false;
                }
            }
        } finally {
            fclose($stream);
            fclose($out);
        }

        return ! $firstChunk && $totalBytes > 0 && hash_equals($expectedHash, hash_final($hashCtx));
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
        ?ExecutionContext $execution = null,
    ): bool {
        $resolver = $this->resolveSmartResolver();
        $classification = $resolver?->classifyProviderError(
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            headers: $headers,
        );

        if ($classification?->kind === ProviderErrorKind::FileProcessing) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied(
                'provider_file_processing',
                retryAfterSeconds: max(1, $classification->retryAfterSeconds ?? $receipt->assessment->retryAfterSeconds ?? 30),
            );
        }

        if ($classification?->kind === ProviderErrorKind::ContextLengthExceeded) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied('context_length_exceeded');
        }

        $account = $this->findCatalogAccount($context);
        if ($resolver === null || $account === null) {
            return false;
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
            $isMapper = $purpose === TaskPurpose::ColumnMapper;
            $failoverTier = $isMapper && ($stored['tier'] ?? ComplexityTier::Triage) === ComplexityTier::Triage
                ? ComplexityTier::Low
                : ($stored['tier'] ?? ($purpose === TaskPurpose::Screening ? ComplexityTier::Triage : ComplexityTier::Any));
            $failoverRequest = new TargetSelectionRequest(
                docType: $stored['doc_type'] ?? ($isMapper ? 'estimate' : 'any'),
                purpose: $purpose,
                tier: $failoverTier,
                requiresRawPdfVision: ! $isMapper && ($stored['requires_raw_pdf_vision'] ?? false),
                estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
                pageCount: $isMapper ? 1 : ($stored['page_count'] ?? 1),
                isScanned: ! $isMapper && ($stored['is_scanned'] ?? false),
                expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? ($isMapper ? 1 : 0),
                preferredMode: $isMapper ? null : ($stored['preferred_mode'] ?? null),
                excludedAccountIds: $excludedIds,
                spendScopeKey: 'doc_ver:'.$run->documentVersionId,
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
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied('max_failover_hops_reached');
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);
            $nextContext = AnalysisContextFactory::fromTarget($failoverOutcome);
            $this->mapping->persistFailoverState(
                workId: $lease->workId,
                context: $nextContext,
                hopCount: $hopCount + 1,
                excludedAccountIds: $excludedIds,
                purpose: $purpose,
            );
            if ($this->journal()->hasSandbox($run->id->value)) {
                $nextEffort = is_string($nextContext->thinking['effort'] ?? null) ? $nextContext->thinking['effort'] : null;
                $this->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $context,
                    purpose: $purpose->value,
                    outcome: 'failover_retry',
                    physicalCallId: $call->authorization->physicalCallId,
                    finishedAt: gmdate('c'),
                    errorCode: 'http_'.$receipt->status,
                    errorSummary: 'Provider HTTP '.$receipt->status.'; failing over to '.$nextContext->model,
                    nextAction: 'Failover hop '.($hopCount + 1).': переключение на '.$nextContext->model
                        .($nextEffort !== null ? ' (effort='.$nextEffort.')' : '')
                        .' ['.$nextContext->provider.']',
                    failoverHop: $hopCount,
                    event: 'failover_scheduled',
                );
            }

            throw new OperationDenied('provider_failover_retry', retryAfterSeconds: 1);
        }

        if ($failoverOutcome instanceof AllTargetsExhausted) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);
            $retryAfterSeconds = max(1, $failoverOutcome->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        return true;
    }

    private function consumeSettledIfFinalized(ExecutionLease $lease, ProviderCall $call, ?ExecutionContext $execution = null): void
    {
        $latest = $this->requests->get($call->authorization->physicalCallId);
        if ($latest->receiptHash !== null && $latest->outcome !== 'unknown') {
            $this->coordinator->consumeSettledOperation($lease, $latest->authorization->physicalCallId, execution: $execution);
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
        if ($resolver === null) {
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
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );

        $resolved = $resolver->resolve($request);
        if ($resolved instanceof AllTargetsExhausted) {
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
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
        if (! $container->bound('db')) {
            return null;
        }

        return $this->catalog->account($context);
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
        ?ExecutionContext $execution = null,
    ): never {
        $handledByResolver = false;
        if ($receipt !== null) {
            $handledByResolver = $this->handleFailureAndFailover(
                context: $llmContext,
                purpose: $purpose,
                run: $run,
                lease: $lease,
                call: $call,
                receipt: $receipt,
                headers: $headers,
                execution: $execution,
            );
        }
        if (in_array($call->outcome, ['not_sent', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable'], true)) {
            $control = $this->coordinator->pinKnownRetry(lease: $execution?->lease() ?? $lease, operation: $call->authorization, execution: $execution);
            if ($control !== null) {
                throw new OperationDenied($control);
            }
            if ($claimResult !== null) {
                throw new AnalysisSendDenied($claimResult);
            }

            throw new OperationDenied('provider_send_not_sent', retryAfterSeconds: $receipt?->assessment->retryAfterSeconds);
        }
        if ($receipt?->assessment->outcome === ReceiptOutcome::BilledError) {
            if (! $handledByResolver) {
                $this->resolveSmartResolver()?->handleBilledErrorReceipt($receipt);
            }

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

        $prior = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        $runMeta = null;
        if ($prior === null
            || $prior['doc_type'] === 'any'
            || ! in_array($prior['tier'], [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true)) {
            $runMeta = LedgerRow::one(
                "SELECT screening_result->>'document_type' AS doc_type,
                        complexity_tier,
                        screening_result->>'complexity_tier' AS result_tier
                 FROM prc_analysis_runs
                 WHERE id = ?",
                [$run->id->value],
            );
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
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );

        if ($prior === null
            || $prior['doc_type'] === 'any'
            || ! in_array($prior['tier'], [ComplexityTier::Low, ComplexityTier::Medium, ComplexityTier::High], true)) {
            $this->mapping->storeDocumentRoutingInputs($run->documentVersionId, $mapperRequest);
        }

        $hasActivePolicy = $this->catalog->hasColumnMapperPolicy($docType, $resolvedTier);

        if (! $hasActivePolicy) {
            throw new OperationDenied('column_mapper_route_missing');
        }

        $resolver = $this->resolveSmartResolver();
        if ($resolver === null) {
            return;
        }

        $resolved = $resolver->resolve($mapperRequest);

        if ($resolved instanceof AllTargetsExhausted) {
            if (($resolved->diagnostics['policy_count'] ?? null) === 0) {
                throw new OperationDenied('column_mapper_route_missing');
            }
            $retryAfterSeconds = max(1, $resolved->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }

        $this->mapping->storeColumnMapperContext($run->id, AnalysisContextFactory::fromTarget($resolved));
    }

    private function recoveredReceipt(AnalysisRunSnapshot $run, ContentHash $inputHash, ExecutionLease $lease, TaskPurpose $purpose, ?ExecutionContext $execution = null, TaskPurpose|string|null $contextScope = null): ?VerifiedReceipt
    {
        $pinned = $lease->checkpoint?->providerRecoveryPlan;
        $mapping = $this->mapping->active($lease->workId);
        if ($pinned instanceof ProviderRecoveryPlan && $pinned->mode !== ProviderRecoveryMode::ResumeFromReceipt
            && $pinned->mode !== ProviderRecoveryMode::KnownRetryEligible) {
            throw new OperationDenied('non_generation_recovery');
        }
        if ($mapping !== null) {
            $call = $this->requests->get($mapping->physicalCallId);
            $expectedLlm = $this->mapping->effectiveContext($run, $lease->workId, $contextScope ?? $purpose);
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
                    execution: $execution,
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

    private function journal(): AnalysisAttemptJournal
    {
        return $this->journal ?? app(AnalysisAttemptJournal::class);
    }

    private function recordDirectContextEvent(
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        PinnedLlmContext $llmContext,
        string $purpose,
        string $outcome,
        ?string $physicalCallId = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $effort = is_string($llmContext->thinking['effort'] ?? null) && trim($llmContext->thinking['effort']) !== ''
            ? trim($llmContext->thinking['effort'])
            : null;
        $remoteProvider = is_string($llmContext->options['remote_provider'] ?? null) && trim($llmContext->options['remote_provider']) !== ''
            ? trim($llmContext->options['remote_provider'])
            : null;
        $provider = $remoteProvider !== null && $remoteProvider !== $llmContext->provider
            ? $llmContext->provider.'/'.$remoteProvider
            : $llmContext->provider;

        $this->journal()->recordSafely(
            analysisRunId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            outcome: $outcome,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            model: $llmContext->model,
            effort: $effort,
            provider: $provider,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            errorCode: $errorCode,
            errorSummary: $errorSummary,
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }
}
