<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Screening\PdfPageSlicer;

/**
 * Shared attached-work planner for both ScreeningFinalizer and LaunchCandidateAnalysisAction.
 * Dispatches one whole-file job for non-PDF attachments and PDFs <= 20 pages,
 * and bounded qpdf slices (up to 20 pages with 2-page read-only overlap) when a PDF exceeds 20 pages.
 */
final readonly class AttachedDocumentWorkPlanner
{
    public const int MAX_WHOLE_PDF_PAGES = 20;

    public const int OVERLAP_PAGES = 2;

    public function __construct(private ?PdfPageSlicer $pdfSlicer = null) {}

    /**
     * @param  list<array{page_start: int, page_end: int, estimate_ordinal?: int}>|null  $segmentRanges
     * @return non-empty-list<DocumentExtractionInput>
     */
    public function planForRun(
        AnalysisRunSnapshot $run,
        ?PrepareRoutingMetrics $metrics = null,
        ?DiscoveryCheckpoint $discovery = null,
        ?array $segmentRanges = null,
    ): array {
        $doc = LedgerRow::one(
            'SELECT v.filename, v.mime, r.page_count
             FROM prc_document_versions v
             JOIN prc_document_representations r ON r.document_version_id = v.id
             WHERE v.id = ? AND r.id = ?',
            [$run->documentVersionId, $run->representationId],
        );

        if (! $this->isPdf($doc?->string('filename') ?? '', $doc?->nullableString('mime'))) {
            return [new DocumentExtractionInput($run->id, $run->recipe->hash)];
        }

        $docPageCount = $doc !== null ? $doc->nullableInt('page_count') : null;
        $metricPageCount = $metrics !== null ? $metrics->pageCount : null;
        $pageCount = $run->source !== null
            ? $run->source->pageCount
            : max(1, $docPageCount ?? $metricPageCount ?? 1);

        if ($pageCount <= self::MAX_WHOLE_PDF_PAGES) {
            return [new DocumentExtractionInput($run->id, $run->recipe->hash)];
        }

        $effectiveSegments = $segmentRanges ?? $this->segmentRangesFromDiscovery($pageCount, $discovery);
        $chunks = ($this->pdfSlicer ?? new PdfPageSlicer)->planPageChunks(
            totalPages: $pageCount,
            maxPagesPerChunk: self::MAX_WHOLE_PDF_PAGES,
            overlapPages: self::OVERLAP_PAGES,
            segmentRanges: $effectiveSegments,
        );

        $inputs = [];
        foreach ($chunks as $chunk) {
            $inputs[] = new DocumentExtractionInput(
                analysisRunId: $run->id,
                recipeHash: $run->recipe->hash,
                sliceIndex: $chunk['chunk_index'],
                targetStartPage: $chunk['target_start'],
                targetEndPage: $chunk['target_end'],
                sliceStartPage: $chunk['slice_start'],
                sliceEndPage: $chunk['slice_end'],
                contextLeadPages: $chunk['context_lead_pages'],
                estimateOrdinal: $chunk['estimate_ordinal'] ?? null,
            );
        }

        return $inputs !== [] ? $inputs : [new DocumentExtractionInput($run->id, $run->recipe->hash)];
    }

    /**
     * @return ?list<array{page_start: int, page_end: int, estimate_ordinal: int}>
     */
    public function segmentRangesFromDiscovery(int $pageCount, ?DiscoveryCheckpoint $discovery): ?array
    {
        if ($discovery === null || count($discovery->assignments) !== $pageCount || $pageCount < 1) {
            return null;
        }

        $segments = [];
        $seenOrdinals = [];
        $currentOrdinal = null;
        $segmentStart = 1;
        for ($zeroPage = 0; $zeroPage < $pageCount; $zeroPage++) {
            $ordinal = $discovery->assignments[$zeroPage] ?? null;
            if (! is_int($ordinal) || $ordinal < 1) {
                return null;
            }
            $onePage = $zeroPage + 1;
            if ($currentOrdinal === null) {
                $currentOrdinal = $ordinal;
                $segmentStart = $onePage;
                $seenOrdinals[$ordinal] = true;
            } elseif ($ordinal !== $currentOrdinal) {
                if (isset($seenOrdinals[$ordinal])) {
                    return null;
                }
                $segments[] = [
                    'estimate_ordinal' => $currentOrdinal,
                    'page_start' => $segmentStart,
                    'page_end' => $onePage - 1,
                ];
                $currentOrdinal = $ordinal;
                $segmentStart = $onePage;
                $seenOrdinals[$ordinal] = true;
            }
        }
        $segments[] = [
            'estimate_ordinal' => $currentOrdinal,
            'page_start' => $segmentStart,
            'page_end' => $pageCount,
        ];

        return $segments;
    }

    /**
     * @param  list<AnalysisWindowPlan>  $plans
     * @return ?list<array{page_start: int, page_end: int, estimate_ordinal: int}>
     */
    public function segmentRangesFromPlans(array $plans, int $pageCount): ?array
    {
        if ($plans === [] || $pageCount < 1) {
            return null;
        }

        $segments = [];
        foreach ($plans as $plan) {
            if (! $plan->required instanceof PageRange) {
                return null;
            }
            $segments[] = [
                'estimate_ordinal' => $plan->estimateOrdinal,
                'page_start' => $plan->required->start + 1,
                'page_end' => $plan->required->end,
            ];
        }

        usort($segments, static fn (array $a, array $b): int => $a['page_start'] <=> $b['page_start']);
        $cursor = 1;
        foreach ($segments as $segment) {
            if ($segment['page_start'] !== $cursor || $segment['page_end'] < $segment['page_start'] || $segment['page_end'] > $pageCount) {
                return null;
            }
            $cursor = $segment['page_end'] + 1;
        }

        return $cursor === $pageCount + 1 ? $segments : null;
    }

    private function isPdf(string $filename, ?string $mime): bool
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf') {
            return true;
        }

        return is_string($mime) && strtolower(trim($mime)) === 'application/pdf';
    }
}
