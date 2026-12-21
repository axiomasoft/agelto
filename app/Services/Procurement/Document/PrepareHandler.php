<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\RestoredArchiveMember;
use App\Dto\Procurement\Document\Storage\RestoreAuthorization;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\PreparePayloadLimitExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Diagnostics\AttemptFailureRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrPublisher;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Dispatcher\StalledOcrCheckpoint;
use App\Services\Procurement\Prepare\Dispatcher\UnsupportedFormatStrategy;
use App\Services\Procurement\Prepare\LibreOfficeRetryPolicy;
use App\Services\Procurement\Prepare\PrepareReuseService;
use App\Services\Procurement\Prepare\PrepareStageDispatcher;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/** Fenced Process Core prepare handler dispatching all document formats via PrepareStageDispatcher. */
final readonly class PrepareHandler implements StageHandler
{
    public function __construct(
        private PreparePolicy $policy,
        private PdfPreparationTools $tools,
        private PrepareSourceRepository $sources,
        private PrepareStorageRepository $storage,
        private ArtifactGarbageCollector $gc,
        private ProcessClock $clock,
        private PrepareWorkspace $workspace,
        private PrepareStageDispatcher $dispatcher,
        private ?PrepareReuseService $reuse = null,
        private ?DocumentIrPublisher $irPublisher = null,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        try {
            return $this->prepare($input, $execution);
        } catch (PolicyUnavailableException) {
            return new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, $failure);
        }
    }

    private function prepare(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof PrepareInput) {
            throw new \InvalidArgumentException('Prepare input required.');
        }
        if ($this->policy->settingsUnavailable) {
            return new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        }
        if ($input->preparationRecipeHash != $this->policy->hash) {
            FailureClassifier::record(EstimatePipelineFailure::PreparationRecipeMismatch);

            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        }
        $execution->tick();
        $progress = $execution->lease()->checkpoint->stageProgress ?? new PrepareOcrCheckpoint;
        $stalled = $progress instanceof StalledOcrCheckpoint && $progress->consecutive >= StalledOcrCheckpoint::LIMIT;
        if ($progress instanceof StalledOcrCheckpoint) {
            $progress = $progress->manifest;
        }
        if (! $progress instanceof PrepareOcrCheckpoint) {
            throw new \InvalidArgumentException('Wrong preparation checkpoint.');
        }
        $restore = ArtifactRepairRepository::restoreAuthorization($execution->lease()->workId->value, $execution->lease()->generation);
        $source = $this->sources->get($input->documentVersionId);
        $version = app(DocumentActionRepository::class)->versionWithDocument($input->documentVersionId);
        if (! $version instanceof DocumentVersion || ! $version->document instanceof Document) {
            throw new \LogicException('Verified preparation source missing.');
        }

        if ($progress->sourceHash !== null && ($progress->sourceHash != $source->blob->hash || $progress->recipeHash != $input->preparationRecipeHash)) {
            FailureClassifier::record(EstimatePipelineFailure::PreparationRecipeMismatch);

            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        }
        $progress = $progress->withFullPageRange();
        if ($stalled || ($progress->sourceHash !== null && $progress->archiveNextOrdinal === null && $progress->pending === [] && ! $progress->coverage()->complete())) {
            FailureClassifier::record(EstimatePipelineFailure::DocumentQuality);

            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        $metadataEvidence = $this->dispatcher->inspectMetadata($version);
        if ($restore === null && $metadataEvidence !== null && ($metadataEvidence->reason !== null || $metadataEvidence->format === null)) {
            return UnsupportedFormatStrategy::outcomeForEvidence($source->head, $metadataEvidence);
        }

        try {
            $sheetFilter = new SpreadsheetSheetFilter;
            $rulesHash = PrepareReuseService::computeEffectiveRulesHash($sheetFilter, $this->policy);

            if ($restore === null && $progress->sourceHash === null) {
                $reused = ($this->reuse ?? new PrepareReuseService)->findReusable(
                    source: $source,
                    preparationRecipeHash: $input->preparationRecipeHash,
                    expectedRulesHash: $rulesHash,
                    policy: $this->policy,
                );
                if ($reused !== null && ! $this->shouldSkipGsfxContainerReuse($version, $reused->meta)) {
                    $this->touchDocumentIrBestEffort($source->blob->hash->hex);

                    return new StageSucceeded($reused);
                }
            }
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (PolicyUnavailableException $failure) {
            ProcessLog::deliveryWarning('prepare_policy_unavailable', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => $failure->getMessage(),
            ]);

            return new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        }

        // Admit the operation and reserve the workspace FIRST before staging/downloading from S3.
        // Includes setup, probes, all tools and persistence. Never add a fresh 200 seconds after setup.
        if (! $execution->canStart(Duration::seconds($this->policy->chainSeconds))
            || $execution->remainingSlice()->milliseconds < ($this->policy->chainSeconds + $this->policy->reserveSeconds) * 1000) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        }
        $deadline = $this->clock->monotonicNs() / 1e9 + $this->policy->chainSeconds;
        $setupDeadline = $this->clock->monotonicNs() / 1e9 + $this->policy->setupSeconds;
        $r = $this->storage->reserve($execution->lease(), $source->blob->sizeBytes);
        if ($r instanceof StageBlocked) {
            return $r;
        }
        if ($r === null) {
            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        }

        $keepOutput = false;
        $directory = null;
        try {
            $directory = $this->workspace->open($r->workspace);
            $stagedPath = $directory.'/source.staging';
            $this->stageSourceFile($source, $r->workspace, $stagedPath, $execution, $setupDeadline);
            $evidence = $this->dispatcher->inspect($version, localPath: $stagedPath);

            if ($restore !== null) {
                if ($evidence->reason !== null || $evidence->format === null) {
                    FailureClassifier::record(EstimatePipelineFailure::DocumentQuality);

                    return new StageBlocked(BlockedReason::DocumentQuality);
                }
                $this->restoreArchiveMember($version, $stagedPath, $evidence->format->value, $directory, $execution,
                    $restore, microtime(true) + max(0, $deadline - $this->clock->monotonicNs() / 1e9));

                return new StageSucceeded(new RestoredArchiveMember($input->documentVersionId));
            }

            if ($evidence->reason !== null || $evidence->format === null) {
                return UnsupportedFormatStrategy::outcomeForEvidence($source->head, $evidence);
            }

            $extension = $evidence->extension !== '' ? $evidence->extension : $evidence->format->value;
            $localSource = $directory.'/source.'.$extension;
            if (! @rename($stagedPath, $localSource)) {
                throw new ArtifactUnavailable('Preparation source rename failed.');
            }

            $outcome = $this->dispatcher->dispatch(
                source: $source,
                evidence: $evidence,
                reservations: $r,
                workspaceDir: $directory,
                execution: $execution,
                deadline: $deadline,
                setupDeadline: $setupDeadline,
                progress: $progress,
                recipeHash: $input->preparationRecipeHash,
                pdfTools: $this->tools,
                clock: $this->clock,
                sheetFilter: $sheetFilter,
            );

            if ($outcome instanceof StageSucceeded && $outcome->result instanceof PreparedDocument) {
                $keepOutput = true;
                $prepared = $outcome->result;
                $preparedWithRules = new PreparedDocument(
                    head: $prepared->head,
                    manifest: $prepared->manifest,
                    text: $prepared->text,
                    kind: $prepared->kind,
                    mime: $prepared->mime,
                    meta: [...$prepared->meta, 'rules_hash' => $rulesHash],
                    coverageUnit: $prepared->coverageUnit,
                    expandedChildDocumentIds: $prepared->expandedChildDocumentIds,
                    coverageTotal: $prepared->coverageTotal,
                    pageCount: $prepared->pageCount,
                    tokenEstimate: $prepared->tokenEstimate,
                    toolVersion: $prepared->toolVersion,
                );
                $this->publishDocumentIrBestEffort($source->blob->hash->hex, $version, $preparedWithRules);
                $outcome = new StageSucceeded($preparedWithRules);
            } elseif ($outcome instanceof StagePartial && $outcome->checkpoint instanceof PrepareOcrCheckpoint) {
                foreach ($outcome->checkpoint->batches as $batch) {
                    if ($batch->artifact->reservation->id == $r->output->id) {
                        $keepOutput = true;
                        break;
                    }
                }
            }

            return $outcome;
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (PolicyUnavailableException $failure) {
            ProcessLog::deliveryWarning('prepare_policy_unavailable', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => $failure->getMessage(),
            ]);

            return new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (ArchiveValidationException $failure) {
            $classified = FailureClassifier::record($failure->violation);
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => BlockedReason::DocumentQuality->value,
                'exception' => $failure::class,
                'failure_code' => $classified['failure_code'],
                'failure_recovery' => $classified['failure_recovery'],
            ]);

            return new StageBlocked(BlockedReason::DocumentQuality);
        } catch (ArchivePasswordProtectedException|ArchiveUnsupportedException) {
            FailureClassifier::record(EstimatePipelineFailure::DocumentQuality);

            return new StageBlocked(BlockedReason::DocumentQuality);
        } catch (ToolCleanupUnconfirmed|PreparePayloadLimitExceeded $failure) {
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => BlockedReason::ConverterPolicyIncompatible->value,
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        } catch (PreparationRecipeMismatch $failure) {
            $classified = FailureClassifier::record(EstimatePipelineFailure::PreparationRecipeMismatch);
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => BlockedReason::PreparationRecipeMismatch->value,
                'exception' => $failure::class,
                'failure_code' => $classified['failure_code'],
                'failure_recovery' => $classified['failure_recovery'],
            ]);

            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        } catch (DependencyUnavailable $failure) {
            if ($failure->dependency === Dependency::Storage) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

                return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
            }

            throw $failure;
        } catch (ArtifactUnavailable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (ToolFailed $failure) {
            if ($failure->tool !== 'libreoffice') {
                throw $failure;
            }
            $diagnostic = LibreOfficeRetryPolicy::diagnostic($failure);
            $previous = AttemptFailureRepository::recordConverterFailure($execution->lease(), $failure->tool, $diagnostic, $failure->exitCode);
            $outcome = LibreOfficeRetryPolicy::outcome($failure, $previous, $this->clock->dbNow());
            ProcessLog::deliveryWarning('prepare_converter_failed', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'tool' => $failure->tool,
                'reason' => $diagnostic,
                'exit_code' => $failure->exitCode,
                'attempt' => $previous + 1,
                'outcome' => $outcome->reason->value,
            ]);

            return $outcome;
        } catch (ToolUnavailable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Converter, $failure);

            return new StageDeferred(DeferralReason::ConverterUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } finally {
            $this->releaseTemporary($r->workspace, opened: $directory !== null);
            $this->releaseTemporary($r->spool, opened: false);
            if (! $keepOutput) {
                try {
                    $this->gc->cleanup($r->output);
                } catch (\Throwable $cleanupFailure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
                }
            }
        }
    }

    private function releaseTemporary(StorageReservationRequest $request, bool $opened): void
    {
        try {
            if ($opened ? $this->workspace->finish($request) : $this->gc->cleanup($request)) {
                return;
            }
        } catch (\Throwable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
        }

        try {
            if ($opened) {
                // finish() can fail writing php-finished before dropping this handler's flock.
                $this->workspace->clearFileWriter($request);
            }
            if (! $this->storage->retryTemporaryCleanup($request, $this->workspace, handlerFinished: true)) {
                ProcessLog::deliveryWarning('prepare_cleanup_pending', ['reservation_id' => $request->id->value]);
            }
        } catch (\Throwable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
        }
    }

    private function restoreArchiveMember(DocumentVersion $version, string $path, string $format, string $directory,
        ExecutionContext $execution, RestoreAuthorization $restore, float $deadline): void
    {
        $blob = $restore->blob;
        $output = app(ArchiveStrategy::class)->extractExistingMember($version, $path, $format, $directory,
            $restore->archiveMemberPath ?? throw new \LogicException('Expected an archive restore.'), $blob->sizeBytes, $deadline, $execution);
        $execution->tick();
        $reservation = app(StorageCapacityRepository::class)->reserveStoredUpload(disk: $blob->disk, sizeBytes: $blob->sizeBytes);
        try {
            $stream = fopen($output, 'rb');
            if (! is_resource($stream)) {
                throw new ArtifactUnavailable('Extracted member unavailable.');
            }
            $blobs = app(BlobStore::class);
            try {
                $upload = $blobs->put(new StoredBlobUpload($reservation, $blob->hash, $blob->sizeBytes), $stream);
            } finally {
                fclose($stream);
            }
            $execution->tick();
            $blobs->verifyExisting($upload, $execution, storedUpload: true, restore: $restore);
        } finally {
            try {
                $this->gc->cleanup($reservation);
            } catch (\Throwable $failure) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
            }
        }
    }

    private function stageSourceFile(PrepareSource $source, StorageReservationRequest $workspace, string $path, ExecutionContext $execution, float $setupDeadline): void
    {
        try {
            $in = Storage::disk($source->blob->disk)->readStream($source->blob->objectKey);
        } catch (FilesystemException $failure) {
            throw new ArtifactUnavailable('Preparation source unreadable.', previous: $failure);
        }
        $out = fopen($path, 'xb');
        if (! is_resource($in) || ! is_resource($out)) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            throw new ArtifactUnavailable('Preparation source unreadable.');
        }
        try {
            $hashed = BoundedStreamHasher::process(
                source: $in,
                maxBytes: min($source->blob->sizeBytes, $workspace->byteUpperBound),
                sink: $out,
                chunkSize: 65536,
                onTick: function () use ($execution, $setupDeadline): void {
                    $execution->tick();
                    if ($this->clock->monotonicNs() / 1e9 >= $setupDeadline) {
                        throw new ToolUnavailable('prepare_setup_deadline');
                    }
                },
            );
            if ($hashed->bytes !== $source->blob->sizeBytes || $hashed->sha256 !== $source->blob->hash->hex) {
                throw new ArtifactUnavailable('Preparation source verification failed.');
            }
        } catch (BoundedStreamException $exception) {
            throw match ($exception->reason) {
                BoundedStreamException::REASON_OVERFLOW => new ArtifactUnavailable('Preparation source exceeded reserved bytes.', previous: $exception),
                BoundedStreamException::REASON_WRITE => new ArtifactUnavailable('Preparation write failed.', previous: $exception),
                default => new ArtifactUnavailable('Preparation read failed.', previous: $exception),
            };
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** @param array<string, mixed> $meta */
    private function shouldSkipGsfxContainerReuse(DocumentVersion $version, array $meta): bool
    {
        if (($meta['has_attachments'] ?? false) === true) {
            return true;
        }

        $ext = strtolower((string) ($version->extension ?: pathinfo($version->filename, PATHINFO_EXTENSION)));
        $isGsfx = $ext === 'gsfx' || ($meta['container_format'] ?? null) === 'gsfx';
        if (! $isGsfx) {
            return false;
        }

        if (($meta['has_attachments'] ?? null) !== false) {
            return true;
        }

        $document = $version->document;
        if (! $document instanceof Document || $version->parent_version_id !== null || (int) $document->archive_depth > 0) {
            return true;
        }

        try {
            $budget = ArchiveBudget::resolve();
            [$lineageDepth] = ArchiveWorkspaceHelper::lineageUsage($version);

            return max((int) $document->archive_depth, $lineageDepth) >= $budget->maxDepth;
        } catch (\Throwable) {
            return true;
        }
    }

    private function publishDocumentIrBestEffort(string $contentSha256, DocumentVersion $version, PreparedDocument $prepared): void
    {
        if (! (bool) config('intel.ir.enabled', false)) {
            return;
        }

        try {
            ($this->irPublisher ?? app(DocumentIrPublisher::class))->publishFromArtifactBestEffort(
                contentSha256: $contentSha256,
                version: $version,
                prepared: $prepared,
            );
        } catch (\Throwable $failure) {
            ProcessLog::sinkFailed('document_ir', $failure);
        }
    }

    private function touchDocumentIrBestEffort(string $contentSha256): void
    {
        if (! (bool) config('intel.ir.enabled', false)) {
            return;
        }

        try {
            ($this->irPublisher ?? app(DocumentIrPublisher::class))->touchLastSeenBestEffort($contentSha256);
        } catch (\Throwable $failure) {
            ProcessLog::sinkFailed('document_ir_touch', $failure);
        }
    }
}
