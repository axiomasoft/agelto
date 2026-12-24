<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\OcrConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use RuntimeException;

final readonly class ImagePrepareStrategy implements StagePrepareStrategy
{
    private const int MIN_IMAGE_BYTES = 64;

    public function __construct(
        private OcrConverter $ocrConverter,
        private PdfTextExtractor $pdfTextExtractor,
        private PreparedArtifactPublisher $publisher,
        private ProcessClock $clock,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return in_array($format, [
            DocumentFormat::Jpeg,
            DocumentFormat::Png,
            DocumentFormat::Tiff,
            DocumentFormat::Bmp,
            DocumentFormat::Webp,
        ], true);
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
        $size = @filesize($localSource);
        if (! is_int($size) || $size < self::MIN_IMAGE_BYTES) {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::UnreadableFormat,
                detail: 'Изображение пустое или ниже минимального порога размера.',
            ));
        }

        $ocrPdf = $workspaceDir.'/image-ocr.pdf';
        $sidecar = $workspaceDir.'/image-ocr.txt';
        $remainingSeconds = max(1.0, $deadline - ($this->clock->monotonicNs() / 1e9));
        $wallDeadline = microtime(true) + $remainingSeconds;

        try {
            $this->ocrConverter->run($localSource, $ocrPdf, $sidecar, $wallDeadline, requirePdfChainTail: false, execution: $execution);
            $rawText = is_file($sidecar) ? (string) file_get_contents($sidecar) : '';
            $extracted = $this->pdfTextExtractor->extractAnchoredPages(
                pdfPath: $ocrPdf,
                workspaceDir: $workspaceDir,
                execution: $execution,
                deadline: $deadline,
                allowOcrFallback: false,
                textStatus: PageTextStatus::OcrText,
            );
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (ExecutionInterrupted|PolicyUnavailableException|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $exception) {
            if (in_array($exception->reason, ['page_timeout', 'cancelled'], true)) {
                return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
            }
            if (in_array($exception->reason, ['memory_limit', 'cpu_limit', 'tmp_limit', 'nproc_limit', 'tool_output_limit', 'tool_stderr_limit'], true)
                || in_array($exception->exitCode, [-9, 137], true)) {
                return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
            }

            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::OcrFailed,
                detail: $exception->getMessage(),
            ));
        } catch (RuntimeException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::OcrFailed,
                detail: $exception->getMessage(),
            ));
        }

        $hasOcrText = array_any(
            $extracted['pages'],
            static fn (PreparePage $page): bool => $page->status === PageTextStatus::OcrText,
        );

        if (! $hasOcrText && trim($rawText) === '') {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::OcrFailed,
                detail: 'OCR изображения не извлёк ни одного символа.',
            ));
        }

        if (! $hasOcrText) {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::OcrFailed,
                detail: 'OCR PDF не содержит извлекаемого текстового слоя.',
            ));
        }

        return $this->publisher->publishString(
            source: $source,
            reservations: $reservations,
            execution: $execution,
            deadline: $deadline,
            content: $extracted['text'],
            kind: RepresentationKind::Text,
            mime: 'text/plain',
            coverageUnit: CoverageUnit::Page,
            coverageTotal: max(1, $extracted['page_count']),
            meta: [
                'tool' => 'ocrmypdf',
                'source_format' => $evidence->extension,
                'page_count' => $extracted['page_count'],
                'page_geometry' => $extracted['page_geometry'],
                'geometry_incomplete' => count($extracted['page_geometry']) !== $extracted['page_count']
                    || array_any($extracted['page_geometry'], static fn (array $page): bool => ($page['unmapped'] ?? null) !== 0),
            ],
            pageCount: $extracted['page_count'],
            toolVersion: 'ocrmypdf',
            pages: $extracted['pages'],
        );
    }
}
