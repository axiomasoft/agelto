<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Support\Config\TypedConfig;

/**
 * Extracts `[page:P]`-anchored UTF-8 text from a PDF file inside a fenced workspace.
 */
final readonly class PdfTextExtractor
{
    public function __construct(
        private BoundedToolProcess $process,
        private PreparePolicy $policy,
        private ?PageBatchOcr $pageBatchOcr = null,
    ) {}

    /**
     * @return array{text: string, page_count: int, pages: list<PreparePage>}
     */
    public function extractAnchoredPages(
        string $pdfPath,
        string $workspaceDir,
        ?ExecutionContext $execution,
        float $deadline,
        bool $allowOcrFallback = true,
        PageTextStatus $textStatus = PageTextStatus::NativeText,
    ): array {
        $pdfPath = $this->process->inputPath($pdfPath);
        $reader = new PdfPageTextReader($this->process, $this->policy, $workspaceDir, $execution, $deadline);
        $pageCount = $reader->pageCount($pdfPath);
        $pages = $reader->read($pdfPath, $pageCount);
        $pageBatchOcr = $this->pageBatchOcr ?? new PageBatchOcr($this->process, $this->policy);

        $images = $allowOcrFallback && $textStatus === PageTextStatus::NativeText
            ? $reader->imagePages($pdfPath, $pageCount) : [];
        $pageStatuses = [];
        /** @var array<int, int> $needsOcrFallback */
        $needsOcrFallback = [];

        foreach ($pages as $index => $pageText) {
            $pageNumber = $index + 1;
            if (trim($pageText) !== '') {
                if (isset($images[$pageNumber])) {
                    $needsOcrFallback[$index] = $pageNumber;
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::NotAttempted);
                } else {
                    $pageStatuses[$index] = new PreparePage($pageNumber, $textStatus);
                }

                continue;
            }

            $blankEvidence = $pageBatchOcr->probeBlankPage($pdfPath, $pageNumber, $workspaceDir, $execution, $deadline);
            if ($blankEvidence !== null) {
                $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::ProvedBlank, $blankEvidence);
            } else {
                $needsOcrFallback[$index] = $pageNumber;
                $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::Unrecognized);
            }
        }

        if ($needsOcrFallback !== [] && $allowOcrFallback) {
            $selected = array_slice($needsOcrFallback, 0, $this->policy->maxPages, true);
            $ocrPages = $this->ocrFallbackPages($pdfPath, implode(',', $selected), $pageCount, $reader, $workspaceDir, $execution, $deadline);
            foreach ($selected as $index => $pageNumber) {
                $ocrText = $ocrPages[$index] ?? '';
                if (PdfPageTextReader::preservesLayer($pages[$index], $ocrText)) {
                    $pages[$index] = $ocrText;
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::OcrText);
                } else {
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::Unrecognized);
                }
            }
        }

        $anchored = '';
        foreach ($pages as $index => $pageText) {
            $pageNumber = $index + 1;
            $anchored .= '[page:'.$pageNumber."]\n".$pageText."\n";
        }

        return [
            'text' => $anchored,
            'page_count' => $pageCount,
            'pages' => array_values($pageStatuses),
        ];
    }

    /** @return list<string> */
    private function ocrFallbackPages(
        string $pdfPath,
        string $selectedPages,
        int $pageCount,
        PdfPageTextReader $reader,
        string $workspaceDir,
        ?ExecutionContext $execution,
        float $deadline,
    ): array {
        $ocrPdf = rtrim($workspaceDir, '/').'/extract-ocr-'.bin2hex(random_bytes(4)).'.pdf';
        try {
            $this->process->run(
                [
                    TypedConfig::nonEmptyString('ai.tools.ocrmypdf_bin', 'ocrmypdf'),
                    '--force-ocr', '--pages', $selectedPages,
                    '--jobs', '1',
                    '--max-image-mpixels', '250',
                    '--output-type', 'pdf',
                    '--language', $this->policy->languages,
                    '--tesseract-timeout', (string) $this->policy->tesseractTimeout,
                    $pdfPath,
                    $ocrPdf,
                ],
                $workspaceDir,
                $execution,
                $deadline,
                $this->policy->tmpBytes,
                inputPath: $pdfPath,
            );

            if (! is_file($ocrPdf)) {
                return [];
            }

            return $reader->read($ocrPdf, $pageCount);
        } catch (ToolFailed $failure) {
            if ($failure->reason !== null || in_array($failure->exitCode, [-9, 137], true)) {
                throw $failure;
            }

            return [];
        } finally {
            if (is_file($ocrPdf)) {
                @unlink($ocrPdf);
            }
        }
    }
}
