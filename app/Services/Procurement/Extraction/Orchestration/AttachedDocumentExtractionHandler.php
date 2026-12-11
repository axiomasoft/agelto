<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Dto\Llm\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\TaskPurpose;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Llm\PromptReadRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\AgentHub\AgentHubJobClient;
use App\Services\Llm\Contracts\PromptScopeRegistry;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\PromptComposer;
use App\Services\Llm\Providers\AgentHubWireCodec;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\EstimateBcMath;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

final readonly class AttachedDocumentExtractionHandler implements StageHandler
{
    private const int MAX_UPLOAD_ATTEMPTS = 3;

    public function __construct(
        private AnalysisRepository $analyses,
        private AgentHubAsyncGeneration $async,
        private AgentHubJobClient $client,
        private AgentHubNetwork $network,
        private AnalysisProviderConnections $connections,
        private AgentHubWireCodec $codec,
        private AttachedEstimateContract $contract,
        private AnalysisSendPolicy $sendPolicy,
        private TransitionRepository $transitions,
        private ?AnalysisRequestRepository $requests = null,
        private ?PdfPageSlicer $pdfSlicer = null,
        private ?ReaskPolicy $reaskPolicy = null,
        private ?PromptComposer $prompts = null,
        private ?PromptReadRepository $promptRead = null,
        private ?PromptScopeRegistry $scopes = null,
        private ?VerificationContextBuilder $contextBuilder = null,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DocumentExtractionInput) {
            throw new \InvalidArgumentException('Document extraction input required.');
        }
        $progress = new ExtractionProgress;
        try {
            $run = $this->analyses->getRun($input->analysisRunId);
            $lease = $execution->lease();
            $requests = $this->requests ?? app(AnalysisRequestRepository::class);
            $llmContext = $requests->effectiveContext($run, $lease->workId);
            $effectiveMode = $requests->effectiveInputMode($run, $lease->workId);
            if ($run->recipe->hash != $input->recipeHash || $effectiveMode !== AnalysisInputMode::AttachedDocumentDialogue
                || $llmContext->provider !== 'agenthub') {
                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            $options = $llmContext->options;
            $schemaJson = $options['attached_schema'] ?? null;
            $system = $options['attached_system'] ?? null;
            $user = $options['attached_user'] ?? null;
            if (! is_string($schemaJson) || ! is_string($system) || ! is_string($user)) {
                return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
            }
            if ($input->sliceIndex !== null) {
                $user .= $this->sliceOffsetPromptNote($input);
            }
            $schema = new CanonicalSchema(CanonicalJson::decodeObject($schemaJson));
            $blob = $this->source($run->documentVersionId);
            $sourceHash = new ContentHash($blob->string('blob_hash'));
            $saved = $lease->checkpoint?->stageProgress;
            if ($saved instanceof AttachedDocumentUpload) {
                if ($saved->sourceHash != $sourceHash
                    || ($input->sliceIndex !== null && ($saved->sliceIndex !== $input->sliceIndex
                        || $saved->sliceStartPage !== $input->sliceStartPage
                        || $saved->sliceEndPage !== $input->sliceEndPage
                        || $saved->estimateOrdinal !== $input->estimateOrdinal))) {
                    throw new \InvalidArgumentException('Attached document checkpoint source drift.');
                }
                $progress = $saved;
            }
            $receipt = $this->async->resume($run, $execution, $lease->inputHash);
            if ($receipt === null) {
                $hub = $this->async->connection($run, $lease->workId);
                $this->async->requireBudget($hub);
                $extension = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
                $filename = $input->sliceIndex === null
                    ? ($extension === '' ? 'document' : 'document.'.$extension)
                    : ('document_slice_'.$input->sliceIndex.($extension === '' ? '.pdf' : '.'.$extension));
                $fileId = $progress instanceof AttachedDocumentUpload ? $progress->fileId->value : $this->async->uploadedFile($execution);
                $uploadBytes = $progress instanceof AttachedDocumentUpload && $progress->sliceBytes !== null
                    ? $progress->sliceBytes : $blob->int('size_bytes');
                $uploadHashHex = $progress instanceof AttachedDocumentUpload && $progress->uploadedHash !== null
                    ? $progress->uploadedHash->hex : $blob->string('blob_hash');
                if ($fileId === null) {
                    if ($input->sliceIndex === null) {
                        $fileId = $this->upload($blob, $hub, $execution, $run, $filename);
                        $progress = new AttachedDocumentUpload(new ProcessUuid($fileId), $sourceHash);
                    } else {
                        [$fileId, $uploadBytes, $uploadHashHex] = $this->uploadSlice($input, $blob, $hub, $execution, $run, $filename);
                        $progress = new AttachedDocumentUpload(
                            fileId: new ProcessUuid($fileId),
                            sourceHash: $sourceHash,
                            sliceIndex: $input->sliceIndex,
                            targetStartPage: $input->targetStartPage,
                            targetEndPage: $input->targetEndPage,
                            sliceStartPage: $input->sliceStartPage,
                            sliceEndPage: $input->sliceEndPage,
                            contextLeadPages: $input->contextLeadPages,
                            sliceBytes: $uploadBytes,
                            uploadedHash: new ContentHash($uploadHashHex),
                            estimateOrdinal: $input->estimateOrdinal,
                        );
                    }
                    $execution->checkpoint($progress);
                }
                $extraAttachments = [];
                $extraAttachmentDigests = [];
                $referenceAttachment = $this->maybeUploadReferenceBundle($input, $blob, $hub, $execution, $run, $llmContext);
                if ($referenceAttachment !== null) {
                    [$refFileId, $refFilename, $refBytes, $refSha256] = $referenceAttachment;
                    $extraAttachments[] = ['file_id' => $refFileId, 'role' => 'reference'];
                    $extraAttachmentDigests[] = [$refFilename, $refBytes, $refSha256];
                }
                $this->submitAttachedOperation(
                    $run,
                    $execution,
                    $llmContext,
                    $schema,
                    $blob,
                    $filename,
                    $fileId,
                    $system,
                    $user,
                    $progress,
                    $uploadBytes,
                    $uploadHashHex,
                    $extraAttachments,
                    $extraAttachmentDigests,
                );
            }
        } catch (AgentHubPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            return $this->sendPolicy->fromFailure($failure, $progress);
        } catch (\InvalidArgumentException|\JsonException $failure) {
            ProcessLog::deliveryWarning('attached_extraction_recipe_invalid', [
                'stage' => 'extraction',
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
        }

        $currentReaskCount = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
        $requestsRepo = $this->resolveRequests();
        $docAttempts = $requestsRepo?->documentRepairAttempts($run->documentVersionId) ?? 0;
        $effectiveReaskCount = max($currentReaskCount, $docAttempts);
        $ledgerPrimary = $requestsRepo?->settledPrimaryCostUsd($run->documentVersionId);
        $receiptCost = $this->nullableReceiptCostUsd($receipt);
        $prevPrimary = $progress instanceof AttachedDocumentUpload && $progress->primaryCostUsd !== '0.00000000'
            ? EstimateBcMath::parse($progress->primaryCostUsd)
            : null;
        $effectivePrimaryCost = $ledgerPrimary ?? ($currentReaskCount > 0 ? $prevPrimary : ($receiptCost ?? $prevPrimary));
        $primaryCostUsd = $effectivePrimaryCost ?? '0.00000000';

        $docCumulative = $requestsRepo !== null ? $requestsRepo->cumulativeRepairCostUsd($run->documentVersionId) : '0.00000000';
        $prevCumulative = EstimateBcMath::parse($progress instanceof AttachedDocumentUpload ? $progress->cumulativeReaskCostUsd : '0.00000000') ?? '0.00000000';
        $receiptCumulative = ($currentReaskCount > 0 && $receiptCost !== null)
            ? EstimateBcMath::add($prevCumulative, $receiptCost, 8)
            : $prevCumulative;
        $cumulativeReaskCostUsd = bccomp($docCumulative, $receiptCumulative, 8) > 0 ? $docCumulative : $receiptCumulative;

        $canFallbackToPending = $progress instanceof AttachedDocumentUpload
            && $currentReaskCount > 0
            && $progress->pendingCanonicalJson !== null;
        $pendingCanonicalJson = $canFallbackToPending ? $progress->pendingCanonicalJson : null;
        $pendingRepairPayload = $progress instanceof AttachedDocumentUpload && is_array($progress->pendingRepairPayload)
            ? $this->toStringKeyedArray($progress->pendingRepairPayload)
            : null;

        try {
            $remote = $this->codec->remoteReceipt($receipt);
            $jobId = $remote['job_id'] ?? null;
            if (! is_string($jobId)) {
                throw new \JsonException('Missing AgentHub job ID.');
            }
            $result = $this->codec->decodeGeneration($receipt)->modelJson;
            $didMergeRepair = false;
            try {
                if ($input->sliceIndex !== null) {
                    $canonical = $this->contract->validate(
                        raw: $result,
                        schema: $schema,
                        arithmetic: $run->recipe->arithmetic,
                        validateWholeEstimateTotals: false,
                    );
                } else {
                    $decodedCanonical = $this->contract->validateStructure($result, $schema);
                    if ($canFallbackToPending && $pendingCanonicalJson !== null && $pendingRepairPayload !== null) {
                        $baseCanonical = json_decode($pendingCanonicalJson, true, flags: JSON_THROW_ON_ERROR);
                        if (! is_array($baseCanonical)) {
                            throw new \InvalidArgumentException('Corrupted base canonical JSON before targeted merge.');
                        }
                        $mergedCanonical = $this->mergeAuthorizedRepairTargets(
                            $this->toStringKeyedArray($baseCanonical),
                            $decodedCanonical,
                            $pendingRepairPayload,
                        );
                        $canonical = $this->contract->validateStructure(CanonicalJson::encode($mergedCanonical), $schema);
                        $didMergeRepair = true;
                    } else {
                        $canonical = $decodedCanonical;
                    }
                }
            } catch (\InvalidArgumentException|\JsonException $repairStructureFailure) {
                if ($canFallbackToPending && $pendingCanonicalJson !== null) {
                    $requestsRepo?->recordRunRepairState($run->id, $effectiveReaskCount, 'repair_response_invalid');

                    return new StageSucceeded(new DocumentExtractionCompleted(
                        new ProcessUuid($receipt->call->authorization->physicalCallId),
                        new ProcessUuid($jobId),
                        $sourceHash,
                        new ContentHash(hash('sha256', $pendingCanonicalJson)),
                        $pendingCanonicalJson,
                        reaskAttempts: $effectiveReaskCount,
                        reaskReason: 'repair_response_invalid',
                        cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
                    ));
                }

                throw $repairStructureFailure;
            }
        } catch (\InvalidArgumentException|\JsonException $failure) {
            $this->async->consumeSettledLinkage($execution, $receipt);
            ProcessLog::deliveryWarning('attached_extraction_response_invalid', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }

        $policy = $this->reaskPolicy ?? new ReaskPolicy;
        $analysisTrack = $this->analysisTrack($run);
        $contextBuilder = $this->resolveContextBuilder();
        $terminalReason = null;
        $repairDecision = null;
        if ($input->sliceIndex === null) {
            foreach ($canonical['estimates'] as $estimate) {
                $passport = $estimate['passport'] ?? null;
                $rawType = is_array($passport) ? ($passport['estimate_type'] ?? null) : null;
                $estType = is_string($rawType)
                    ? (VerifiableEstimate::estimateTypeFromSubtype($rawType) ?? EstimateType::tryFrom($rawType))
                    : null;
                $periodStart = is_array($passport) && is_string($passport['period_start'] ?? null) ? $passport['period_start'] : null;
                $verificationCtx = $contextBuilder->buildForDocumentVersion(
                    documentVersionId: $run->documentVersionId,
                    arithmetic: $run->recipe->arithmetic,
                    currentEstimateType: $estType,
                    currentPeriodStart: $periodStart,
                );
                $verification = $this->contract->verifyEstimate($estimate, $run->recipe->arithmetic, context: $verificationCtx, analysisTrack: $analysisTrack);
                if ($verification->diagnostics === [] && $verification->repairTargets === [] && ! $verification->hasMonetaryDiscrepancy()) {
                    continue;
                }
                $proposedUpperBound = $this->prepareAttachedRepairUpperBound($run, $llmContext, $system, $user, $verification);
                $decision = $policy->decide($verification, new ReaskBudgetContext(
                    reaskCount: $effectiveReaskCount,
                    primaryCostUsd: $effectivePrimaryCost,
                    reaskEstimatedCostUsd: $proposedUpperBound,
                    cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
                    analysisTrack: $analysisTrack,
                    previousJobId: $jobId,
                ));
                if ($decision->shouldReask) {
                    $repairDecision = $decision;
                    break;
                }
                $terminalReason ??= $decision->reason;
            }
        }

        if ($effectiveReaskCount > 0 && $repairDecision === null && $terminalReason === null) {
            $terminalReason = 'repair_succeeded';
        }

        $encodedCanonical = CanonicalJson::encode($canonical);
        if ($repairDecision !== null) {
            $fileId = $progress instanceof AttachedDocumentUpload ? $progress->fileId->value : $this->async->uploadedFile($execution);
            if ($fileId === null) {
                $requestsRepo?->recordRunRepairState($run->id, $effectiveReaskCount, 'repair_file_missing');

                return new StageSucceeded(new DocumentExtractionCompleted(
                    new ProcessUuid($receipt->call->authorization->physicalCallId),
                    new ProcessUuid($jobId),
                    $sourceHash,
                    new ContentHash(hash('sha256', $result)),
                    $encodedCanonical,
                    reaskAttempts: $effectiveReaskCount,
                    reaskReason: 'repair_file_missing',
                    cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
                ));
            }
            $nextProgress = new AttachedDocumentUpload(
                fileId: new ProcessUuid($fileId),
                sourceHash: $sourceHash,
                reaskCount: $effectiveReaskCount + 1,
                primaryCostUsd: $primaryCostUsd,
                cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
                previousJobId: $jobId,
                pendingCanonicalJson: $encodedCanonical,
                pendingRepairPayload: $repairDecision->repairPayload,
            );
            $execution->checkpoint($nextProgress);
            $this->async->consumeSettledLinkage($execution, $receipt);
            $extension = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
            $filename = $extension === '' ? 'document' : 'document.'.$extension;
            try {
                $this->submitAttachedOperation($run, $execution, $llmContext, $schema, $blob, $filename, $fileId, $system, $user, $nextProgress);
            } catch (AgentHubPending $pending) {
                return $pending->outcome;
            } catch (AnalysisSendDenied $denied) {
                return $this->sendPolicy->outcome($denied, $nextProgress);
            } catch (OutboundUnavailable $unavailable) {
                return $this->sendPolicy->networkOutcome($unavailable->outcome);
            } catch (OperationDenied $denied) {
                return $this->sendPolicy->deniedOutcome($denied, $nextProgress);
            }
        }

        $requestsRepo?->recordRunRepairState($run->id, $effectiveReaskCount, $terminalReason);

        return new StageSucceeded(new DocumentExtractionCompleted(
            new ProcessUuid($receipt->call->authorization->physicalCallId),
            new ProcessUuid($jobId),
            $sourceHash,
            new ContentHash(hash('sha256', $didMergeRepair ? $encodedCanonical : $result)),
            $encodedCanonical,
            reaskAttempts: $effectiveReaskCount,
            reaskReason: $terminalReason,
            cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
        ));
    }

    private function source(int $version): LedgerRow
    {
        $row = LedgerRow::one("SELECT v.filename,b.disk,b.object_key,b.size_bytes,encode(b.content_hash,'hex') AS blob_hash
            FROM prc_document_versions v JOIN prc_document_blobs b ON b.id=v.blob_id WHERE v.id=? AND b.deletion_marked_at IS NULL", [$version]);
        if ($row === null) {
            ProcessLog::deliveryWarning('attached_blob_missing', ['document_version_id' => $version]);

            throw new DependencyUnavailable(Dependency::Storage);
        }

        return $row;
    }

    private function upload(LedgerRow $blob, AgentHubConnection $hub, ExecutionContext $execution, AnalysisRunSnapshot $run, string $filename): string
    {
        TransactionGuard::forbidActive('Attached document object I/O');
        if ($blob->int('size_bytes') > $hub->maxUploadBytes) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }
        try {
            $stream = Storage::disk($blob->string('disk'))->readStream($blob->string('object_key'));
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }
        if (! is_resource($stream)) {
            throw $this->temporaryUploadFailure($execution);
        }
        try {
            return $this->client->uploadFileStream(
                $this->network->forExecution($hub, $execution, $run),
                $filename,
                $stream,
                $blob->int('size_bytes'),
                $blob->string('blob_hash'),
            );
        } catch (OutboundUnavailable $unavailable) {
            if ($unavailable->outcome->lastRequestId === null) {
                throw $unavailable;
            }

            throw $this->temporaryUploadFailure($execution);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === 'agenthub_upload_integrity_mismatch') {
                ProcessLog::deliveryWarning('attached_blob_integrity_mismatch', [
                    'disk' => $blob->string('disk'),
                    'expected_bytes' => $blob->int('size_bytes'),
                ]);

                throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
            }
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }

            throw $this->temporaryUploadFailure($execution);
        } finally {
            fclose($stream);
        }
    }

    /** @return array{string, int, string} */
    private function uploadSlice(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        string $filename,
    ): array {
        TransactionGuard::forbidActive('Attached document slice I/O');
        $tmpSource = PipelineTemporaryFile::create('attached_src_', 'pdf');
        $createdSlicePaths = [];
        try {
            $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution);
            $sliceStart = $input->sliceStartPage ?? 1;
            $sliceEnd = $input->sliceEndPage ?? $sliceStart;
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $deadlineAt = microtime(true) + max(1.0, $execution->remainingSlice()->milliseconds / 1000.0);
            $slices = $slicer->splitLargePdf(
                inputPath: $tmpSource,
                maxPagesPerChunk: 120,
                overlapPages: 1,
                segmentRanges: [['page_start' => $sliceStart, 'page_end' => $sliceEnd]],
                deadlineAt: $deadlineAt,
                execution: $execution,
            );
            foreach ($slices as $entry) {
                if ($entry['path'] !== $tmpSource) {
                    $createdSlicePaths[] = $entry['path'];
                }
            }
            $slicePath = $slices[0]['path'] ?? $tmpSource;
            clearstatcache(true, $slicePath);
            $sliceBytes = filesize($slicePath);
            $sliceHashHex = hash_file('sha256', $slicePath);
            if (! is_int($sliceBytes) || $sliceBytes < 1 || ! is_string($sliceHashHex) || $sliceBytes > $hub->maxUploadBytes) {
                throw new OperationDenied('agenthub_upload_input_rejected');
            }
            $stream = fopen($slicePath, 'rb');
            if (! is_resource($stream)) {
                throw $this->temporaryUploadFailure($execution);
            }
            try {
                $fileId = $this->client->uploadFileStream(
                    $this->network->forExecution($hub, $execution, $run),
                    $filename,
                    $stream,
                    $sliceBytes,
                    $sliceHashHex,
                );
            } catch (OutboundUnavailable $unavailable) {
                if ($unavailable->outcome->lastRequestId === null) {
                    throw $unavailable;
                }

                throw $this->temporaryUploadFailure($execution);
            } catch (OperationDenied $denied) {
                if ($denied->getMessage() === 'agenthub_upload_integrity_mismatch') {
                    throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
                }
                if ($denied->getMessage() !== 'provider_unavailable') {
                    throw $denied;
                }

                throw $this->temporaryUploadFailure($execution);
            } finally {
                fclose($stream);
            }

            return [$fileId, $sliceBytes, $sliceHashHex];
        } finally {
            foreach ($createdSlicePaths as $slicePath) {
                @unlink($slicePath);
            }
            @unlink($tmpSource);
        }
    }

    private function streamSourcePdfToTempFile(LedgerRow $blob, string $targetPath, ExecutionContext $execution): void
    {
        try {
            $readStream = Storage::disk($blob->string('disk'))->readStream($blob->string('object_key'));
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }
        if (! is_resource($readStream)) {
            throw $this->temporaryUploadFailure($execution);
        }
        $writeStream = fopen($targetPath, 'wb');
        if (! is_resource($writeStream)) {
            fclose($readStream);
            throw new DependencyUnavailable(Dependency::Storage);
        }

        $hashCtx = hash_init('sha256');
        $firstChunk = true;
        $totalBytes = 0;
        try {
            while (! feof($readStream)) {
                $execution->tick();
                $chunk = fread($readStream, 65_536);
                if ($chunk === false) {
                    throw new DependencyUnavailable(Dependency::Storage);
                }
                if ($chunk === '') {
                    continue;
                }
                if ($firstChunk) {
                    $firstChunk = false;
                    if (! str_starts_with($chunk, '%PDF-')) {
                        throw new OperationDenied('agenthub_upload_input_rejected');
                    }
                }
                $totalBytes += strlen($chunk);
                hash_update($hashCtx, $chunk);
                if (fwrite($writeStream, $chunk) === false) {
                    throw new DependencyUnavailable(Dependency::Storage);
                }
            }
        } finally {
            fclose($readStream);
            fclose($writeStream);
        }

        if ($firstChunk || $totalBytes < 1 || ! hash_equals($blob->string('blob_hash'), hash_final($hashCtx))) {
            throw new DependencyUnavailable(Dependency::Storage);
        }
    }

    private function sliceOffsetPromptNote(DocumentExtractionInput $input): string
    {
        $sliceStart = $input->sliceStartPage ?? 1;
        $sliceEnd = $input->sliceEndPage ?? $sliceStart;
        $targetStart = $input->targetStartPage ?? $sliceStart;
        $targetEnd = $input->targetEndPage ?? $sliceEnd;
        $lead = $input->contextLeadPages ?? 0;
        $estimateNote = $input->estimateOrdinal !== null ? ", смета #{$input->estimateOrdinal}" : '';
        $note = "\n\n[PDF SLICE {$input->sliceIndex}{$estimateNote}: файл содержит оригинальные страницы {$sliceStart}..{$sliceEnd}; "
            ."извлекай строки только с целевых страниц {$targetStart}..{$targetEnd} и указывай оригинальные 1-based номера страниц в source_location]";
        if ($lead > 0 && $targetStart > $sliceStart) {
            $leadEnd = $targetStart - 1;
            $note .= " [Первые {$lead} стр. ({$sliceStart}..{$leadEnd}) — только read-only контекст шапки/переноса позиций, не дублируй их строки]";
        }

        return $note;
    }

    private function temporaryUploadFailure(ExecutionContext $execution): OperationDenied
    {
        $previous = $this->transitions->countWorkDeferrals($execution->lease()->workId, DeferralReason::ProviderUploadUnavailable);

        return new OperationDenied($previous + 1 >= self::MAX_UPLOAD_ATTEMPTS
            ? 'agenthub_upload_attempts_exhausted' : 'provider_upload_unavailable');
    }

    /**
     * @param  list<array{file_id: string, role?: string}>  $extraAttachments
     * @param  list<array{string, int, string}>  $extraAttachmentDigests
     */
    private function submitAttachedOperation(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        PinnedLlmContext $llmContext,
        CanonicalSchema $schema,
        LedgerRow $blob,
        string $filename,
        string $fileId,
        string $system,
        string $user,
        ExtractionProgress|AttachedDocumentUpload $progress,
        ?int $uploadBytes = null,
        ?string $uploadHashHex = null,
        array $extraAttachments = [],
        array $extraAttachmentDigests = [],
    ): never {
        $lease = $execution->lease();
        $connection = $this->connections->for($llmContext);
        $reaskOrdinal = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
        $effectiveSystem = $system;
        $effectiveUser = $user;
        $taskPurpose = null;
        $targetIdentity = null;
        if ($progress instanceof AttachedDocumentUpload && $progress->pendingRepairPayload !== null) {
            $effectiveSystem = $this->composeRepairSystem($system);
            $effectiveUser = $this->composeRepairUser($user, $progress->pendingRepairPayload);
            $taskPurpose = TaskPurpose::Repair->value;
            $targetIdentity = SectionRepairTarget::payloadTargetIdentity($progress->pendingRepairPayload);
        }
        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $run->id->value,
                taskPurpose: $taskPurpose,
                targetIdentity: $targetIdentity,
            ),
            context: $llmContext,
            pricing: $connection->pricing,
            consumerCorrelationId: $lease->workId->value->value,
            documentVersionId: $run->documentVersionId,
        );
        $wire = $this->codec->compile($plan, $connection->origin, $effectiveSystem, $effectiveUser, $schema->object(), $fileId, $extraAttachments);
        $this->async->submit(
            $run,
            $execution,
            $wire,
            $fileId,
            [
                [$filename, $uploadBytes ?? $blob->int('size_bytes'), $uploadHashHex ?? $blob->string('blob_hash')],
                ...$extraAttachmentDigests,
            ],
        );
    }

    /**
     * Generates and uploads a compact `agelto_reference.txt` bundle via `agelto-doc-kit`
     * when enabled, giving CLI agents pre-extracted coordinates without burning tokens.
     *
     * @return array{string, string, int, string}|null
     */
    private function maybeUploadReferenceBundle(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
    ): ?array {
        $enabled = ($llmContext->options['attach_reference_bundle'] ?? config('llm.agenthub.attach_reference_bundle', false)) === true;
        if (! $enabled) {
            return null;
        }

        $ext = strtolower(pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'xlsx', 'xlsm', 'xls', 'xlsb', 'ods'], true)) {
            return null;
        }

        $runner = new DocKitRunner;
        if (! $runner->isAvailable()) {
            return null;
        }

        $tmpSource = PipelineTemporaryFile::create('dockit_src_', $ext);
        try {
            $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution);
            $pageRange = ($ext === 'pdf' && $input->sliceStartPage !== null)
                ? sprintf('%d..%d', $input->sliceStartPage, $input->sliceEndPage ?? $input->sliceStartPage)
                : null;
            $bundle = $runner->prepareReferenceBundle($tmpSource, $pageRange);
            if ($bundle instanceof DocKitFailure) {
                ProcessLog::deliveryWarning('reference_bundle_skipped', [
                    'analysis_run_id' => $input->analysisRunId->value,
                    'reason' => FailureNode::code($bundle),
                    'recovery' => $bundle->recovery()->value,
                ]);

                return null;
            }
            if (strlen($bundle) > $hub->maxUploadBytes) {
                return null;
            }
            $refFilename = 'agelto_reference.txt';
            $refSha256 = hash('sha256', $bundle);
            $refBytes = strlen($bundle);
            $refFileId = $this->client->uploadFile(
                $this->network->forExecution($hub, $execution, $run),
                $refFilename,
                $bundle,
            );

            return [$refFileId, $refFilename, $refBytes, $refSha256];
        } catch (\Throwable $failure) {
            // Reference bundle is strictly a best-effort accelerator; never block primary extraction,
            // but keep the failure visible: a silent skip hides a broken doc-kit or AgentHub upload.
            ProcessLog::deliveryWarning('reference_bundle_skipped', [
                'analysis_run_id' => $input->analysisRunId->value,
                'reason' => 'exception',
                'exception' => $failure::class,
            ]);

            return null;
        } finally {
            @unlink($tmpSource);
        }
    }

    private function composeRepairSystem(string $baseSystem): string
    {
        try {
            $container = Container::getInstance();
            $prompts = $this->prompts ?? ($container->bound(PromptComposer::class) ? $container->make(PromptComposer::class) : null);
            $promptRead = $this->promptRead ?? ($container->bound(PromptReadRepository::class) ? $container->make(PromptReadRepository::class) : null);
            $scopes = $this->scopes ?? ($container->bound(PromptScopeRegistry::class) ? $container->make(PromptScopeRegistry::class) : null);
            if ($prompts !== null && $promptRead !== null && $scopes !== null) {
                $step = $scopes->promptStepFor(AiDocumentType::Estimate, ReaskPolicy::REPAIR_PROMPT_STEP);
                $resolved = $promptRead->activeForSteps($step->compositionChain(), $step->documentTypeScope());
                $composed = $prompts->compose($step, resolvedPrompts: $resolved);
                if ($composed->systemPart !== '') {
                    return $baseSystem."\n\n".$composed->systemPart;
                }
            }
        } catch (\Throwable) {
            // Fall through to compact inline repair instruction if optional DB prompts are unavailable.
        }

        return $baseSystem."\n\nВыполни точечный ремонт (`extraction:repair`) только проблемного раздела по JSON-diff, без подгонки чисел.";
    }

    /** @param array<string, mixed> $repairPayload */
    private function composeRepairUser(string $baseUser, array $repairPayload): string
    {
        return $baseUser."\n\nРЕЖИМ ТОЧЕЧНОГО РЕМОНТА (extraction:repair):\n".CanonicalJson::encode($repairPayload);
    }

    /**
     * Merges ONLY authorized targeted estimates/sections/rows from a repair response into `$baseCanonical`.
     * Untargeted estimates and untargeted sections/rows are preserved unchanged.
     *
     * @param  array<string, mixed>  $baseCanonical
     * @param  array<string, mixed>  $repairCanonical
     * @param  array<string, mixed>  $repairPayload
     * @return array<string, mixed>
     */
    private function mergeAuthorizedRepairTargets(array $baseCanonical, array $repairCanonical, array $repairPayload): array
    {
        $rawTargets = is_array($repairPayload['targets'] ?? null) ? $repairPayload['targets'] : [];
        if ($rawTargets === []) {
            return $baseCanonical;
        }

        /** @var array<int, list<array<string, mixed>>> $targetsByOrdinal */
        $targetsByOrdinal = [];
        foreach ($rawTargets as $t) {
            if (! is_array($t)) {
                continue;
            }
            $ordinal = is_int($t['estimate_ordinal'] ?? null) && $t['estimate_ordinal'] >= 1 ? $t['estimate_ordinal'] : 1;
            $targetsByOrdinal[$ordinal][] = $this->toStringKeyedArray($t);
        }

        $baseEstimates = array_values((array) ($baseCanonical['estimates'] ?? []));
        $repairEstimates = array_values((array) ($repairCanonical['estimates'] ?? []));
        $mergedEstimates = [];

        foreach ($baseEstimates as $index => $baseEstimate) {
            if (! is_array($baseEstimate)) {
                continue;
            }
            $ordinal = $index + 1;
            $ordinalTargets = $targetsByOrdinal[$ordinal] ?? [];
            if ($ordinalTargets === []) {
                // Keep untargeted estimates untouched.
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $repairEstimate = $this->resolveMatchingRepairEstimate($repairEstimates, $index, $ordinalTargets);
            if ($repairEstimate === null) {
                $mergedEstimates[] = $baseEstimate;

                continue;
            }

            $baseRows = array_values(array_filter((array) ($baseEstimate['rows'] ?? []), 'is_array'));
            $repairRows = array_values(array_filter((array) ($repairEstimate['rows'] ?? []), 'is_array'));

            $authorizedRowIndexes = [];
            $authorizedSectionNorms = [];
            $includeRootTotals = false;

            foreach ($ordinalTargets as $target) {
                foreach ((array) ($target['anomalous_row_indexes'] ?? []) as $rowIdx) {
                    if (is_int($rowIdx)) {
                        $authorizedRowIndexes[$rowIdx] = true;
                    }
                }
                $sectionId = is_string($target['section_id'] ?? null) ? trim($target['section_id']) : '';
                $sectionIdentity = is_string($target['section_identity'] ?? null) ? trim($target['section_identity']) : '';
                $normalizedFromIdentity = null;
                if ($sectionIdentity !== '' && preg_match('/^estimate:\d+:(.+)$/', $sectionIdentity, $m) === 1) {
                    $normalizedFromIdentity = $m[1];
                }

                if ($sectionId === 'root' || $normalizedFromIdentity === 'root') {
                    $includeRootTotals = true;
                } elseif ($normalizedFromIdentity !== null) {
                    $authorizedSectionNorms[$this->normalizeSectionKey($normalizedFromIdentity)] = true;
                } elseif ($sectionId !== '') {
                    $authorizedSectionNorms[$this->normalizeSectionKey($sectionId)] = true;
                }
            }

            // Build section-matched or index-matched replacements from `$repairRows`.
            // When rows carry explicit `section_title`/`section_id`, match strictly on those fields;
            // otherwise (standard v2 schema without `section_title`), track sections via `row_type === 'section_header'` (`name`).
            $hasExplicitSectionField = $this->rowsCarryExplicitSectionTitle($baseRows) || $this->rowsCarryExplicitSectionTitle($repairRows);
            $repairByRowIndex = [];
            $repairBySection = [];
            $activeRepairSection = '';
            foreach ($repairRows as $rRow) {
                if (is_int($rRow['row_index'] ?? null)) {
                    $repairByRowIndex[(int) $rRow['row_index']] = $rRow;
                }
                $rSection = $this->resolveRowSectionNorm($rRow, $activeRepairSection, useHeaderFallback: ! $hasExplicitSectionField);
                if ($rSection !== '') {
                    $repairBySection[$rSection][] = $rRow;
                }
            }

            $mergedRows = [];
            $replacedSections = [];
            $hasAnySectionTarget = $authorizedSectionNorms !== [];
            $activeBaseSection = '';

            foreach ($baseRows as $bRow) {
                $bIdx = is_int($bRow['row_index'] ?? null) ? (int) $bRow['row_index'] : null;
                $bSectionNorm = $this->resolveRowSectionNorm($bRow, $activeBaseSection, useHeaderFallback: ! $hasExplicitSectionField);
                $inTargetedSection = $bSectionNorm !== '' && isset($authorizedSectionNorms[$bSectionNorm]);

                if ($inTargetedSection) {
                    if (! isset($replacedSections[$bSectionNorm])) {
                        $replacementSlice = $repairBySection[$bSectionNorm] ?? [];
                        if ($replacementSlice === [] && $repairBySection === [] && count($authorizedSectionNorms) === 1 && count($repairEstimates) === 1 && $repairRows !== []) {
                            // Repair returned a sub-slice containing only the targeted section without section_title repetition.
                            $replacementSlice = $repairRows;
                        }
                        if ($replacementSlice !== []) {
                            $replacedSections[$bSectionNorm] = true;
                            foreach ($replacementSlice as $repRow) {
                                $mergedRows[] = $repRow;
                            }

                            continue;
                        }
                    } else {
                        // Already spliced the replacement slice for this section.
                        continue;
                    }
                    $mergedRows[] = $bRow;

                    continue;
                }

                if (! $hasAnySectionTarget && $bIdx !== null && isset($authorizedRowIndexes[$bIdx]) && isset($repairByRowIndex[$bIdx])) {
                    $mergedRows[] = $repairByRowIndex[$bIdx];

                    continue;
                }

                $mergedRows[] = $bRow;
            }

            // Append any newly restored section rows if the targeted section had 0 rows in baseCanonical.
            foreach ($authorizedSectionNorms as $secNorm => $_) {
                if (! isset($replacedSections[$secNorm]) && isset($repairBySection[$secNorm])) {
                    foreach ($repairBySection[$secNorm] as $repRow) {
                        $mergedRows[] = $repRow;
                    }
                }
            }

            $updatedEstimate = $baseEstimate;
            $updatedEstimate['rows'] = $mergedRows;
            if ($includeRootTotals && is_array($repairEstimate['totals'] ?? null) && $repairEstimate['totals'] !== []) {
                $updatedEstimate['totals'] = $repairEstimate['totals'];
            }
            $mergedEstimates[] = $updatedEstimate;
        }

        $baseCanonical['estimates'] = $mergedEstimates;

        return $baseCanonical;
    }

    /**
     * @param  list<mixed>  $repairEstimates
     * @param  list<array<string, mixed>>  $ordinalTargets
     * @return ?array<string, mixed>
     */
    private function resolveMatchingRepairEstimate(array $repairEstimates, int $index, array $ordinalTargets): ?array
    {
        if (isset($repairEstimates[$index]) && is_array($repairEstimates[$index])) {
            return $this->toStringKeyedArray($repairEstimates[$index]);
        }
        if (count($repairEstimates) === 1 && is_array($repairEstimates[0])) {
            return $this->toStringKeyedArray($repairEstimates[0]);
        }
        foreach ($ordinalTargets as $t) {
            $sectionId = is_string($t['section_id'] ?? null) ? $this->normalizeSectionKey($t['section_id']) : '';
            foreach ($repairEstimates as $cand) {
                if (! is_array($cand)) {
                    continue;
                }
                $activeCandSection = '';
                foreach ((array) ($cand['rows'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowNorm = $this->resolveRowSectionNorm($row, $activeCandSection);
                    if ($sectionId !== '' && $rowNorm === $sectionId) {
                        return $this->toStringKeyedArray($cand);
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @return array<string, mixed>
     */
    private function toStringKeyedArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<mixed, mixed>>  $rows
     */
    private function rowsCarryExplicitSectionTitle(array $rows): bool
    {
        foreach ($rows as $row) {
            if (is_string($row['section_title'] ?? null) && trim($row['section_title']) !== '') {
                return true;
            }
            if (is_string($row['section_id'] ?? null) && trim($row['section_id']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the normalized section key for a row, supporting both explicit `section_title`/`section_id`
     * and the canonical v2/v3 layout where sections begin at `row_type === 'section_header'` (`name`).
     *
     * @param  array<mixed, mixed>  $row
     */
    private function resolveRowSectionNorm(array $row, string &$activeSectionNorm, bool $useHeaderFallback = true): string
    {
        foreach (['section_title', 'section_id'] as $explicitKey) {
            if (is_string($row[$explicitKey] ?? null) && trim($row[$explicitKey]) !== '') {
                $norm = $this->normalizeSectionKey($row[$explicitKey]);
                if ($norm !== '') {
                    $activeSectionNorm = $norm;

                    return $norm;
                }
            }
        }

        if (! $useHeaderFallback) {
            return '';
        }

        $rowType = is_string($row['row_type'] ?? null) ? $row['row_type'] : null;
        if ($rowType === 'section_header') {
            $headerTitle = is_string($row['name'] ?? null) ? $row['name'] : '';
            $norm = $this->normalizeSectionKey($headerTitle);
            if ($norm !== '') {
                $activeSectionNorm = $norm;
            }
        }

        return $activeSectionNorm;
    }

    private function normalizeSectionKey(string $title): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }

    private function prepareAttachedRepairUpperBound(
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
        string $system,
        string $user,
        VerificationResult $verification,
    ): ?string {
        try {
            $connection = $this->connections->for($llmContext);
            $upperBound = EstimateBcMath::parse($connection->pricing->upperBound);
            if ($upperBound === null) {
                return null;
            }
            if ($verification->repairTargets === [] && ! $verification->hasMonetaryDiscrepancy()) {
                return '0.00000000';
            }

            return bcadd($upperBound, '0', 8);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return numeric-string|null */
    private function nullableReceiptCostUsd(VerifiedReceipt $receipt): ?string
    {
        $cost = $receipt->assessment->cost;
        if ($cost === null) {
            return null;
        }
        $parsed = EstimateBcMath::parse($cost);

        return $parsed !== null && bccomp($parsed, '0', 8) >= 0 ? bcadd($parsed, '0', 8) : null;
    }

    private function resolveRequests(): ?AnalysisRequestRepository
    {
        if ($this->requests !== null) {
            return $this->requests;
        }
        try {
            return Container::getInstance()->make(AnalysisRequestRepository::class);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveContextBuilder(): VerificationContextBuilder
    {
        if ($this->contextBuilder !== null) {
            return $this->contextBuilder;
        }
        try {
            return Container::getInstance()->make(VerificationContextBuilder::class);
        } catch (\Throwable) {
            return new VerificationContextBuilder;
        }
    }

    private function analysisTrack(AnalysisRunSnapshot $run): ?string
    {
        $row = LedgerRow::one('SELECT analysis_track FROM prc_analysis_runs WHERE id = ?', [$run->id->value]);

        return $row?->nullableString('analysis_track');
    }
}
