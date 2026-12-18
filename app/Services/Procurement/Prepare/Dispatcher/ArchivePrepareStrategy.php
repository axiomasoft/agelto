<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Prepare\Archive\ArchiveDepthExceededException;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Process\Contracts\ProcessClock;

final readonly class ArchivePrepareStrategy implements StagePrepareStrategy
{
    public function __construct(
        private ArchiveStrategy $archiveStrategy,
        private ProcessClock $clock,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return in_array($format, [DocumentFormat::Zip, DocumentFormat::SevenZip, DocumentFormat::Rar], true);
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        $progress = $execution->lease()->checkpoint->stageProgress ?? new PrepareOcrCheckpoint;
        if (! $progress instanceof PrepareOcrCheckpoint) {
            throw new \InvalidArgumentException('Wrong preparation checkpoint.');
        }

        return $this->executeArchive(
            source: $source,
            evidence: $evidence,
            workspaceDir: $workspaceDir,
            execution: $execution,
            deadline: $deadline,
            progress: $progress,
            recipeHash: $progress->recipeHash,
            clock: $this->clock,
        );
    }

    public function executeArchive(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
        PrepareOcrCheckpoint $progress,
        ?ContentHash $recipeHash,
        ?ProcessClock $clock = null,
    ): StageOutcome {
        $clock ??= $this->clock;
        $version = app(DocumentActionRepository::class)->versionWithDocument(
            $source->head->versionId ?? throw new \LogicException('Archive source version missing.'),
        );
        if (! $version instanceof DocumentVersion || ! $version->document instanceof Document) {
            throw new \LogicException('Archive source version missing.');
        }

        $extension = $evidence->extension !== ''
            ? $evidence->extension
            : ($evidence->format instanceof DocumentFormat ? $evidence->format->value : 'bin');
        $localArchive = $workspaceDir.'/source.'.$extension;
        $remainingSeconds = max(1.0, $deadline - ($clock->monotonicNs() / 1e9));
        $wallDeadline = microtime(true) + $remainingSeconds;

        $startOrdinal = $progress->archiveNextOrdinal ?? 0;
        $archiveProgress = new class($startOrdinal, $this->archiveStrategy->currentSkipRulesHash())
        {
            public bool $dirty = false;

            public function __construct(
                public int $nextOrdinal,
                public ContentHash $rulesHash,
            ) {}
        };
        $persistArchiveProgress = static function () use ($execution, $source, $recipeHash, $archiveProgress): void {
            if ($archiveProgress->dirty && $recipeHash !== null) {
                $execution->checkpoint(new PrepareOcrCheckpoint(
                    sourceHash: $source->blob->hash,
                    recipeHash: $recipeHash,
                    archiveNextOrdinal: $archiveProgress->nextOrdinal,
                    archiveRulesHash: $archiveProgress->rulesHash,
                ));
            }
        };

        try {
            $expanded = $this->archiveStrategy->expandLocalArchive(
                document: $version->document,
                version: $version,
                localArchive: $localArchive,
                archiveFormat: $evidence->format instanceof DocumentFormat ? $evidence->format->value : $evidence->extension,
                extractDirectory: $workspaceDir.'/extract',
                deadlineAt: $wallDeadline,
                execution: $execution,
                workspaceDirectory: $workspaceDir,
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
            if (config()->boolean('documents.backpressure.guard_disk')) {
                throw new ArchiveValidationException('Archive depth limit exceeded.', ArchiveViolation::NestingTooDeep, $exception);
            }

            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage()));
        } catch (ArchivePasswordProtectedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::PasswordProtected, $exception->getMessage()));
        } catch (ArchiveUnsupportedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveUnsupported, $exception->getMessage()));
        } catch (ArchiveValidationException $exception) {
            if (config()->boolean('documents.backpressure.guard_disk')
                && in_array($exception->violation, [ArchiveViolation::ResourceLimit, ArchiveViolation::NestingTooDeep], true)) {
                throw $exception;
            }

            return new StageSucceeded(new UnprocessableDocumentResult($source->head, $exception->violation->unprocessableReason(), $exception->getMessage()));
        } catch (OperationBudgetExceeded|SliceExhausted) {
            $persistArchiveProgress();

            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($clock->dbNow()->value->modify('+1 second')));
        } catch (ArtifactUnavailable|ToolUnavailable $failure) {
            $persistArchiveProgress();

            throw $failure;
        }
    }
}
