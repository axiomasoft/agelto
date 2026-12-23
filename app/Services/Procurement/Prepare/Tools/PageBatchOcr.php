<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;

/** Page-preserving output PDF extraction, never sidecar-only text. Original bytes stay immutable. */
final class PageBatchOcr implements PdfPreparationTools
{
    /** @var array<string, true> */
    private static array $verifiedToolVersions = [];

    public function __construct(private readonly BoundedToolProcess $process, private readonly PreparePolicy $policy) {}

    public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
    {
        $reader = new PdfPageTextReader($this->process, $this->policy, $directory, $execution, $deadline);
        $count = $reader->pageCount($source);
        $this->assertToolVersions($directory, $execution, $deadline);

        return $count;
    }

    private function assertToolVersions(string $directory, ExecutionContext $execution, float $deadline): void
    {
        $versionCommands = [
            [$this->toolBin('qpdf_bin', 'qpdf'), '--version'],
            [$this->toolBin('ocrmypdf_bin', 'ocrmypdf'), '--version'],
            [$this->toolBin('tesseract_bin', 'tesseract'), '--version'],
            [$this->toolBin('pdftotext_bin', 'pdftotext'), '-v'],
            [$this->toolBin('pdfinfo_bin', 'pdfinfo'), '-v'],
        ];

        $cacheKey = $this->toolVersionCacheKey($versionCommands);
        if ($cacheKey !== null && isset(self::$verifiedToolVersions[$cacheKey])) {
            return;
        }

        // Recipe carries tool major identities; patch security upgrades must not break sealed recipes.
        $versions = [];
        foreach ($versionCommands as $command) {
            $versions[] = explode("\n", trim($this->process->run($command, $directory, $execution, $deadline, $this->policy->tmpBytes, includeStderr: true)), 2)[0];
        }
        $actualMajors = [];
        foreach ($versions as $banner) {
            $bannerMajors = $this->extractMajorVersions($banner);
            if ($bannerMajors !== []) {
                $actualMajors[] = $bannerMajors[0];
            }
        }
        $expectedMajors = $this->extractMajorVersions($this->policy->toolsVersion);
        if ($expectedMajors !== [] && count($expectedMajors) === count($versions) && count($actualMajors) === count($expectedMajors)) {
            if ($actualMajors !== $expectedMajors) {
                throw new PreparationRecipeMismatch('Installed tool major versions differ from the sealed preparation recipe.');
            }
        } elseif (implode(' ', $versions) !== $this->policy->toolsVersion) {
            throw new PreparationRecipeMismatch('Installed tool versions differ from the sealed preparation recipe.');
        }

        if ($cacheKey !== null) {
            self::$verifiedToolVersions[$cacheKey] = true;
        }
    }

    /** @param list<non-empty-list<string>> $versionCommands */
    private function toolVersionCacheKey(array $versionCommands): ?string
    {
        if (function_exists('app') && app()->runningUnitTests()) {
            return null;
        }

        $parts = [$this->policy->toolsVersion];
        foreach ($versionCommands as $command) {
            $bin = $command[0];
            $resolved = is_file($bin) ? (realpath($bin) ?: $bin) : $bin;
            $mtime = is_file($resolved) ? (string) (@filemtime($resolved) ?: 0) : 'path';
            $parts[] = $resolved.'@'.$mtime;
        }

        return implode('|', $parts);
    }

    public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
    {
        $started = Monotonic::nanoseconds();
        $prefix = $directory.'/batch-'.bin2hex(random_bytes(6));
        $pdf = $prefix.'.pdf';
        $ocr = $prefix.'-ocr.pdf';
        $sidecar = $prefix.'.sidecar';
        $subset = $prefix.'-layout.pdf';
        $upright = $prefix.'-upright.pdf';
        $cleanupConfirmed = true;

        try {
            $reader = new PdfPageTextReader($this->process, $this->policy, $directory, $execution, $deadline);
            $warning = false;
            try {
                $this->run([$this->toolBin('qpdf_bin', 'qpdf'), $source, '--pages', '.', ($range->start + 1).'-'.$range->end, '--', $pdf], $directory, $execution, $deadline, inputPath: $source);
            } catch (ToolFailed $failure) {
                // qpdf can recover a damaged cross-reference table. Read what remains,
                // but never attest coverage after any warning.
                if ($failure->exitCode !== 3 || $failure->reason !== null || ! is_file($pdf) || is_link($pdf)
                    || $reader->pageCount($pdf) !== $range->length()) {
                    throw $failure;
                }
                $warning = true;
            }
            $native = $reader->read($pdf, $range->length());

            // A long text layer can coexist with a scanned table on the very same page.
            $images = array_any($native, static fn (string $text): bool => trim($text) !== '')
                ? $reader->imagePages($pdf, $range->length())
                : [];
            $selected = [];
            $blanks = [];
            $mixed = [];
            $budget = min($range->ocrBudget, $this->policy->maxPages);
            foreach ($native as $i => $nativePageText) {
                $length = $this->nonWhitespaceLength($nativePageText);
                if (isset($images[$i + 1]) && $length > 0) {
                    $mixed[$i] = true;
                    if (count($selected) < $budget) {
                        $selected[$i] = $i + 1;
                    }

                    continue;
                }
                if ($length >= 3 && ($length > 96 || substr_count(trim($nativePageText), "\n") > 2)) {
                    continue;
                }
                $raster = $this->pageRaster($pdf, $i + 1, $directory, $execution, $deadline, checkBody: $length > 0);
                if ($length > 0) {
                    // Одной подписи достаточно только после проверки растра на пропущенную таблицу.
                    if ($raster !== null && ! $raster->hasBodyInk) {
                        continue;
                    }
                    $mixed[$i] = true;
                }
                $proof = $raster?->blankProof;
                if ($proof !== null) {
                    $blanks[$i] = $proof;
                } elseif (count($selected) < $budget) {
                    $selected[$i] = $i + 1;
                }
            }

            $all = $native;
            $ocrFailed = [];
            $rotationEvidence = [];
            if ($selected !== []) {
                $ocrInput = $pdf;
                $corrections = [];
                if ($this->policy->tesseractTimeout > 0 && ! $warning && array_diff_key($selected, $mixed) !== []) {
                    $rotations = $reader->rotations($pdf, $range->length());
                    foreach (array_diff_key($selected, $mixed) as $i => $number) {
                        $angle = $rotations[$number] ?? 0;
                        if ($angle === 0) {
                            continue;
                        }
                        $delta = (new PdfScanRotation($this->process, $this->policy))->correction($pdf, $number, $directory, $execution, $deadline);
                        $rotationEvidence[$i] = 'pdf_rotation:'.$angle.':correction:'.($delta ?? 'unknown');
                        if ($delta !== null && $delta !== 0) {
                            $corrections[] = '--rotate=+'.$delta.':'.$number;
                        }
                    }
                }
                if ($corrections !== []) {
                    $this->run([$this->toolBin('qpdf_bin', 'qpdf'), $pdf, ...$corrections, $upright], $directory, $execution, $deadline);
                    $ocrInput = $upright;
                }
                $recognized = $reader->readOcr($ocr, $range->length(), fn (): string => $this->run([$this->toolBin('ocrmypdf_bin', 'ocrmypdf'), '--force-ocr', '--rotate-pages', '--pages', implode(',', $selected),
                    '--jobs', '1', '--max-image-mpixels', '250', '--output-type', 'pdf', '--language', $this->policy->languages,
                    '--tesseract-timeout', (string) $this->policy->tesseractTimeout, '--sidecar', $sidecar, $ocrInput, $ocr], $directory, $execution, $deadline));
                if ($recognized === null) {
                    $ocrFailed = $selected;
                } else {
                    $all = $recognized;
                }
            }

            if ($this->policy->paddleBundle !== null && $ocrFailed === []) {
                $retry = [];
                foreach ($selected as $i => $number) {
                    $nativeText = $native[$i] ?? throw new \LogicException("Missing native page text at index {$i}.");
                    $allText = $all[$i] ?? throw new \LogicException("Missing OCR page text at index {$i}.");
                    if (isset($mixed[$i]) ? ! PdfPageTextReader::preservesLayer($nativeText, $allText) : $this->nonWhitespaceLength($allText) < 3) {
                        $retry[] = $number;
                    }
                }
                if ($retry !== []) {
                    try {
                        $this->run([$this->toolBin('qpdf_bin', 'qpdf'), '--empty', '--pages', $pdf, implode(',', $retry), '--', $subset], $directory, $execution, $deadline);
                        $layout = (new PaddleOcrFallback($this->process, $this->policy))->recognize($subset, $retry, $directory, $execution, $deadline);
                    } catch (ToolFailed $failure) {
                        PdfPageTextReader::assertRecoverableOcrFailure($failure);
                        $layout = [];
                        foreach ($retry as $number) {
                            $ocrFailed[$number - 1] = $number;
                        }
                    }
                    foreach ($layout as $number => $body) {
                        $i = $number - 1;
                        $currentAll = $all[$i] ?? throw new \LogicException("Missing OCR page text at index {$i}.");
                        if (isset($mixed[$i]) ? PdfPageTextReader::preservesLayer($native[$i] ?? throw new \LogicException("Missing native page text at index {$i}."), $body)
                        : $this->nonWhitespaceLength($body) > $this->nonWhitespaceLength($currentAll)) {
                            $all[$i] = $body;
                        }
                    }
                }
            }

            $pages = [];
            $texts = [];
            $sources = [];
            $text = '';
            foreach ($all as $i => $pageText) {
                $page = $range->start + $i + 1;
                $nativeText = $native[$i] ?? throw new \LogicException("Missing native page text at index {$i}.");
                $nativeNonWs = $this->nonWhitespaceLength($nativeText);
                $ocrNonWs = $this->nonWhitespaceLength($pageText);
                $evidence = $rotationEvidence[$i] ?? null;

                if ($nativeNonWs > 0 && ! isset($mixed[$i])) {
                    $status = PageTextStatus::NativeText;
                    $chosenText = $nativeText;
                } elseif (isset($blanks[$i])) {
                    $status = PageTextStatus::ProvedBlank;
                    $evidence = $blanks[$i];
                    $chosenText = '';
                } elseif (! isset($selected[$i])) {
                    $status = PageTextStatus::NotAttempted;
                    $chosenText = $nativeText;
                } elseif (isset($ocrFailed[$i])) {
                    $status = PageTextStatus::Unrecognized;
                    $evidence = 'ocr_failed';
                    $chosenText = $nativeText;
                } else {
                    $merged = isset($mixed[$i]) ? PdfPageTextReader::mixedText($nativeText, $pageText) : ($ocrNonWs >= 3 ? $pageText : null);
                    $status = $merged === null ? PageTextStatus::Unrecognized : PageTextStatus::OcrText;
                    $chosenText = $merged ?? (isset($mixed[$i]) ? $nativeText : $pageText);
                }

                $pages[] = $warning ? new PreparePage($page, PageTextStatus::Unrecognized, 'qpdf_warning')
                    : new PreparePage($page, $status, $evidence);
                $texts[] = $chosenText;
                $sources[] = match ($status) {
                    PageTextStatus::OcrText => isset($mixed[$i]) ? 'mixed' : 'ocr',
                    PageTextStatus::ProvedBlank => 'blank',
                    PageTextStatus::Unrecognized => $chosenText !== $nativeText ? 'ocr' : 'native',
                    default => 'native',
                };
                $text .= '[page:'.$page."]\n".$chosenText."\n";
            }

            $geometry = $reader->layerGeometry($pdf, $ocr, $texts, $sources, $range->start);

            return new PdfBatchText($text, $pages, max(.001, (Monotonic::nanoseconds() - $started) / 1e9), $geometry);
        } catch (ToolCleanupUnconfirmed $exception) {
            $cleanupConfirmed = false;

            throw $exception;
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($directory)) {
                foreach ([$pdf, $ocr, $sidecar, $subset, $upright] as $tempFile) {
                    if (is_file($tempFile) || is_link($tempFile)) {
                        @unlink($tempFile);
                    }
                }
            }
        }
    }

    private function toolBin(string $key, string $default): string
    {
        return TypedConfig::nonEmptyString("ai.tools.{$key}", $default);
    }

    /** @return list<string> */
    private function extractMajorVersions(string $versionString): array
    {
        if (preg_match_all('/(?<![0-9.])(\d+)\.\d+/', $versionString, $matches) === false) {
            return [];
        }

        return $matches[1];
    }

    private function nonWhitespaceLength(string $text): int
    {
        return mb_strlen((string) preg_replace('/\s+/u', '', $text), 'UTF-8');
    }

    public function probeBlankPage(string $batchPdf, int $batchPageNumber, string $dir, ?ExecutionContext $ctx, float $deadline): ?string
    {
        return $this->pageRaster($batchPdf, $batchPageNumber, $dir, $ctx, $deadline)?->blankProof;
    }

    private function pageRaster(string $batchPdf, int $batchPageNumber, string $dir, ?ExecutionContext $ctx, float $deadline, bool $checkBody = false): ?PdfPageRaster
    {
        $batchPdf = $this->process->inputPath($batchPdf);
        $prefix = $dir.'/blank-'.bin2hex(random_bytes(4)).'-p'.$batchPageNumber;
        $pgmPath = $prefix.'.pgm';
        $cleanupConfirmed = true;

        try {
            $this->run([
                $this->toolBin('pdftoppm_bin', 'pdftoppm'), '-gray', '-r', '72',
                '-f', (string) $batchPageNumber,
                '-l', (string) $batchPageNumber,
                '-singlefile',
                $batchPdf,
                $prefix,
            ], $dir, $ctx, $deadline, inputPath: $batchPdf);

            if (! is_file($pgmPath) || is_link($pgmPath)) {
                return null;
            }

            $stream = @fopen($pgmPath, 'rb');
            if ($stream === false) {
                return null;
            }
            try {
                return PdfPageRaster::inspect($stream, $checkBody, static function () use ($ctx, $deadline): void {
                    $ctx?->tick();
                    if (Monotonic::seconds() >= $deadline) {
                        throw new ToolFailed('page_timeout', reason: 'page_timeout');
                    }
                });
            } finally {
                fclose($stream);
            }
        } catch (ToolCleanupUnconfirmed $exception) {
            $cleanupConfirmed = false;

            throw $exception;
        } catch (ToolFailed $failure) {
            // Отказ самого рендера оставляет страницу для OCR. Лимиты и дедлайн обрабатывает стратегия.
            if ($failure->reason !== null || in_array($failure->exitCode, [-9, 137], true)) {
                throw $failure;
            }

            return null;
        } finally {
            if ($cleanupConfirmed && ! PrepareWorkspace::directoryHasActiveTools($dir) && (is_file($pgmPath) || is_link($pgmPath))) {
                @unlink($pgmPath);
            }
        }
    }

    /** @param non-empty-list<string> $command */
    private function run(array $command, string $dir, ?ExecutionContext $ctx, float $deadline, ?string $inputPath = null): string
    {
        return $this->process->run(
            $command,
            $dir,
            $ctx,
            $deadline,
            $this->policy->tmpBytes,
            maxOutputBytes: PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy),
            inputPath: $inputPath,
        );
    }
}
