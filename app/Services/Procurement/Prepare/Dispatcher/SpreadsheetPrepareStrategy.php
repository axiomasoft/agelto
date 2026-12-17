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
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Config\TypedConfig;
use RuntimeException;

final readonly class SpreadsheetPrepareStrategy implements StagePrepareStrategy
{
    public function __construct(
        private XlsxResourceGuard $xlsxResourceGuard,
        private TextGridRenderer $textGridRenderer,
        private LibreOfficeConverter $libreOffice,
        private PdfTextExtractor $pdfTextExtractor,
        private PreparedArtifactPublisher $publisher,
        private ProcessClock $clock,
    ) {}

    public function supports(DocumentFormat $format): bool
    {
        return in_array($format, [DocumentFormat::Xlsx, DocumentFormat::Xls, DocumentFormat::Xlsb, DocumentFormat::Ods], true);
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        return $this->executeSpreadsheet($source, $evidence, $reservations, $workspaceDir, $execution, $deadline);
    }

    public function executeSpreadsheet(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
        ?SpreadsheetSheetFilter $sheetFilter = null,
    ): StageOutcome {
        $extension = $evidence->extension;
        $localSource = $workspaceDir.'/source.'.$extension;
        $remainingSeconds = max(1.0, $deadline - ($this->clock->monotonicNs() / 1e9));
        $wallDeadline = microtime(true) + $remainingSeconds;

        $rustOutcome = $this->textGridRenderer->tryRustExcelPrepare($localSource, $extension, $wallDeadline, execution: $execution, sheetFilter: $sheetFilter);
        if ($rustOutcome['status'] === 'ok') {
            $rendered = $rustOutcome['rendered'];
            if ($rendered['sheets'] === 0 || $rendered['rows'] === 0 || trim($rendered['text']) === '') {
                return $this->emptyGridOutcome($source, $rendered['workbook_manifest']);
            }

            return $this->publishTextGrid($source, $reservations, $execution, $deadline, $rendered, tool: 'agelto-estimates-kit');
        }
        if ($rustOutcome['status'] === 'reject') {
            return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $rustOutcome['message']));
        }
        if ($rustOutcome['status'] === 'limit') {
            if ($rustOutcome['all_non_empty_sheets_service']) {
                return $this->emptyAfterFilterOutcome($source);
            }
        } else {
            if (in_array($extension, ['xlsx', 'ods', 'xlsb'], true)) {
                try {
                    $this->xlsxResourceGuard->assertSafeXmlEntries($localSource);
                } catch (ExecutionInterrupted|PolicyUnavailableException|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
                    throw $exception;
                } catch (RuntimeException $exception) {
                    return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $exception->getMessage()));
                }
            }

            if (in_array($extension, ['xls', 'xlsx', 'ods'], true) && $this->withinToolLimits($localSource, $extension)) {
                $rendered = $this->textGridRenderer->render($localSource, $extension, $wallDeadline, execution: $execution, sheetFilter: $sheetFilter, allowRust: false);
                if ($rendered !== false) {
                    if ($rendered['sheets'] === 0 || $rendered['rows'] === 0 || trim($rendered['text']) === '') {
                        return $this->emptyGridOutcome($source, $rendered['workbook_manifest']);
                    }

                    return $this->publishTextGrid($source, $reservations, $execution, $deadline, $rendered, tool: 'phpspreadsheet');
                }
            }
        }

        $fallbackSource = $this->prepareLibreOfficeFallbackSource(
            source: $source,
            localSource: $localSource,
            extension: $extension,
            workspaceDir: $workspaceDir,
            filter: $sheetFilter ?? new SpreadsheetSheetFilter,
            wallDeadline: $wallDeadline,
            execution: $execution,
        );
        if ($fallbackSource instanceof StageSucceeded) {
            return $fallbackSource;
        }

        // Fallback for .xlsb or workbooks exceeding PhpSpreadsheet grid limits: LibreOffice -> PDF -> anchored text.
        $pdfOutDir = $workspaceDir.'/lo_out';
        if (! is_dir($pdfOutDir) && ! mkdir($pdfOutDir, 0700, true) && ! is_dir($pdfOutDir)) {
            throw new RuntimeException('Cannot create LibreOffice output directory.');
        }

        try {
            $pdfPath = $this->libreOffice->toPdf($fallbackSource, $pdfOutDir, $wallDeadline, execution: $execution);
            if (! is_file($pdfPath) || @file_get_contents($pdfPath, false, null, 0, 4) !== '%PDF') {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::ConversionFailed, 'LibreOffice создал некорректный PDF для таблицы.'));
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
                'fallback_from' => $extension,
                'page_count' => $extracted['page_count'],
            ],
            pageCount: $extracted['page_count'],
            toolVersion: 'libreoffice+pdftotext',
            pages: $extracted['pages'],
        );
    }

    /** @param array<string,mixed> $manifest */
    private function emptyGridOutcome(PrepareSource $source, array $manifest): StageSucceeded
    {
        if (($manifest['empty_workbook'] ?? false) === true || ($manifest['filtered_service_sheets'] ?? []) === []) {
            return $this->unreadable($source, 'Книга не содержит строк с данными.');
        }

        return $this->emptyAfterFilterOutcome($source);
    }

    private function emptyAfterFilterOutcome(PrepareSource $source): StageSucceeded
    {
        return $this->unreadable($source, 'После фильтрации скрытых и служебных листов книга не содержит данных сметы.');
    }

    private function unreadable(PrepareSource $source, string $detail): StageSucceeded
    {
        return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $detail));
    }

    /**
     * @param  array{
     *     text: string,
     *     sheets: int,
     *     rows: int,
     *     hidden_structured_sheets: list<string>,
     *     workbook_manifest: array<string, mixed>, position_manifest: array<string,mixed>
     * }  $rendered
     */
    private function publishTextGrid(
        PrepareSource $source,
        PrepareReservations $reservations,
        ExecutionContext $execution,
        float $deadline,
        array $rendered,
        string $tool,
    ): StageOutcome {
        return $this->publisher->publishString(
            source: $source,
            reservations: $reservations,
            execution: $execution,
            deadline: $deadline,
            content: $rendered['text'],
            kind: RepresentationKind::TextGrid,
            mime: 'text/tab-separated-values',
            coverageUnit: CoverageUnit::Row,
            coverageTotal: max(1, $rendered['rows']),
            meta: [
                'tool' => $tool,
                'sheets' => $rendered['sheets'],
                'rows' => $rendered['rows'],
                'hidden_structured_sheets' => $rendered['hidden_structured_sheets'],
                'has_smeta_ru_source_sheets' => $rendered['hidden_structured_sheets'] !== [],
                'workbook_manifest' => $rendered['workbook_manifest'],
                'position_manifest' => $rendered['position_manifest'],
            ],
            toolVersion: $tool,
        );
    }

    private function withinToolLimits(string $localSource, string $extension): bool
    {
        if (! $this->xlsxResourceGuard->accepts($localSource, $extension, checkXmlEntities: false)) {
            return false;
        }

        $maxMb = TypedConfig::positiveFloat('ai.prepare.xlsx_max_mb', 25.0);
        $size = @filesize($localSource);

        return is_int($size) && $size <= $maxMb * 1024 * 1024;
    }

    private function prepareLibreOfficeFallbackSource(
        PrepareSource $source,
        string $localSource,
        string $extension,
        string $workspaceDir,
        SpreadsheetSheetFilter $filter,
        float $wallDeadline,
        ExecutionContext $execution,
    ): string|StageSucceeded {
        $maxDecodedBytes = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;

        $sheetHeaders = match ($extension) {
            'xlsx' => $this->xlsxResourceGuard->listXlsxSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'ods' => $this->xlsxResourceGuard->listOdsSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'xlsb' => $this->xlsxResourceGuard->listXlsbSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'xls' => $this->textGridRenderer->listXlsSheetHeaders($localSource, $wallDeadline, $execution),
            default => null,
        };

        if ($sheetHeaders === null) {
            return $this->unreadable($source, 'Не удалось прочитать структуру листов книги.');
        }
        if ($sheetHeaders === []) {
            return $this->unreadable($source, 'Книга не содержит листов.');
        }

        $selection = $filter->forConversion($sheetHeaders);
        if ($selection === null) {
            return $this->emptyAfterFilterOutcome($source);
        }
        if (! $selection['rewrite']) {
            return $localSource;
        }

        if ($extension !== 'xlsx') {
            return $this->unreadable($source, 'Формат не поддерживает выборочную конвертацию листов.');
        }

        $filteredSource = $workspaceDir.'/source-eligible.xlsx';

        return $this->xlsxResourceGuard->filterXlsxSheetsForFallback(
            sourcePath: $localSource,
            targetPath: $filteredSource,
            eligibleIndices: $selection['indices'],
            maxDecodedBytes: $maxDecodedBytes,
        ) ? $filteredSource : $this->unreadable($source, 'Не удалось подготовить выбранные листы для конвертации.');
    }
}
