<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\UploadEscalationMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Analysis\Recovery\LogicalRetry;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Support\Database\TransactionGuard;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Process\FailureClassifier;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/** Доставка уже назначенного вложения. Границы берутся только из сохранённого входа работы. */
final readonly class LegacyAttachmentTransport
{
    private const int MAX_UPLOAD_ATTEMPTS = 3;

    public function __construct(
        private AgentHubAsyncGeneration $async,
        private AgeltoAgentHubClient $client,
        private AgentHubNetwork $network,
        private AnalysisProviderConnections $connections,
        private AgentHubWireCodec $codec,
        private TransitionRepository $transitions,
        private AnalysisRequestRepository $requests,
        private ?PdfPageSlicer $pdfSlicer = null,
        private ?PromptComposer $prompts = null,
        private ?PromptReadRepository $promptRead = null,
        private ?PromptScopeRegistry $scopes = null,
    ) {}

    public function upload(LedgerRow $blob, AgeltoAgentHubConnection $hub, ExecutionContext $execution, AnalysisRunSnapshot $run, string $filename): string
    {
        TransactionGuard::forbidActive('Attached document object I/O');
        if ($blob->int('size_bytes') > $hub->maxUploadBytes) {
            throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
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
            if ($denied->getMessage() === OperationDenialCode::AgentHubUploadIntegrityMismatch->value) {
                ProcessLog::deliveryWarning('attached_blob_integrity_mismatch', [
                    'disk' => $blob->string('disk'),
                    'expected_bytes' => $blob->int('size_bytes'),
                ]);

                throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
            }
            if ($denied->getMessage() !== OperationDenialCode::ProviderUnavailable->value) {
                throw $denied;
            }

            throw $this->temporaryUploadFailure($execution);
        } finally {
            fclose($stream);
        }
    }

    /** @return array{string, int, string} */
    public function uploadSlice(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgeltoAgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        string $filename,
    ): array {
        TransactionGuard::forbidActive('Attached document slice I/O');
        $tmpSource = PipelineTemporaryFile::create('attached_src_', 'pdf');
        $slicePath = null;
        try {
            $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution);
            $sliceStart = $input->sliceStartPage ?? throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
            $sliceEnd = $input->sliceEndPage ?? throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
            $slicer = $this->pdfSlicer ?? new PdfPageSlicer;
            $deadlineAt = microtime(true) + max(1.0, $execution->remainingSlice()->milliseconds / 1000.0);
            $pages = $slicer->pageCount($tmpSource, $deadlineAt, $execution);
            if ($sliceStart < 1 || $sliceEnd < $sliceStart || $sliceEnd > $pages || $sliceEnd - $sliceStart + 1 > 120) {
                throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
            }
            // Для старой квитанции важен хеш исходных байтов. Не переписываем
            // через qpdf документ, если закреплённый диапазон совпадает с файлом.
            $slicePath = $sliceStart === 1 && $sliceEnd === $pages
                ? $tmpSource
                : $slicer->sliceRange($tmpSource, $sliceStart, $sliceEnd, $deadlineAt, $execution);
            clearstatcache(true, $slicePath);
            $sliceBytes = filesize($slicePath);
            $sliceHashHex = hash_file('sha256', $slicePath);
            if (! is_int($sliceBytes) || $sliceBytes < 1 || ! is_string($sliceHashHex) || $sliceBytes > $hub->maxUploadBytes) {
                throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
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
                if ($denied->getMessage() === OperationDenialCode::AgentHubUploadIntegrityMismatch->value) {
                    throw new DependencyUnavailable(Dependency::Storage, previous: $denied);
                }
                if ($denied->getMessage() !== OperationDenialCode::ProviderUnavailable->value) {
                    throw $denied;
                }

                throw $this->temporaryUploadFailure($execution);
            } finally {
                fclose($stream);
            }

            return [$fileId, $sliceBytes, $sliceHashHex];
        } finally {
            if ($slicePath !== null && $slicePath !== $tmpSource) {
                @unlink($slicePath);
            }
            @unlink($tmpSource);
        }
    }

    private function streamSourcePdfToTempFile(LedgerRow $blob, string $targetPath, ExecutionContext $execution, bool $requirePdfHeader = true): void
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
                    if ($requirePdfHeader && ! str_starts_with($chunk, '%PDF-')) {
                        throw new OperationDenied(OperationDenialCode::AgentHubUploadInputRejected->value);
                    }
                }
                hash_update($hashCtx, $chunk);
                if (fwrite($writeStream, $chunk) === false) {
                    throw new DependencyUnavailable(Dependency::Storage);
                }
            }
        } finally {
            fclose($readStream);
            fclose($writeStream);
        }

        if ($firstChunk || ! hash_equals($blob->string('blob_hash'), hash_final($hashCtx))) {
            throw new DependencyUnavailable(Dependency::Storage);
        }
    }

    private function temporaryUploadFailure(ExecutionContext $execution): OperationDenied
    {
        $previous = $this->transitions->countWorkDeferrals($execution->lease()->workId, DeferralReason::ProviderUploadUnavailable);

        return new OperationDenied($previous + 1 >= self::MAX_UPLOAD_ATTEMPTS
            ? OperationDenialCode::AgentHubUploadAttemptsExhausted->value : OperationDenialCode::ProviderUploadUnavailable->value);
    }

    /**
     * @param  list<array{file_id: string, role?: string}>  $extraAttachments
     * @param  list<array{string, int, string}>  $extraAttachmentDigests
     */
    public function submit(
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
        ?string $workScope = null,
    ): never {
        $lease = $execution->lease();
        $connection = $this->connections->for($llmContext);
        $reaskOrdinal = $progress instanceof AttachedDocumentUpload ? $progress->reaskCount : 0;
        $effectiveSystem = $system;
        $effectiveUser = $user;
        $taskPurpose = null;
        $targetIdentity = null;
        if ($progress instanceof AttachedDocumentUpload && $progress->escalationMode === UploadEscalationMode::SecondOpinion->value) {
            $effectiveSystem = $this->composeSecondOpinionSystem($system);
            $effectiveUser = $this->composeSecondOpinionUser($user, $progress->pendingRepairPayload ?? []);
            $taskPurpose = EscalatedPurpose::ExtractionSecondOpinion->value;
            $targetIdentity = 'second_opinion';
        } elseif ($progress instanceof AttachedDocumentUpload && $progress->pendingRepairPayload !== null) {
            $effectiveSystem = $this->composeRepairSystem($system);
            $effectiveUser = $this->composeRepairUser($user, $progress->pendingRepairPayload);
            $taskPurpose = TaskPurpose::Repair->value;
            $targetIdentity = SectionRepairTarget::payloadTargetIdentity($progress->pendingRepairPayload);
        }
        $requests = $this->requests;
        $replayIntentId = $requests->effectiveReplayIntentId($run->id, $lease->workId, $workScope);
        if ($taskPurpose === null) {
            $primaryIdentity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: TaskPurpose::AttachedFull->value,
                targetIdentity: $targetIdentity,
            );
            $legacyIdentity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: null,
                targetIdentity: $targetIdentity,
            );
            $identity = $requests->logicalRequestIdForKey($primaryIdentity->logicalKey) === null
                && $requests->logicalRequestIdForKey($legacyIdentity->logicalKey) !== null
                ? $legacyIdentity
                : $primaryIdentity;
        } else {
            $identity = new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: $reaskOrdinal,
                replayIntentId: $replayIntentId,
                taskPurpose: $taskPurpose,
                targetIdentity: $targetIdentity,
            );
        }
        $plan = new ProviderOperationPlan(
            identity: LogicalRetry::forRequest($lease->workId, $identity),
            context: $llmContext,
            pricing: $connection->pricing,
            consumerCorrelationId: $lease->workId->value->value,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );
        $wire = $this->codec->compile(
            $plan, $connection->origin, $effectiveSystem, $effectiveUser, $schema->object(), $fileId, $extraAttachments,
            isSlice: $progress instanceof AttachedDocumentUpload && $progress->sliceIndex !== null,
        );
        $this->async->submit(
            $run,
            $execution,
            $wire,
            $fileId,
            [
                [$filename, $uploadBytes ?? $blob->int('size_bytes'), $uploadHashHex ?? $blob->string('blob_hash')],
                ...$extraAttachmentDigests,
            ],
            $workScope,
        );
    }

    /**
     * Generates and uploads a compact `agelto_reference.txt` bundle via `agelto-doc-kit`
     * when enabled, giving CLI agents pre-extracted coordinates without burning tokens.
     *
     * @return array{string, string, int, string}|null
     */
    public function maybeUploadReferenceBundle(
        DocumentExtractionInput $input,
        LedgerRow $blob,
        AgeltoAgentHubConnection $hub,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        PinnedLlmContext $llmContext,
    ): ?array {
        $enabled = filter_var(
            $llmContext->options['attach_reference_bundle'] ?? config('llm.agenthub.attach_reference_bundle', false),
            FILTER_VALIDATE_BOOLEAN,
        );
        if (! $enabled) {
            return null;
        }

        $ext = strtolower(pathinfo($blob->string('filename'), PATHINFO_EXTENSION));
        $docKitExts = ['pdf', 'xlsx', 'xlsm', 'xls', 'xlsb', 'ods'];

        $tmpSource = null;
        try {
            $bundle = null;
            $maxBytes = min(DocKitRunner::DEFAULT_REFERENCE_BYTES, $hub->maxUploadBytes);
            $startPage = $ext === 'pdf' ? $input->sliceStartPage : null;
            $endPage = $startPage === null ? null : ($input->sliceEndPage ?? $startPage);
            if (in_array($ext, $docKitExts, true)) {
                $runner = new DocKitRunner;
                if ($runner->isAvailable()) {
                    $tmpSource = PipelineTemporaryFile::create('dockit_src_', $ext);
                    $this->streamSourcePdfToTempFile($blob, $tmpSource, $execution, $ext === 'pdf');
                    $pageRange = $startPage === null ? null : sprintf('%d..%d', $startPage, $endPage);
                    $rawBundle = $runner->prepareReferenceBundle($tmpSource, $pageRange, $maxBytes, $execution);
                    if ($rawBundle instanceof DocKitFailure) {
                        $classifiedBundle = FailureClassifier::describe($rawBundle);
                        ProcessLog::deliveryWarning('reference_bundle_skipped', [
                            'analysis_run_id' => $input->analysisRunId->value,
                            'reason' => FailureNode::code($rawBundle),
                            'recovery' => $rawBundle->recovery()->value,
                            'failure_code' => $classifiedBundle['failure_code'],
                            'failure_recovery' => $classifiedBundle['failure_recovery'],
                        ]);
                    } else {
                        $bundle = $rawBundle;
                    }
                }
            }
            $ocr = null;
            if (ReferenceBundle::needsOcr($bundle)) {
                try {
                    // OCR_PAGES uses absolute page numbers, including for sliced PDFs.
                    $ocr = PreparedReference::loadPreparedReferenceText(
                        $run->documentVersionId,
                        representationId: $run->representationId,
                        expectedHash: $run->representationHash->hex,
                    );
                    if ($ocr === null) {
                        ProcessLog::deliveryWarning('reference_bundle_ocr_skipped', [
                            'analysis_run_id' => $input->analysisRunId->value,
                            'reason' => 'pinned_representation_unavailable',
                        ]);
                    }
                } catch (ExecutionInterrupted|ToolCleanupUnconfirmed $failure) {
                    throw $failure;
                } catch (\Throwable $failure) {
                    ProcessLog::deliveryWarning('reference_bundle_ocr_skipped', [
                        'analysis_run_id' => $input->analysisRunId->value,
                        'reason' => 'exception',
                        'exception' => $failure::class,
                    ]);
                }
            }
            $reference = ReferenceBundle::assemble($bundle, $ocr, $maxBytes, $startPage, $endPage);
            if ($reference->ocrTruncated) {
                ProcessLog::deliveryWarning('reference_bundle_ocr_truncated', [
                    'analysis_run_id' => $input->analysisRunId->value,
                    'reason' => 'TRUNCATED_AT_BYTE_LIMIT',
                    'max_bytes' => $maxBytes,
                ]);
            }
            $bundle = $reference->content;
            if ($bundle === null || strlen($bundle) > $maxBytes) {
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
        } catch (ExecutionInterrupted|ToolCleanupUnconfirmed $failure) {
            throw $failure;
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
            if ($tmpSource !== null) {
                @unlink($tmpSource);
            }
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

    private function composeSecondOpinionSystem(string $baseSystem): string
    {
        return $baseSystem."\n\nВыполни независимую полную проверку и извлечение смет (`extraction:second_opinion`) напрямую по прикреплённому документу без подгонки чисел.";
    }

    /** @param array<string, mixed> $diagnosticPayload */
    private function composeSecondOpinionUser(string $baseUser, array $diagnosticPayload): string
    {
        return $baseUser."\n\nРЕЖИМ НЕЗАВИСИМОЙ ВТОРОЙ ПРОВЕРКИ (extraction:second_opinion): "
            ."прочитай прикреплённый файл заново и верни полный канонический JSON без пропусков. Диагностика первичного прогона для сверки:\n"
            .CanonicalJson::encode($diagnosticPayload);
    }
}
