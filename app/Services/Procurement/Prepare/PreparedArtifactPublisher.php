<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Screening\EstimateCandidateScanner;
use App\Settings\DocumentAcquisitionSettings;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Publishes a single-pass prepared representation into fenced Process Core storage
 * (`BlobStore::put` + `verifyExisting`) and returns `StageSucceeded(PreparedDocument)`.
 */
final readonly class PreparedArtifactPublisher
{
    public const int DEFAULT_ARTIFACT_MAX_BYTES = 8_388_608;

    public function __construct(
        private BlobStore $blobs,
        private PreparePolicy $policy,
        private ProcessClock $clock,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<int>  $expandedChildDocumentIds
     * @param  list<PreparePage>  $pages
     */
    public function publishString(
        PrepareSource $source,
        PrepareReservations $reservations,
        ExecutionContext $execution,
        float $deadline,
        string $content,
        RepresentationKind $kind,
        string $mime,
        CoverageUnit $coverageUnit,
        int $coverageTotal,
        array $meta = [],
        ?int $pageCount = null,
        ?int $tokenEstimate = null,
        ?string $toolVersion = null,
        array $expandedChildDocumentIds = [],
        array $pages = [],
    ): StageOutcome {
        if (trim($content) === '' || ($meta['truncated'] ?? false) !== false) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        $isPagedText = $kind === RepresentationKind::Text && $coverageUnit === CoverageUnit::Page;
        if ($isPagedText) {
            if ($pages === [] || count($pages) !== $coverageTotal || ($pageCount !== null && $pageCount !== $coverageTotal)) {
                return new StageBlocked(BlockedReason::DocumentQuality);
            }
            foreach ($pages as $index => $page) {
                if ($page->page !== $index + 1 || ! $page->status->covered()) {
                    return new StageBlocked(BlockedReason::DocumentQuality);
                }
            }
        }

        if (strlen($content) > min($this->artifactMaxBytes(), $reservations->output->byteUpperBound)) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new ArtifactUnavailable('Prepare spool unavailable.');
        }

        try {
            if (fwrite($stream, $content) !== strlen($content) || ! rewind($stream)) {
                throw new ArtifactUnavailable('Prepare spool unavailable.');
            }

            if ($this->clock->monotonicNs() / 1e9 >= $deadline) {
                throw new ToolUnavailable('prepare_persistence_deadline');
            }

            $artifact = $this->blobs->put($reservations->output, $stream, $reservations->spool, $execution);
            $this->blobs->verifyExisting($artifact, $execution);

            if ($this->clock->monotonicNs() / 1e9 >= $deadline) {
                throw new ToolUnavailable('prepare_persistence_deadline');
            }
        } finally {
            fclose($stream);
        }

        $effectivePages = $isPagedText ? $pages : [new PreparePage(1, PageTextStatus::NativeText)];
        $manifestPagesCount = count($effectivePages);

        $checkpoint = new PrepareOcrCheckpoint(
            sourceHash: $source->blob->hash,
            recipeHash: $this->policy->hash,
            originalPages: $manifestPagesCount,
            pageLimit: $manifestPagesCount,
            pending: [],
            batches: [new PreparedBatch($artifact, $effectivePages)],
            failed: [],
            nextBatchSize: 1,
        );

        if ($kind === RepresentationKind::Text || $kind === RepresentationKind::TextGrid) {
            $meta['estimate_signals'] = (new EstimateCandidateScanner)->summary($content);
        }
        if (! array_key_exists('mixed_tax_or_method', $meta)) {
            $meta['mixed_tax_or_method'] = PrepareRoutingMetrics::detectMixedTaxOrMethod($content);
        }

        return new StageSucceeded(new PreparedDocument(
            head: $source->head,
            manifest: $checkpoint,
            text: $artifact,
            kind: $kind,
            mime: $mime,
            meta: $meta,
            coverageUnit: $coverageUnit,
            expandedChildDocumentIds: $expandedChildDocumentIds,
            coverageTotal: $isPagedText ? null : max(1, $coverageTotal),
            pageCount: $pageCount ?? ($isPagedText ? $manifestPagesCount : null),
            tokenEstimate: $tokenEstimate ?? (int) ceil(strlen($content) / 4),
            toolVersion: $toolVersion ?? $this->policy->toolsVersion,
        ));
    }

    public function artifactMaxBytes(): int
    {
        return self::resolveArtifactMaxBytes($this->policy);
    }

    public static function resolveArtifactMaxBytes(PreparePolicy $policy): int
    {
        $resolved = $policy->artifactBytes;

        try {
            $settings = app(DocumentAcquisitionSettings::class);
            if ($settings->prepare_artifact_max_bytes > 0) {
                $resolved = ($policy->artifactBytes !== self::DEFAULT_ARTIFACT_MAX_BYTES
                    && $settings->prepare_artifact_max_bytes === self::DEFAULT_ARTIFACT_MAX_BYTES)
                    ? $policy->artifactBytes
                    : $settings->prepare_artifact_max_bytes;
            }
        } catch (MissingSettings) {
        } catch (\Exception $failure) {
            throw new PolicyUnavailableException('Unable to resolve the preparation artifact limit.', previous: $failure);
        }

        return min($resolved, $policy->tmpBytes);
    }
}
