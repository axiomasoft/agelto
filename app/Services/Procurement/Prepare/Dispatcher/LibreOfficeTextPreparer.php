<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\CoverageUnit;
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
use App\Services\Procurement\Prepare\DocxStructure;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use RuntimeException;

final readonly class LibreOfficeTextPreparer
{
    public function __construct(
        private LibreOfficeConverter $libreOffice,
        private PdfTextExtractor $pdfTextExtractor,
        private PreparedArtifactPublisher $publisher,
        private ProcessClock $clock,
    ) {}

    /**
     * @param  array{inputPath: string, outputDir: string, workspaceDir: string, wallDeadline: float}  $conversion
     * @param  array<string, string>  $publishMeta
     */
    public function prepare(
        PrepareSource $source,
        PrepareReservations $reservations,
        ExecutionContext $execution,
        float $deadline,
        array $conversion,
        string $brokenPdfMessage,
        array $publishMeta,
    ): StageOutcome {
        try {
            $pdfPath = $this->libreOffice->toPdf($conversion['inputPath'], $conversion['outputDir'], $conversion['wallDeadline'], execution: $execution);
            if (! is_file($pdfPath) || @file_get_contents($pdfPath, false, null, 0, 4) !== '%PDF') {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ConversionFailed, $brokenPdfMessage));
            }

            $extracted = $this->pdfTextExtractor->extractAnchoredPages($pdfPath, $conversion['workspaceDir'], $execution, $deadline);
        } catch (OperationBudgetExceeded) {
            return $this->sliceExhausted();
        } catch (ExecutionInterrupted|PolicyUnavailableException|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $exception) {
            if ($exception->tool === 'libreoffice') {
                throw $exception;
            }
            if (in_array($exception->reason, ['page_timeout', 'cancelled'], true)) {
                return $this->sliceExhausted();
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
                ...$publishMeta,
                ...(($publishMeta['source_format'] ?? null) === 'docx'
                    ? ['docx_structure' => DocxStructure::read($conversion['inputPath'])] : []),
                'page_count' => $extracted['page_count'],
                'page_geometry' => $extracted['page_geometry'],
                'geometry_incomplete' => count($extracted['page_geometry']) !== $extracted['page_count']
                    || array_any($extracted['page_geometry'], static fn (array $page): bool => ($page['unmapped'] ?? null) !== 0),
            ],
            pageCount: $extracted['page_count'],
            toolVersion: 'libreoffice+pdftotext',
            pages: $extracted['pages'],
        );
    }

    private function sliceExhausted(): StageDeferred
    {
        return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($this->clock->dbNow()->value->modify('+1 second')));
    }
}
