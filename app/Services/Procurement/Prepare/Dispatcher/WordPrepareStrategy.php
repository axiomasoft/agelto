<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use RuntimeException;

final readonly class WordPrepareStrategy implements StagePrepareStrategy
{
    public function __construct(
        private XlsxResourceGuard $xlsxResourceGuard,
        private LibreOfficeTextPreparer $officeText,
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

        return $this->officeText->prepare(
            $source, $reservations, $execution, $deadline,
            conversion: [
                'inputPath' => $localSource,
                'outputDir' => $pdfOutDir,
                'workspaceDir' => $workspaceDir,
                'wallDeadline' => $wallDeadline,
            ],
            brokenPdfMessage: 'LibreOffice создал пустой или некорректный PDF.',
            publishMeta: ['source_format' => $extension],
        );
    }
}
