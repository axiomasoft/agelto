<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Actions\Procurement\Document\ExpandArchiveEntryAction;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Services\Procurement\Prepare\Archive\ArchiveDepthExceededException;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchivePasswordProtectedException;
use App\Services\Procurement\Prepare\Archive\ArchiveUnsupportedException;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Gsfx\GsfxUnreadableException;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Database\QueryException;
use RuntimeException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final readonly class NativeEstimatePrepareStrategy implements StagePrepareStrategy
{
    public function __construct(
        private NativeEstimateParser $parser,
        private PreparedArtifactPublisher $publisher,
        private ArchiveExtractor $extractor,
        private ExpandArchiveEntryAction $expandArchiveEntry,
        private ProcessClock $clock,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return in_array($format, [DocumentFormat::Gsfx, DocumentFormat::Gge, DocumentFormat::Xml, DocumentFormat::Arps], true);
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        $localSource = $workspaceDir.'/source.'.$evidence->extension;
        $remainingSeconds = max(1.0, $deadline - ($this->clock->monotonicNs() / 1e9));
        $wallDeadline = microtime(true) + $remainingSeconds;

        $budget = null;
        $gsfxContext = null;
        if ($evidence->format === DocumentFormat::Gsfx) {
            $version = app(DocumentActionRepository::class)->versionWithDocument(
                $source->head->versionId ?? throw new \LogicException('GSFX source version missing.'),
            );
            if (! $version instanceof DocumentVersion || ! $version->document instanceof Document) {
                throw new \LogicException('GSFX source version missing.');
            }
            $document = $version->document;
            try {
                $budget = $this->gsfxBudget($document, $version);
            } catch (ArchiveDepthExceededException $exception) {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage()));
            }
            $gsfxContext = [$document, $version];
        }

        try {
            $parsed = $this->parser->parseLocal($localSource, $evidence->extension, $budget, $wallDeadline, execution: $execution);
        } catch (ArchiveDepthExceededException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage()));
        } catch (ArchivePasswordProtectedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::PasswordProtected, $exception->getMessage()));
        } catch (ArchiveUnsupportedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveUnsupported, $exception->getMessage()));
        } catch (ArchiveValidationException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, $exception->violation->unprocessableReason(), $exception->getMessage()));
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (ExecutionInterrupted|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
            throw $exception;
        } catch (GsfxUnreadableException|RuntimeException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $exception->getMessage()));
        }

        try {
            $childDocumentIds = $gsfxContext !== null
                ? $this->extractGsfxAttachments(
                    document: $gsfxContext[0],
                    version: $gsfxContext[1],
                    localZip: $localSource,
                    entries: $parsed['entries'],
                    budget: $parsed['budget'] ?? ArchiveBudget::resolve($this->settings()),
                    workspaceDir: $workspaceDir,
                    execution: $execution,
                    wallDeadline: $wallDeadline,
                )
                : [];
        } catch (ArchiveDepthExceededException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveDepthExceeded, $exception->getMessage()));
        } catch (ArchivePasswordProtectedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::PasswordProtected, $exception->getMessage()));
        } catch (ArchiveUnsupportedException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ArchiveUnsupported, $exception->getMessage()));
        } catch (ArchiveValidationException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, $exception->violation->unprocessableReason(), $exception->getMessage()));
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        }

        $meta = $parsed['meta'];
        if ($gsfxContext !== null) {
            $meta['container_format'] = 'gsfx';
            $meta['has_attachments'] = $childDocumentIds !== [];
            $meta['attachment_count'] = count($childDocumentIds);
        }

        if ($parsed['kind'] === RepresentationKind::Text) {
            return $this->publisher->publishString(
                source: $source,
                reservations: $reservations,
                execution: $execution,
                deadline: $deadline,
                content: $parsed['text'],
                kind: RepresentationKind::Text,
                mime: 'text/plain',
                coverageUnit: CoverageUnit::Section,
                coverageTotal: max(1, $parsed['sections']),
                meta: $meta,
                toolVersion: $parsed['tool'],
                expandedChildDocumentIds: [],
            );
        }

        return $this->publisher->publishString(
            source: $source,
            reservations: $reservations,
            execution: $execution,
            deadline: $deadline,
            content: $parsed['json'],
            kind: RepresentationKind::StructuredXml,
            mime: 'application/json',
            coverageUnit: CoverageUnit::Section,
            coverageTotal: max(1, $parsed['sections']),
            meta: $meta,
            toolVersion: $parsed['tool'],
            expandedChildDocumentIds: $childDocumentIds,
        );
    }

    private function gsfxBudget(Document $document, DocumentVersion $version): ArchiveBudget
    {
        $budget = ArchiveBudget::resolve($this->settings());
        [$lineageDepth, $ancestorEntries, $ancestorBytes] = ArchiveWorkspaceHelper::lineageUsage($version);
        $depth = max((int) $document->archive_depth, $lineageDepth);
        if ($depth >= $budget->maxDepth) {
            throw new ArchiveDepthExceededException('превышена допустимая глубина вложенности архивов');
        }
        if ($depth > 0) {
            return new ArchiveBudget(
                maxDepth: $budget->maxDepth,
                maxEntries: max(0, $budget->maxEntries - $ancestorEntries),
                maxEntryBytes: $budget->maxEntryBytes,
                maxTotalBytes: max(0, $budget->maxTotalBytes - $ancestorBytes),
                maxCompressionRatio: $budget->maxCompressionRatio,
                maxPathLength: $budget->maxPathLength,
            );
        }

        return $budget;
    }

    private function settings(): ?DocumentAcquisitionSettings
    {
        try {
            return app(DocumentAcquisitionSettings::class);
        } catch (MissingSettings) {
            return null;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read archive acquisition policy from database.', previous: $failure);
        }
    }

    /**
     * @param  list<ArchiveEntry>  $entries
     * @return list<int>
     */
    private function extractGsfxAttachments(
        Document $document,
        DocumentVersion $version,
        string $localZip,
        array $entries,
        ArchiveBudget $budget,
        string $workspaceDir,
        ExecutionContext $execution,
        float $wallDeadline,
    ): array {
        $attachments = array_values(array_filter(
            $entries,
            static fn (ArchiveEntry $entry): bool => ! $entry->isDirectory && str_starts_with($entry->path, 'Attachments/'),
        ));
        if ($attachments === []) {
            return [];
        }

        $extractPath = $workspaceDir.'/gsfx_attachments';
        if (! is_dir($extractPath) && ! mkdir($extractPath, 0700, true) && ! is_dir($extractPath)) {
            throw new RuntimeException("не удалось создать временную директорию: {$extractPath}");
        }
        $totalBytes = 0;
        $childIds = [];

        foreach ($attachments as $index => $entry) {
            $execution->tick();
            ArchiveWorkspaceHelper::assertWithinDeadline($wallDeadline);
            $targetPath = $extractPath.'/entry-'.$index.'.bin';

            try {
                $this->extractor->extractEntry(
                    archivePath: $localZip,
                    format: 'zip',
                    entry: $entry,
                    targetPath: $targetPath,
                    budget: $budget,
                    totalBytes: $totalBytes,
                    deadlineAt: $wallDeadline,
                    workspaceDirectory: $workspaceDir,
                    execution: $execution,
                );
                $execution->tick();
                $expanded = $this->expandArchiveEntry->execute(
                    parent: $document,
                    parentVersion: $version,
                    entryPath: $entry->path,
                    localPath: $targetPath,
                    childOrdinal: $index + 1,
                );
                $childIds[] = $expanded->document_id;
            } finally {
                if (is_file($targetPath) || is_link($targetPath)) {
                    @unlink($targetPath);
                }
            }
        }

        return $childIds;
    }
}
