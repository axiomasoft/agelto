<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Prepare\Dispatcher\ArchivePrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\ImagePrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\NativeEstimatePrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\PdfPrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\PlainTextPrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\SpreadsheetPrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\UnsupportedFormatStrategy;
use App\Services\Procurement\Prepare\Dispatcher\WordPrepareStrategy;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Contracts\ProcessClock;

/**
 * Universal format dispatcher running strictly inside fenced Process Core `PrepareHandler`.
 */
final readonly class PrepareStageDispatcher
{
    /** @var list<ArchivePrepareStrategy|PdfPrepareStrategy|SpreadsheetPrepareStrategy|StagePrepareStrategy> */
    private array $strategies;

    public function __construct(
        private DocumentFormatInspector $inspector,
        private ArchivePrepareStrategy $archiveStrategy,
        private NativeEstimatePrepareStrategy $nativeEstimateStrategy,
        private SpreadsheetPrepareStrategy $spreadsheetStrategy,
        private PdfPrepareStrategy $pdfStrategy,
        private WordPrepareStrategy $wordStrategy,
        private ImagePrepareStrategy $imageStrategy,
        private UnsupportedFormatStrategy $unsupportedStrategy,
        private PlainTextPrepareStrategy $plainText,
    ) {
        $this->strategies = [
            $this->archiveStrategy,
            $this->nativeEstimateStrategy,
            $this->spreadsheetStrategy,
            $this->pdfStrategy,
            $this->wordStrategy,
            $this->imageStrategy,
            $this->plainText,
            $this->unsupportedStrategy,
        ];
    }

    public function inspectMetadata(DocumentVersion $version): ?DocumentFormatEvidence
    {
        return $this->inspector->inspectMetadata($version, staging: true);
    }

    public function inspect(DocumentVersion $version, ?string $localPath = null): DocumentFormatEvidence
    {
        return $this->inspector->inspect($version, $localPath);
    }

    public function resolve(?DocumentFormat $format): ArchivePrepareStrategy|PdfPrepareStrategy|SpreadsheetPrepareStrategy|StagePrepareStrategy
    {
        if ($format === null) {
            return $this->unsupportedStrategy;
        }

        foreach ($this->strategies as $strategy) {
            if ($strategy->supports($format)) {
                return $strategy;
            }
        }

        return $this->unsupportedStrategy;
    }

    public function dispatch(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
        float $setupDeadline,
        PrepareOcrCheckpoint $progress,
        ContentHash $recipeHash,
        PdfPreparationTools $pdfTools,
        ProcessClock $clock,
        ?SpreadsheetSheetFilter $sheetFilter = null,
    ): StageOutcome {
        if ($evidence->reason !== null || $evidence->format === null) {
            return $this->unsupportedStrategy->execute($source, $evidence, $reservations, $workspaceDir, $execution, $deadline);
        }

        $strategy = $this->resolve($evidence->format);
        if ($strategy instanceof ArchivePrepareStrategy) {
            return $strategy->executeArchive(
                source: $source,
                evidence: $evidence,
                workspaceDir: $workspaceDir,
                execution: $execution,
                deadline: $deadline,
                progress: $progress,
                recipeHash: $recipeHash,
                clock: $clock,
            );
        }
        if ($strategy instanceof PdfPrepareStrategy) {
            return $strategy->executePdf(
                source: $source,
                progress: $progress,
                recipeHash: $recipeHash,
                reservations: $reservations,
                workspaceDir: $workspaceDir,
                execution: $execution,
                deadline: $deadline,
                setupDeadline: $setupDeadline,
                tools: $pdfTools,
                clock: $clock,
            );
        }

        if ($strategy instanceof SpreadsheetPrepareStrategy) {
            return $strategy->executeSpreadsheet(
                source: $source,
                evidence: $evidence,
                reservations: $reservations,
                workspaceDir: $workspaceDir,
                execution: $execution,
                deadline: $deadline,
                sheetFilter: $sheetFilter,
            );
        }

        return $strategy->execute($source, $evidence, $reservations, $workspaceDir, $execution, $deadline);
    }
}
