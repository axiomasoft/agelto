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
     * @return array{text: string, page_count: int, pages: list<PreparePage>,page_geometry:list<array<string,mixed>>}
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

        $sources = [];
        foreach ($pageStatuses as $index => $status) {
            $sources[] = match ($status->status) {
                PageTextStatus::ProvedBlank => 'blank',
                PageTextStatus::OcrText => 'ocr',
                default => isset($needsOcrFallback[$index]) ? (trim($pages[$index] ?? throw new \LogicException("Missing page text at index {$index}.")) === '' ? 'ocr' : 'mixed') : 'native',
            };
        }
        if ($needsOcrFallback !== [] && $allowOcrFallback) {
            $selected = array_slice($needsOcrFallback, 0, $this->policy->maxPages, true);
            [$ocrPages, $geometry] = $this->ocrFallbackPages($pdfPath, implode(',', $selected), $pageCount, $reader, $workspaceDir, $execution, $deadline, $sources, $pages);
            foreach ($selected as $index => $pageNumber) {
                $merged = $ocrPages[$index] ?? null;
                if ($merged !== null) {
                    $pages[$index] = $merged;
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::OcrText);
                } else {
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::Unrecognized);
                }
            }
        } else {
            $geometry = $reader->geometry($pdfPath, $pages, $sources);
        }

        $anchored = '';
        foreach ($pages as $index => $pageText) {
            $pageNumber = $index + 1;
            $anchored .= '[page:'.$pageNumber."]\n".$pageText."\n";
        }

        return [
            'text' => $anchored,
            'page_count' => $pageCount,
            'page_geometry' => $geometry,
            'pages' => array_values($pageStatuses),
        ];
    }

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $native
     * @return array{array<int,string>, list<array<string,mixed>>}
     */
    private function ocrFallbackPages(
        string $pdfPath,
        string $selectedPages,
        int $pageCount,
        PdfPageTextReader $reader,
        string $workspaceDir,
        ?ExecutionContext $execution,
        float $deadline,
        array $sources,
        array $native,
    ): array {
        $ocrPdf = rtrim($workspaceDir, '/').'/extract-ocr-'.bin2hex(random_bytes(4)).'.pdf';
        try {
            $this->process->run(
                [
                    TypedConfig::nonEmptyString('ai.tools.ocrmypdf_bin', 'ocrmypdf'),
                    '--force-ocr', '--rotate-pages', '--pages', $selectedPages,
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
                return [[], []];
            }

            $pages = $reader->read($ocrPdf, $pageCount);
            $chosen = $native;
            $recognized = [];
            foreach ($pages as $index => $text) {
                if (in_array($sources[$index] ?? throw new \LogicException("Missing source at index {$index}."), ['mixed', 'ocr'], true)) {
                    $merged = PdfPageTextReader::mixedText($native[$index] ?? throw new \LogicException("Missing native page text at index {$index}."), $text);
                    if ($merged !== null) {
                        $chosen[$index] = $recognized[$index] = $merged;
                    }
                }
            }

            return [$recognized, $reader->geometry($ocrPdf, array_values($chosen), $sources)];
        } catch (ToolFailed $failure) {
            if ($failure->reason !== null || in_array($failure->exitCode, [-9, 137], true)) {
                throw $failure;
            }

            return [[], []];
        } finally {
            if (is_file($ocrPdf)) {
                @unlink($ocrPdf);
            }
        }
    }
}
