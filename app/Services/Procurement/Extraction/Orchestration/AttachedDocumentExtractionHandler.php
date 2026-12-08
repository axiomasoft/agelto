<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\AgentHub\AgentHubJobClient;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Providers\AgentHubWireCodec;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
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
                $connection = $this->connections->for($llmContext);
                $plan = new ProviderOperationPlan(
                    identity: new RequestIdentity($input->recipeHash->hex, $lease->inputHash->hex, OperationPurpose::Generate, 0, $run->id->value),
                    context: $llmContext,
                    pricing: $connection->pricing,
                    consumerCorrelationId: $lease->workId->value->value,
                    documentVersionId: $run->documentVersionId,
                );
                $wire = $this->codec->compile($plan, $connection->origin, $system, $user, $schema->object(), $fileId);
                $this->async->submit($run, $execution, $wire, $fileId, [[$filename, $uploadBytes, $uploadHashHex]]);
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
        try {
            $result = $this->codec->decodeGeneration($receipt)->modelJson;
            $canonical = $this->contract->validate(
                raw: $result,
                schema: $schema,
                arithmetic: $run->recipe->arithmetic,
                validateWholeEstimateTotals: $input->sliceIndex === null,
            );
            $remote = $this->codec->remoteReceipt($receipt);
            $jobId = $remote['job_id'] ?? null;
            if (! is_string($jobId)) {
                throw new \JsonException('Missing AgentHub job ID.');
            }

            return new StageSucceeded(new DocumentExtractionCompleted(
                new ProcessUuid($receipt->call->authorization->physicalCallId), new ProcessUuid($jobId),
                $sourceHash, new ContentHash(hash('sha256', $result)), CanonicalJson::encode($canonical),
            ));
        } catch (\InvalidArgumentException|\JsonException $failure) {
            $this->async->consumeSettledLinkage($execution, $receipt);
            ProcessLog::deliveryWarning('attached_extraction_response_invalid', [
                'stage' => 'extraction',
                'physical_call_id' => $receipt->call->authorization->physicalCallId,
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::AiResponseInvalid);
        }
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
}
