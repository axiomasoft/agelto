<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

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
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use RuntimeException;

final readonly class WordPrepareStrategy implements StagePrepareStrategy
{
    public function __construct(
        private XlsxResourceGuard $xlsxResourceGuard,
        private LibreOfficeConverter $libreOffice,
        private PdfTextExtractor $pdfTextExtractor,
        private PreparedArtifactPublisher $publisher,
        private ProcessClock $clock,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return in_array($format, [DocumentFormat::Docx, DocumentFormat::Doc, DocumentFormat::Rtf, DocumentFormat::Odt], true);
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        $extension = $evidence->extension;
        $localSource = $workspaceDir.'/source.'.$extension;

        if (in_array($extension, ['docx', 'odt'], true)) {
            try {
                $this->xlsxResourceGuard->assertSafeXmlEntries($localSource);
            } catch (ExecutionInterrupted|PolicyUnavailableException|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $exception->getMessage()));
            }
        }

        $pdfOutDir = $workspaceDir.'/word_pdf';
        if (! is_dir($pdfOutDir) && ! mkdir($pdfOutDir, 0700, true) && ! is_dir($pdfOutDir)) {
            throw new RuntimeException('Cannot create LibreOffice output directory.');
        }

        $remainingSeconds = max(1.0, $deadline - ($this->clock->monotonicNs() / 1e9));
        $wallDeadline = microtime(true) + $remainingSeconds;

        try {
            $pdfPath = $this->libreOffice->toPdf($localSource, $pdfOutDir, $wallDeadline, execution: $execution);
            if (! is_file($pdfPath) || @file_get_contents($pdfPath, false, null, 0, 4) !== '%PDF') {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ConversionFailed, 'LibreOffice создал пустой или некорректный PDF.'));
            }

            $extracted = $this->pdfTextExtractor->extractAnchoredPages($pdfPath, $workspaceDir, $execution, $deadline);
        } catch (OperationBudgetExceeded) {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
        } catch (ExecutionInterrupted|PolicyUnavailableException|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $exception) {
            if ($exception->tool === 'libreoffice') {
                throw $exception;
            }
            if (in_array($exception->reason, ['page_timeout', 'cancelled'], true)) {
                return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
            }
            if (in_array($exception->reason, ['memory_limit', 'cpu_limit', 'tmp_limit', 'nproc_limit', 'tool_output_limit', 'tool_stderr_limit'], true)
                || in_array($exception->exitCode, [-9, 137], true)) {
                return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
            }

            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ConversionFailed, $exception->getMessage()));
        } catch (RuntimeException $exception) {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ConversionFailed, $exception->getMessage()));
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
                'tool' => 'libreoffice+pdftotext',
                'source_format' => $extension,
                'page_count' => $extracted['page_count'],
            ],
            pageCount: $extracted['page_count'],
            toolVersion: 'libreoffice+pdftotext',
            pages: $extracted['pages'],
        );
    }
}
