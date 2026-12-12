<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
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
        $pdfinfoBin = TypedConfig::nonEmptyString('ai.tools.pdfinfo_bin', 'pdfinfo');
        $pdftotextBin = TypedConfig::nonEmptyString('ai.tools.pdftotext_bin', 'pdftotext');
        $maxOutputBytes = PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy);

        $info = $this->process->run([$pdfinfoBin, $pdfPath], $workspaceDir, $execution, $deadline, $this->policy->tmpBytes, inputPath: $pdfPath);
        $pageCount = 1;
        if (preg_match('/^Pages:\s+(\d+)$/m', $info, $match) === 1 && (int) $match[1] >= 1) {
            $pageCount = (int) $match[1];
        }

        $pages = $this->extractRawPages($pdftotextBin, $pdfPath, $pageCount, $workspaceDir, $execution, $deadline, $maxOutputBytes);
        $pageBatchOcr = $this->pageBatchOcr ?? new PageBatchOcr($this->process, $this->policy);

        $pageStatuses = [];
        /** @var array<int, int> $needsOcrFallback */
        $needsOcrFallback = [];

        foreach ($pages as $index => $pageText) {
            $pageNumber = $index + 1;
            if (trim($pageText) !== '') {
                $pageStatuses[$index] = new PreparePage($pageNumber, $textStatus);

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
            $ocrPages = $this->ocrFallbackPages($pdfPath, implode(',', $selected), $pageCount, $pdftotextBin, $workspaceDir, $execution, $deadline, $maxOutputBytes);
            foreach ($selected as $index => $pageNumber) {
                $ocrText = $ocrPages[$index] ?? '';
                if ($this->nonWhitespaceLength($ocrText) >= 3) {
                    $pages[$index] = $ocrText;
                    $pageStatuses[$index] = new PreparePage($pageNumber, PageTextStatus::OcrText);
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
    private function extractRawPages(
        string $pdftotextBin,
        string $pdfPath,
        int $pageCount,
        string $workspaceDir,
        ?ExecutionContext $execution,
        float $deadline,
        int $maxOutputBytes,
    ): array {
        $raw = $this->process->run(
            [$pdftotextBin, '-layout', '-enc', 'UTF-8', $pdfPath, '-'],
            $workspaceDir,
            $execution,
            $deadline,
            $this->policy->tmpBytes,
            inputPath: $pdfPath,
            maxOutputBytes: $maxOutputBytes,
        );

        $pages = explode("\f", $raw);
        if (end($pages) === '') {
            array_pop($pages);
        }

        if (count($pages) === $pageCount) {
            return $pages;
        }

        $pages = [];
        for ($p = 1; $p <= $pageCount; $p++) {
            $pageOut = $this->process->run(
                [$pdftotextBin, '-layout', '-enc', 'UTF-8', '-f', (string) $p, '-l', (string) $p, $pdfPath, '-'],
                $workspaceDir,
                $execution,
                $deadline,
                $this->policy->tmpBytes,
                inputPath: $pdfPath,
                maxOutputBytes: $maxOutputBytes,
            );
            $pages[] = str_replace("\f", '', $pageOut);
        }

        return $pages;
    }

    /** @return list<string> */
    private function ocrFallbackPages(
        string $pdfPath,
        string $selectedPages,
        int $pageCount,
        string $pdftotextBin,
        string $workspaceDir,
        ?ExecutionContext $execution,
        float $deadline,
        int $maxOutputBytes,
    ): array {
        $ocrPdf = rtrim($workspaceDir, '/').'/extract-ocr-'.bin2hex(random_bytes(4)).'.pdf';
        try {
            $this->process->run(
                [
                    TypedConfig::nonEmptyString('ai.tools.ocrmypdf_bin', 'ocrmypdf'),
                    '--skip-text', '--pages', $selectedPages,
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

            return $this->extractRawPages($pdftotextBin, $ocrPdf, $pageCount, $workspaceDir, $execution, $deadline, $maxOutputBytes);
        } catch (ToolFailed) {
            return [];
        } finally {
            if (is_file($ocrPdf)) {
                @unlink($ocrPdf);
            }
        }
    }

    private function nonWhitespaceLength(string $text): int
    {
        return mb_strlen((string) preg_replace('/\s+/u', '', $text), 'UTF-8');
    }
}
