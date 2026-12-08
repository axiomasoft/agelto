<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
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

        if (in_array($extension, ['xlsx', 'ods', 'xlsb'], true)) {
            try {
                $this->xlsxResourceGuard->assertSafeXmlEntries($localSource);
            } catch (ExecutionInterrupted|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                return new StageSucceeded(new UnprocessableDocumentResult($source->head, UnprocessableReason::UnreadableFormat, $exception->getMessage()));
            }
        }

        if (in_array($extension, ['xls', 'xlsx', 'ods'], true) && $this->withinToolLimits($localSource, $extension)) {
            $rendered = $this->textGridRenderer->render($localSource, $extension, $wallDeadline, execution: $execution, sheetFilter: $sheetFilter);
            if ($rendered !== false) {
                if ($rendered['sheets'] === 0 || $rendered['rows'] === 0 || trim($rendered['text']) === '') {
                    return new StageSucceeded(new UnprocessableDocumentResult(
                        head: $source->head,
                        reason: UnprocessableReason::UnreadableFormat,
                        detail: 'После фильтрации скрытых и служебных листов книга не содержит данных сметы.',
                    ));
                }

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
                        'tool' => 'phpspreadsheet',
                        'sheets' => $rendered['sheets'],
                        'rows' => $rendered['rows'],
                        'hidden_structured_sheets' => $rendered['hidden_structured_sheets'],
                        'has_smeta_ru_source_sheets' => $rendered['hidden_structured_sheets'] !== [],
                        'workbook_manifest' => $rendered['workbook_manifest'],
                    ],
                    toolVersion: 'phpspreadsheet',
                );
            }
        }

        $fallbackSource = $this->prepareLibreOfficeFallbackSource(
            localSource: $localSource,
            extension: $extension,
            workspaceDir: $workspaceDir,
            filter: $sheetFilter ?? new SpreadsheetSheetFilter,
            wallDeadline: $wallDeadline,
            execution: $execution,
        );
        if ($fallbackSource === null) {
            return new StageSucceeded(new UnprocessableDocumentResult(
                head: $source->head,
                reason: UnprocessableReason::UnreadableFormat,
                detail: 'После фильтрации скрытых и служебных листов книга не содержит данных сметы.',
            ));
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
        } catch (ExecutionInterrupted|ToolCleanupUnconfirmed|ToolUnavailable|ArtifactUnavailable $exception) {
            throw $exception;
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
        string $localSource,
        string $extension,
        string $workspaceDir,
        SpreadsheetSheetFilter $filter,
        float $wallDeadline,
        ExecutionContext $execution,
    ): ?string {
        $maxDecodedBytes = TypedConfig::positiveInt('ai.prepare.xlsx_max_decoded_mb', 128) * 1024 * 1024;

        $sheetHeaders = match ($extension) {
            'xlsx' => $this->xlsxResourceGuard->listXlsxSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'ods' => $this->xlsxResourceGuard->listOdsSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'xlsb' => $this->xlsxResourceGuard->listXlsbSheetHeaders($localSource, $maxDecodedBytes, checkXmlEntities: false),
            'xls' => $this->textGridRenderer->listXlsSheetHeaders($localSource, $wallDeadline, $execution),
            default => null,
        };

        if ($sheetHeaders === null || $sheetHeaders === []) {
            return null;
        }

        $visibleNonServiceIndices = [];
        $visibleServiceIndices = [];
        $smetaRuIndices = [];
        $smetaRuHiddenIndices = [];

        foreach ($sheetHeaders as $index => $header) {
            $title = $header['name'];
            $isVisible = $header['state'] === 'visible';
            $isService = $filter->isServiceSheet($title);
            $isSmetaRu = $filter->isSmetaRuStructured($title);

            if ($isVisible && ! $isService) {
                $visibleNonServiceIndices[] = $index;
            } elseif ($isVisible) {
                $visibleServiceIndices[] = $index;
            }

            if ($isSmetaRu) {
                $smetaRuIndices[] = $index;
                if (! $isVisible) {
                    $smetaRuHiddenIndices[] = $index;
                }
            }
        }

        if ($visibleNonServiceIndices !== []) {
            $eligibleIndices = $visibleNonServiceIndices;
            $hasVisibleIneligible = $visibleServiceIndices !== [];
            $needsUnhide = false;
        } elseif ($smetaRuIndices !== []) {
            $eligibleIndices = $smetaRuIndices;
            $eligibleLookup = array_flip($eligibleIndices);
            $hasVisibleIneligible = false;
            foreach ($visibleServiceIndices as $idx) {
                if (! isset($eligibleLookup[$idx])) {
                    $hasVisibleIneligible = true;
                    break;
                }
            }
            $needsUnhide = $smetaRuHiddenIndices !== [];
        } else {
            return null;
        }

        if (! $hasVisibleIneligible && ! $needsUnhide) {
            return $localSource;
        }

        if ($extension !== 'xlsx') {
            return null;
        }

        $filteredSource = $workspaceDir.'/source-eligible.xlsx';

        return $this->xlsxResourceGuard->filterXlsxSheetsForFallback(
            sourcePath: $localSource,
            targetPath: $filteredSource,
            eligibleIndices: $eligibleIndices,
            maxDecodedBytes: $maxDecodedBytes,
        ) ? $filteredSource : null;
    }
}
