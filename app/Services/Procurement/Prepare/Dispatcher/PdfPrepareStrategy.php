<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;

final readonly class PdfPrepareStrategy implements StagePrepareStrategy
{
    private const int MAX_RESOURCE_FAILURES = 3;

    /** @var list<string> */
    private const array RESOURCE_FAILURE_REASONS = [
        'memory_limit',
        'cpu_limit',
        'tmp_limit',
        'nproc_limit',
        'tool_output_limit',
        'tool_stderr_limit',
    ];

    public function __construct(
        private PreparePolicy $policy,
        private PdfPreparationTools $tools,
        private BlobStore $blobs,
        private ProcessClock $clock,
        private PreparedArtifactPublisher $publisher,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return $format === DocumentFormat::Pdf;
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
        if ($progress instanceof StalledOcrCheckpoint) {
            $progress = $progress->manifest;
        }
        if (! $progress instanceof PrepareOcrCheckpoint) {
            throw new \InvalidArgumentException('Wrong preparation checkpoint.');
        }

        $setupDeadline = $this->clock->monotonicNs() / 1e9 + $this->policy->setupSeconds;

        return $this->executePdf(
            source: $source,
            progress: $progress,
            recipeHash: $this->policy->hash,
            reservations: $reservations,
            workspaceDir: $workspaceDir,
            execution: $execution,
            deadline: $deadline,
            setupDeadline: $setupDeadline,
            tools: $this->tools,
            clock: $this->clock,
        );
    }

    public function executePdf(
        PrepareSource $source,
        PrepareOcrCheckpoint $progress,
        ContentHash $recipeHash,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
        float $setupDeadline,
        PdfPreparationTools $tools,
        ProcessClock $clock,
    ): StageOutcome {
        $path = $workspaceDir.'/source.pdf';

        try {
            $count = $tools->pageCount($path, $workspaceDir, $execution, $setupDeadline);
        } catch (ToolFailed $failure) {
            $reason = $clock->monotonicNs() / 1e9 >= $setupDeadline
                ? BlockedReason::ConverterPolicyIncompatible
                : BlockedReason::PolicyReview;
            ProcessLog::deliveryWarning('prepare_page_count_failed', [
                'stage' => 'prepare',
                'document_version_id' => $source->head->versionId,
                'reason' => $reason->value,
                'tool_reason' => $failure->reason,
            ]);

            return new StageBlocked($reason);
        }

        if ($clock->monotonicNs() / 1e9 + $this->policy->batchSeconds + $this->policy->persistenceSeconds > $deadline) {
            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        }
        if ($progress->sourceHash !== null && $count !== $progress->originalPages) {
            return new StageBlocked(BlockedReason::PreparationRecipeMismatch);
        }
        if ($count > 100000) {
            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        }
        if ($progress->sourceHash === null) {
            $progress = new PrepareOcrCheckpoint(
                $source->blob->hash,
                $recipeHash,
                $count,
                $count,
                [new PrepareRange(0, $count)],
            );
            $execution->checkpoint($progress);
        }
        if ($progress->pending !== []) {
            return $this->processNextBatch($source, $progress, $path, $workspaceDir, $reservations, $execution, $deadline, $tools, $clock);
        }
        if (! $progress->coverage()->complete()) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        return $this->assembleFinalDocument($source, $progress, $workspaceDir, $reservations, $execution, $deadline, $clock);
    }

    private function processNextBatch(
        PrepareSource $source,
        PrepareOcrCheckpoint $progress,
        string $path,
        string $directory,
        PrepareReservations $r,
        ExecutionContext $execution,
        float $deadline,
        PdfPreparationTools $tools,
        ProcessClock $clock,
    ): StageOutcome {
        $before = $execution->lease()->checkpoint->stageProgress ?? $progress;
        if ($before instanceof StalledOcrCheckpoint && $before->consecutive >= StalledOcrCheckpoint::LIMIT) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }
        $started = $clock->monotonicNs();
        $pending = $progress->pending;
        $first = array_shift($pending);
        if ($first === null) {
            throw new \LogicException('Expected non-empty pending batch queue.');
        }
        // Recompute the remaining OCR allowance from committed pages after every restart.
        $remaining = $this->policy->maxPages;
        foreach ($progress->batches as $committed) {
            foreach ($committed->pages as $page) {
                if (in_array($page->status, [PageTextStatus::OcrText, PageTextStatus::Unrecognized], true)) {
                    $remaining--;
                }
            }
        }
        $range = new PrepareRange(
            $first->start,
            min($first->end, $first->start + $progress->nextBatchSize),
            $first->failures,
            max(0, $remaining),
        );
        if ($range->end < $first->end) {
            array_unshift($pending, new PrepareRange($range->end, $first->end, $first->failures));
        }
        $batches = $progress->batches;
        $failed = $progress->failed;
        $next = $progress->nextBatchSize;
        $resourceFailures = $progress->resourceFailures;
        try {
            $batch = $tools->batch(
                $path,
                $directory,
                $range,
                $execution,
                min($deadline - $this->policy->persistenceSeconds, $clock->monotonicNs() / 1e9 + $this->policy->batchSeconds),
            );
            if (count($batch->pages) !== $range->length() || $batch->pages[0]->page !== $range->start + 1) {
                throw new \LogicException('Tool returned incorrect source page mapping.');
            }
            $maxBytes = min($this->publisher->artifactMaxBytes(), $r->output->byteUpperBound);
            if (strlen($batch->anchoredText) > $maxBytes) {
                if ($range->length() > 1) {
                    $mid = $range->start + intdiv($range->length(), 2);
                    array_unshift($pending, new PrepareRange($range->start, $mid), new PrepareRange($mid, $range->end));
                    $progress = new PrepareOcrCheckpoint(
                        $progress->sourceHash,
                        $progress->recipeHash,
                        $progress->originalPages,
                        $progress->pageLimit,
                        $pending,
                        $batches,
                        $failed,
                        $next,
                        resourceFailures: $resourceFailures,
                    );

                    return $this->partial($progress, $execution, $clock->monotonicNs() - $started);
                }

                return new StageBlocked(BlockedReason::DocumentQuality);
            }
            $artifact = $this->persist($batch->anchoredText, $r, $execution, $deadline, $clock);
            $batches[] = new PreparedBatch($artifact, $batch->pages);
            $next = max(1, min(20, (int) floor(150 / (max(0.001, $batch->seconds) / $range->length()))));
        } catch (ToolFailed $e) {
            if ($this->isResourceFailure($e)) {
                $resourceFailures++;
                if ($resourceFailures >= self::MAX_RESOURCE_FAILURES || ($range->length() === 1 && $range->failures >= 1)) {
                    ProcessLog::deliveryWarning('prepare_resource_limit_blocked', [
                        'stage' => 'prepare',
                        'document_version_id' => $source->head->versionId,
                        'range_start' => $range->start,
                        'range_end' => $range->end,
                        'exit_code' => $e->exitCode,
                        'tool_reason' => $e->reason,
                        'resource_failures' => $resourceFailures,
                        'reason' => BlockedReason::ConverterPolicyIncompatible->value,
                    ]);

                    return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
                }
            }
            if ($range->length() > 1) {
                $mid = $range->start + intdiv($range->length(), 2);
                array_unshift($pending, new PrepareRange($range->start, $mid), new PrepareRange($mid, $range->end));
            } elseif ($range->failures === 0) {
                array_unshift($pending, new PrepareRange($range->start, $range->end, 1));
            } else {
                $failed[] = new PreparePage($range->start + 1, PageTextStatus::Failed, $e->getMessage());
            }
        }
        $progress = new PrepareOcrCheckpoint(
            $progress->sourceHash,
            $progress->recipeHash,
            $progress->originalPages,
            $progress->pageLimit,
            $pending,
            $batches,
            $failed,
            $next,
            resourceFailures: $resourceFailures,
        );

        return $this->partial($progress, $execution, $clock->monotonicNs() - $started);
    }

    private function partial(PrepareOcrCheckpoint $progress, ExecutionContext $execution, int $elapsedNs): StageOutcome
    {
        $before = $execution->lease()->checkpoint->stageProgress ?? new PrepareOcrCheckpoint;
        if (! $before instanceof PrepareOcrCheckpoint && ! $before instanceof StalledOcrCheckpoint) {
            throw new \LogicException('Wrong PDF checkpoint.');
        }
        $next = StalledOcrCheckpoint::advance($before, $progress);
        $execution->checkpoint($next);
        if (config()->boolean('documents.prepare.measure')) {
            try {
                logger()->debug('prepare.checkpoint', [
                    'attempt_id' => $execution->lease()->attemptId->value, 'format' => 'pdf',
                    'pages_before' => StalledOcrCheckpoint::pagesDone($before instanceof StalledOcrCheckpoint ? $before->manifest : $before),
                    'pages_after' => StalledOcrCheckpoint::pagesDone($progress),
                    'batch_ms' => intdiv($elapsedNs, 1_000_000),
                ]);
            } catch (\Throwable) {
                // Checkpoint is already committed.
            }
        }
        if ($next instanceof StalledOcrCheckpoint) {
            ProcessLog::deliveryWarning('prepare_no_progress', [
                'stage' => 'prepare', 'format' => 'pdf', 'attempt_id' => $execution->lease()->attemptId->value,
                'pages_done' => StalledOcrCheckpoint::pagesDone($progress), 'empty_partials' => $next->consecutive,
                'batch_ms' => intdiv($elapsedNs, 1_000_000),
            ]);
            if ($next->consecutive >= StalledOcrCheckpoint::LIMIT) {
                return new StageBlocked(BlockedReason::DocumentQuality);
            }
        }

        return new StagePartial($next, new MissingParts(['prepare_manifest']));
    }

    private function isResourceFailure(ToolFailed $failure): bool
    {
        if ($failure->exitCode === -9 || $failure->exitCode === 137) {
            return true;
        }

        return in_array($failure->reason, self::RESOURCE_FAILURE_REASONS, true);
    }

    private function assembleFinalDocument(
        PrepareSource $source,
        PrepareOcrCheckpoint $progress,
        string $directory,
        PrepareReservations $r,
        ExecutionContext $execution,
        float $deadline,
        ProcessClock $clock,
    ): StageOutcome {
        $batches = $progress->batches;
        usort($batches, fn (PreparedBatch $a, PreparedBatch $b): int => $a->pages[0]->page <=> $b->pages[0]->page);
        $maxBytes = $this->publisher->artifactMaxBytes();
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

            $meta = $this->buildPdfMeta($progress, $assembled);
            if (! rewind($assembled)) {
                throw new ArtifactUnavailable('Prepare assembly stream cannot be rewound.');
            }

            $artifact = $this->persistStream($assembled, $r, $execution, $deadline, $clock);

            return new StageSucceeded(new PreparedDocument(
                head: $source->head,
                manifest: $progress,
                text: $artifact,
                kind: RepresentationKind::Text,
                mime: 'text/plain',
                meta: $meta,
                coverageUnit: CoverageUnit::Page,
                pageCount: $progress->originalPages,
                tokenEstimate: (int) ceil($assembledBytes / 4),
            ));
        } finally {
            fclose($assembled);
            if (is_file($assembledPath)) {
                @unlink($assembledPath);
            }
        }
    }

    /**
     * @param  resource  $assembledStream
     * @return array<string, mixed>
     */
    private function buildPdfMeta(PrepareOcrCheckpoint $progress, mixed $assembledStream): array
    {
        $pages = $progress->pages();
        $pageCount = max(1, $progress->originalPages);
        $ocrPages = 0;
        $provedBlankPages = 0;
        $lowConfidencePages = 0;

        foreach ($pages as $page) {
            if ($page->status === PageTextStatus::OcrText) {
                $ocrPages++;
            } elseif ($page->status === PageTextStatus::ProvedBlank) {
                $provedBlankPages++;
            } elseif (in_array($page->status, [PageTextStatus::Unrecognized, PageTextStatus::Failed], true)) {
                $lowConfidencePages++;
            }
        }

        $nonWsChars = 0;
        $carry = '';
        $signalOverlap = '';
        $cues = ['methods' => [], 'vat_rates' => [], 'has_usn' => false];
        while (! feof($assembledStream)) {
            $chunk = fread($assembledStream, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            [$safe, $carry] = $this->splitCompleteUtf8Chunk($carry.$chunk);
            if ($safe !== '') {
                $nonWsChars += $this->countNonWsChars($safe);
                $window = $signalOverlap.$safe;
                $chunkCues = PrepareRoutingMetrics::collectMixedSignalCues($window);
                $cues['methods'] += $chunkCues['methods'];
                $cues['vat_rates'] += $chunkCues['vat_rates'];
                $cues['has_usn'] = $cues['has_usn'] || $chunkCues['has_usn'];
                $signalOverlap = mb_substr($window, max(0, mb_strlen($window, 'UTF-8') - 256), 256, 'UTF-8');
            }
        }
        if ($carry !== '') {
            $nonWsChars += $this->countNonWsChars($carry);
            $chunkCues = PrepareRoutingMetrics::collectMixedSignalCues($signalOverlap.$carry);
            $cues['methods'] += $chunkCues['methods'];
            $cues['vat_rates'] += $chunkCues['vat_rates'];
            $cues['has_usn'] = $cues['has_usn'] || $chunkCues['has_usn'];
        }

        return [
            'page_count' => $progress->originalPages,
            'position_manifest' => PositionManifestBuilder::pdf($assembledStream, $ocrPages + $lowConfidencePages > 0)->fields(),
            'ocr_page_ratio' => round($ocrPages / $pageCount, 4),
            'low_confidence_pages' => $lowConfidencePages,
            'proved_blank_pages' => $provedBlankPages,
            'avg_chars_per_page' => (int) round($nonWsChars / $pageCount),
            'mixed_tax_or_method' => PrepareRoutingMetrics::hasMixedCues($cues),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function splitCompleteUtf8Chunk(string $buffer): array
    {
        $len = strlen($buffer);
        if ($len === 0) {
            return ['', ''];
        }

        $splitAt = $len;
        $i = $len - 1;
        $contBytes = 0;
        while ($i >= 0 && $contBytes < 3 && (ord($buffer[$i]) & 0xC0) === 0x80) {
            $i--;
            $contBytes++;
        }

        if ($i >= 0 && (ord($buffer[$i]) & 0x80) !== 0) {
            $lead = ord($buffer[$i]);
            $expectedLen = match (true) {
                ($lead & 0xE0) === 0xC0 => 2,
                ($lead & 0xF0) === 0xE0 => 3,
                ($lead & 0xF8) === 0xF0 => 4,
                default => 1,
            };
            if ($len - $i < $expectedLen) {
                $splitAt = $i;
            }
        }

        $safe = substr($buffer, 0, $splitAt);
        $carry = substr($buffer, $splitAt);

        $safeLen = strlen($safe);
        $lastBracket = strrpos($safe, '[');
        if ($lastBracket !== false && ($safeLen - $lastBracket) <= 16) {
            $tail = substr($safe, $lastBracket);
            if (preg_match('/^\[(?:p(?:a(?:g(?:e(?::\d*)?)?)?)?)?$/', $tail) === 1) {
                $carry = $tail.$carry;
                $safe = substr($safe, 0, $lastBracket);
            }
        }

        return [$safe, $carry];
    }

    private function countNonWsChars(string $utf8): int
    {
        $withoutMarkers = preg_replace('/\[page:\d+\]/', '', $utf8);
        if (! is_string($withoutMarkers)) {
            return 0;
        }

        $stripped = preg_replace('/\s+/u', '', $withoutMarkers);

        return is_string($stripped) ? mb_strlen($stripped, 'UTF-8') : 0;
    }

    private function persist(string $text, PrepareReservations $r, ExecutionContext $ctx, float $deadline, ProcessClock $clock): VerifiedArtifact
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new ArtifactUnavailable('Prepare spool unavailable.');
        }
        try {
            if (fwrite($stream, $text) !== strlen($text) || ! rewind($stream)) {
                throw new ArtifactUnavailable('Prepare spool unavailable.');
            }

            return $this->persistStream($stream, $r, $ctx, $deadline, $clock);
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function persistStream(mixed $stream, PrepareReservations $r, ExecutionContext $ctx, float $deadline, ProcessClock $clock): VerifiedArtifact
    {
        if ($clock->monotonicNs() / 1e9 >= $deadline) {
            throw new ToolUnavailable('prepare_persistence_deadline');
        }
        $artifact = $this->blobs->put($r->output, $stream, $r->spool, $ctx);
        $this->blobs->verifyExisting($artifact, $ctx);
        if ($clock->monotonicNs() / 1e9 >= $deadline) {
            throw new ToolUnavailable('prepare_persistence_deadline');
        }

        return $artifact;
    }
}
