<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Services\Procurement\Prepare\Archive\ArchiveDepthExceededException;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** One whole-page batch per delivery, one guarded durable checkpoint, plus fenced recursive archive unpacking. */
final readonly class PrepareHandler implements StageHandler
{
    public function __construct(
        private PreparePolicy $policy,
        private PdfPreparationTools $tools,
        private PrepareSourceRepository $sources,
        private PrepareStorageRepository $storage,
        private BlobStore $blobs,
        private ArtifactGarbageCollector $gc,
        private ProcessClock $clock,
        private PrepareWorkspace $workspace,
        private DocumentFormatInspector $inspector,
        private ArchiveStrategy $archiveStrategy,
    ) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        try {
            return $this->prepare($input, $execution);
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, $failure);
        }
    }

    private function prepare(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof PrepareInput) {
            throw new \InvalidArgumentException('Prepare input required.');
        }
        if ($input->preparationRecipeHash != $this->policy->hash) {
            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        }
        $execution->tick();
        $progress = $execution->lease()->checkpoint->stageProgress ?? new PrepareOcrCheckpoint;
        if (! $progress instanceof PrepareOcrCheckpoint) {
            throw new \InvalidArgumentException('Wrong preparation checkpoint.');
        }
        $source = $this->sources->get($input->documentVersionId);
        $version = DocumentVersion::query()->with('document')->find($input->documentVersionId);
        if (! $version instanceof DocumentVersion || ! $version->document instanceof Document) {
            throw new \LogicException('Verified preparation source missing.');
        }

        if ($progress->sourceHash !== null && ($progress->sourceHash != $source->blob->hash || $progress->recipeHash != $input->preparationRecipeHash)) {
            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        }
        if ($progress->sourceHash !== null && $progress->archiveNextOrdinal === null && $progress->pending === [] && ! $progress->coverage()->complete()) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        $metadataEvidence = $this->inspector->inspectMetadata($version);
        if ($metadataEvidence !== null && $metadataEvidence->reason !== null) {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: $metadataEvidence->reason,
                detail: (string) $metadataEvidence->detail,
            ));
        }

        // Admit the operation and reserve the workspace FIRST before staging/downloading from S3.
        if (! $execution->canStart(Duration::seconds($this->policy->chainSeconds))
            || $execution->remainingSlice()->milliseconds < ($this->policy->chainSeconds + $this->policy->reserveSeconds) * 1000) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        }
        $deadline = $this->clock->monotonicNs() / 1e9 + $this->policy->chainSeconds;
        $setupDeadline = $this->clock->monotonicNs() / 1e9 + $this->policy->setupSeconds;
        $r = $this->storage->reserve($execution->lease());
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
            $evidence = $this->inspector->inspect($version, localPath: $stagedPath);

            if ($evidence->reason !== null) {
                return new StageSucceeded(new UnprocessableDocumentResult(
                    head: $source->head,
                    reason: $evidence->reason,
                    detail: (string) $evidence->detail,
                ));
            }

            if (in_array($evidence->format, [DocumentFormat::Zip, DocumentFormat::SevenZip, DocumentFormat::Rar], true)) {
                $archiveFormat = $evidence->format->value;
                $localArchive = $directory.'/source.'.$archiveFormat;
                if (! @rename($stagedPath, $localArchive)) {
                    throw new ArtifactUnavailable('Preparation archive rename failed.');
                }

                return $this->expandArchiveInWorkspace(
                    input: $input,
                    source: $source,
                    document: $version->document,
                    version: $version,
                    archiveFormat: $archiveFormat,
                    progress: $progress,
                    execution: $execution,
                    directory: $directory,
                    localArchive: $localArchive,
                    deadline: $deadline,
                );
            }

            if ($evidence->format !== DocumentFormat::Pdf) {
                return new StageBlocked(BlockedReason::PolicyReview);
            }

            $path = $directory.'/source.pdf';
            if (! @rename($stagedPath, $path)) {
                throw new ArtifactUnavailable('Preparation PDF rename failed.');
            }
            try {
                $count = $this->tools->pageCount($path, $directory, $execution, $setupDeadline);
            } catch (ToolFailed $failure) {
                $reason = $this->clock->monotonicNs() / 1e9 >= $setupDeadline
                    ? BlockedReason::ConverterPolicyIncompatible
                    : BlockedReason::PolicyReview;
                ProcessLog::deliveryWarning('prepare_page_count_failed', [
                    'stage' => 'prepare',
                    'document_version_id' => $input->documentVersionId,
                    'reason' => $reason->value,
                    'tool_reason' => $failure->reason,
                ]);

                return new StageBlocked($reason);
            }
            if ($this->clock->monotonicNs() / 1e9 + $this->policy->batchSeconds + $this->policy->persistenceSeconds > $deadline) {
                return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
            }
            if ($progress->sourceHash !== null && $count !== $progress->originalPages) {
                return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
            }
            if ($progress->sourceHash === null) {
                $progress = new PrepareOcrCheckpoint($source->blob->hash, $input->preparationRecipeHash, $count, min($count, $this->policy->maxPages),
                    [new PrepareRange(0, min($count, $this->policy->maxPages))]);
                $execution->checkpoint($progress);
            }
            if ($progress->pending !== []) {
                return $this->processNextBatch($progress, $path, $directory, $r, $execution, $deadline, $keepOutput);
            }
            if (! $progress->coverage()->complete()) {
                return new StageBlocked(BlockedReason::DocumentQuality);
            }

            return $this->assembleFinalDocument($source, $progress, $directory, $r, $execution, $deadline, $keepOutput);
        } catch (ToolCleanupUnconfirmed $failure) {
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => BlockedReason::ConverterPolicyIncompatible->value,
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        } catch (PreparationRecipeMismatch $failure) {
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $input->documentVersionId,
                'reason' => BlockedReason::PreparationRecipeMismatch->value,
                'exception' => $failure::class,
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
        } catch (ToolUnavailable $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Converter, $failure);

            return new StageDeferred(DeferralReason::ConverterUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } finally {
            if ($directory !== null) {
                try {
                    $this->workspace->finish($r->workspace);
                } catch (\Throwable $cleanupFailure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
                }
            }
            try {
                $this->gc->cleanup($r->spool);
            } catch (\Throwable $cleanupFailure) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
            }
            if (! $keepOutput) {
                try {
                    $this->gc->cleanup($r->output);
                } catch (\Throwable $cleanupFailure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $cleanupFailure);
                }
            }
        }
    }

    private function expandArchiveInWorkspace(
        PrepareInput $input,
        PrepareSource $source,
        Document $document,
        DocumentVersion $version,
        string $archiveFormat,
        PrepareOcrCheckpoint $progress,
        ExecutionContext $execution,
        string $directory,
        string $localArchive,
        float $deadline,
    ): StageOutcome {
        $startOrdinal = $progress->archiveNextOrdinal ?? 0;
        $archiveProgress = new class($startOrdinal, $this->archiveStrategy->currentSkipRulesHash())
        {
            public bool $dirty = false;

            public function __construct(
                public int $nextOrdinal,
                public ContentHash $rulesHash,
            ) {}
        };
        $persistArchiveProgress = static function () use ($execution, $source, $input, $archiveProgress): void {
            if ($archiveProgress->dirty) {
                $execution->checkpoint(new PrepareOcrCheckpoint(
                    sourceHash: $source->blob->hash,
                    recipeHash: $input->preparationRecipeHash,
                    archiveNextOrdinal: $archiveProgress->nextOrdinal,
                    archiveRulesHash: $archiveProgress->rulesHash,
                ));
            }
        };

        try {
            $remainingSeconds = max(1.0, $deadline - ($this->clock->monotonicNs() / 1e9));
            $wallDeadline = microtime(true) + $remainingSeconds;

            $expanded = $this->archiveStrategy->expandLocalArchive(
                document: $document,
                version: $version,
                localArchive: $localArchive,
                archiveFormat: $archiveFormat,
                extractDirectory: $directory.'/extract',
                deadlineAt: $wallDeadline,
                execution: $execution,
                workspaceDirectory: $directory,
                startOrdinal: $startOrdinal,
                onEntryCompleted: static function (int $completedNextOrdinal, ContentHash $effectiveRulesHash) use ($archiveProgress): void {
                    $archiveProgress->nextOrdinal = $completedNextOrdinal;
                    $archiveProgress->rulesHash = $effectiveRulesHash;
                    $archiveProgress->dirty = true;
                },
                expectedRulesHash: $progress->archiveRulesHash,
            );

            return new StageSucceeded(new ExpandedArchiveResult(
                head: $source->head,
                expandedChildDocumentIds: $expanded['childDocumentIds'],
                skippedEntries: $expanded['skippedEntries'],
            ));
        } catch (ArchiveDepthExceededException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage()));
        } catch (ArchivePasswordProtectedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::PasswordProtected, $exception->getMessage()));
        } catch (ArchiveUnsupportedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveUnsupported, $exception->getMessage()));
        } catch (ArchiveValidationException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ZipBomb, $exception->getMessage()));
        } catch (OperationBudgetExceeded|SliceExhausted) {
            $persistArchiveProgress();

            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (ToolCleanupUnconfirmed $failure) {
            ProcessLog::deliveryWarning('prepare_blocked', [
                'stage' => 'prepare',
                'document_version_id' => $version->id,
                'reason' => BlockedReason::ConverterPolicyIncompatible->value,
                'exception' => $failure::class,
            ]);

            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        } catch (ArtifactUnavailable $failure) {
            $persistArchiveProgress();
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        } catch (ToolUnavailable $failure) {
            $persistArchiveProgress();
            ProcessLog::dependencyUnavailable(Dependency::Converter, $failure);

            return new StageDeferred(DeferralReason::ConverterUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
        }
    }

    private function stageSourceFile(PrepareSource $source, StorageReservationRequest $workspace, string $path, ExecutionContext $execution, float $setupDeadline): void
    {
        $in = Storage::disk($source->blob->disk)->readStream($source->blob->objectKey);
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

    private function processNextBatch(
        PrepareOcrCheckpoint $progress,
        string $path,
        string $directory,
        PrepareReservations $r,
        ExecutionContext $execution,
        float $deadline,
        bool &$keepOutput,
    ): StagePartial {
        $pending = $progress->pending;
        $first = array_shift($pending);
        if ($first === null) {
            throw new \LogicException('Expected non-empty pending batch queue.');
        }
        $range = new PrepareRange($first->start, min($first->end, $first->start + $progress->nextBatchSize), $first->failures);
        if ($range->end < $first->end) {
            array_unshift($pending, new PrepareRange($range->end, $first->end, $first->failures));
        }
        $batches = $progress->batches;
        $failed = $progress->failed;
        $next = $progress->nextBatchSize;
        $batchPersisted = false;
        try {
            $batch = $this->tools->batch($path, $directory, $range, $execution, min($deadline - $this->policy->persistenceSeconds, $this->clock->monotonicNs() / 1e9 + $this->policy->batchSeconds));
            if (count($batch->pages) !== $range->length() || $batch->pages[0]->page !== $range->start + 1) {
                throw new \LogicException('Tool returned incorrect source page mapping.');
            }
            $artifact = $this->persist($batch->anchoredText, $r, $execution, $deadline);
            $batches[] = new PreparedBatch($artifact, $batch->pages);
            $next = max(1, min(20, (int) floor(150 / (max(0.001, $batch->seconds) / $range->length()))));
            $batchPersisted = true;
        } catch (ToolFailed $e) {
            if ($range->length() > 1) {
                $mid = $range->start + intdiv($range->length(), 2);
                array_unshift($pending, new PrepareRange($range->start, $mid), new PrepareRange($mid, $range->end));
            } elseif ($range->failures === 0) {
                array_unshift($pending, new PrepareRange($range->start, $range->end, 1));
            } else {
                $failed[] = new PreparePage($range->start + 1, PageTextStatus::Failed, $e->getMessage());
            }
        }
        $progress = new PrepareOcrCheckpoint($progress->sourceHash, $progress->recipeHash, $progress->originalPages, $progress->pageLimit, $pending, $batches, $failed, $next);
        $execution->checkpoint($progress);
        if ($batchPersisted) {
            $keepOutput = true;
        }

        // Final representation is built on another delivery; the accepted batch is already durable.
        return new StagePartial($progress, new MissingParts(['prepare_manifest']));
    }

    /**
     * Single-pass batch assembly directly into a workspace file with per-batch SHA-256 and size
     * verification via BlobStore::streamVerified(), avoiding double S3 GETs and php://memory RAM doubling.
     */
    private function assembleFinalDocument(
        PrepareSource $source,
        PrepareOcrCheckpoint $progress,
        string $directory,
        PrepareReservations $r,
        ExecutionContext $execution,
        float $deadline,
        bool &$keepOutput,
    ): StageOutcome {
        $batches = $progress->batches;
        usort($batches, fn (PreparedBatch $a, PreparedBatch $b): int => $a->pages[0]->page <=> $b->pages[0]->page);
        $maxBytes = $this->artifactMaxBytes();
        $assembledPath = rtrim($directory, '/').'/assembled-'.bin2hex(random_bytes(8)).'.txt';
        $assembled = fopen($assembledPath, 'x+b');
        if (! is_resource($assembled)) {
            throw new ArtifactUnavailable('Prepare assembly file unavailable.');
        }

        try {
            $assembledBytes = 0;
            foreach ($batches as $batch) {
                $a = $batch->artifact;
                if ($assembledBytes + $a->sizeBytes > $maxBytes) {
                    return new StageBlocked(BlockedReason::DocumentQuality);
                }
                $this->blobs->streamVerified($a->reservation, $a->hash, $a->sizeBytes, $assembled, $execution);
                $assembledBytes += $a->sizeBytes;
            }
            if (! rewind($assembled)) {
                throw new ArtifactUnavailable('Prepare assembly stream cannot be rewound.');
            }
            $artifact = $this->persistStream($assembled, $r, $execution, $deadline);
            $keepOutput = true;

            return new StageSucceeded(new PreparedDocument($source->head, $progress, $artifact));
        } finally {
            fclose($assembled);
            if (is_file($assembledPath)) {
                @unlink($assembledPath);
            }
        }
    }

    private function persist(string $text, PrepareReservations $r, ExecutionContext $ctx, float $deadline): VerifiedArtifact
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new ArtifactUnavailable('Prepare spool unavailable.');
        }
        try {
            if (fwrite($stream, $text) !== strlen($text) || ! rewind($stream)) {
                throw new ArtifactUnavailable('Prepare spool unavailable.');
            }

            return $this->persistStream($stream, $r, $ctx, $deadline);
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function persistStream(mixed $stream, PrepareReservations $r, ExecutionContext $ctx, float $deadline): VerifiedArtifact
    {
        if ($this->clock->monotonicNs() / 1e9 >= $deadline) {
            throw new ToolUnavailable('prepare_persistence_deadline');
        }
        $artifact = $this->blobs->put($r->output, $stream, $r->spool, $ctx);
        $this->blobs->verifyExisting($artifact, $ctx);
        if ($this->clock->monotonicNs() / 1e9 >= $deadline) {
            throw new ToolUnavailable('prepare_persistence_deadline');
        }

        return $artifact;
    }

    private function artifactMaxBytes(): int
    {
        try {
            $settings = app(DocumentAcquisitionSettings::class);
            if ($settings->prepare_artifact_max_bytes > 0) {
                return min($this->policy->artifactBytes, $settings->prepare_artifact_max_bytes);
            }
        } catch (MissingSettings|QueryException) {
        }

        return $this->policy->artifactBytes;
    }
}
