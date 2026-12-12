<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Support\Config\TypedConfig;
use App\Support\Time\Monotonic;

/** Page-preserving output PDF extraction, never sidecar-only text. Original bytes stay immutable. */
final readonly class PageBatchOcr implements PdfPreparationTools
{
    public function __construct(private BoundedToolProcess $process, private PreparePolicy $policy) {}

    public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
    {
        $info = $this->run([$this->toolBin('pdfinfo_bin', 'pdfinfo'), $source], $directory, $execution, $deadline, inputPath: $source);
        if (preg_match('/^Pages:\s+(\d+)$/m', $info, $m) !== 1 || (int) $m[1] < 1) {
            throw new ToolFailed('invalid_pdf_page_count');
        }
        // Recipe carries tool major identities; patch security upgrades must not break sealed recipes.
        $versions = [];
        $versionCommands = [
            [$this->toolBin('qpdf_bin', 'qpdf'), '--version'],
            [$this->toolBin('ocrmypdf_bin', 'ocrmypdf'), '--version'],
            [$this->toolBin('tesseract_bin', 'tesseract'), '--version'],
            [$this->toolBin('pdftotext_bin', 'pdftotext'), '-v'],
            [$this->toolBin('pdfinfo_bin', 'pdfinfo'), '-v'],
        ];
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

        return (int) $m[1];
    }

    public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
    {
        $started = Monotonic::nanoseconds();
        $prefix = $directory.'/batch-'.bin2hex(random_bytes(6));
        $pdf = $prefix.'.pdf';
        $ocr = $prefix.'-ocr.pdf';
        $this->run([$this->toolBin('qpdf_bin', 'qpdf'), $source, '--pages', '.', ($range->start + 1).'-'.$range->end, '--', $pdf], $directory, $execution, $deadline, inputPath: $source);
        $native = $this->text($pdf, $range->length(), $directory, $execution, $deadline);

        $selected = [];
        $blanks = [];
        $mixed = [];
        $budget = min($range->ocrBudget, $this->policy->maxPages);
        foreach ($native as $i => $nativePageText) {
            $length = $this->nonWhitespaceLength($nativePageText);
            if ($length >= 3 && ($length > 96 || substr_count(trim($nativePageText), "\n") > 2)) {
                continue;
            }
            $raster = $this->pageRaster($pdf, $i + 1, $directory, $execution, $deadline);
            if ($length >= 3) {
                // A short native caption is legitimate unless the rendered body has several
                // distinct horizontal bands of ink which the text layer cannot account for.
                if ($raster === null || ! $this->hasBodyInk($raster)) {
                    continue;
                }
                $mixed[$i] = true;
            }
            $proof = $length < 3 && $raster !== null ? $this->analyzePgmBlank($raster) : null;
            if ($proof !== null) {
                $blanks[$i] = $proof;
            } elseif (count($selected) < $budget) {
                $selected[$i] = $i + 1;
            }
        }

        $all = $native;
        if ($selected !== []) {
            $this->run([$this->toolBin('ocrmypdf_bin', 'ocrmypdf'), '--force-ocr', '--pages', implode(',', $selected),
                '--jobs', '1', '--max-image-mpixels', '250', '--output-type', 'pdf', '--language', $this->policy->languages,
                '--tesseract-timeout', (string) $this->policy->tesseractTimeout, '--sidecar', $prefix.'.sidecar', $pdf, $ocr], $directory, $execution, $deadline);
            $all = $this->text($ocr, $range->length(), $directory, $execution, $deadline);
        }

        if ($this->policy->paddleBundle !== null) {
            $retry = [];
            foreach ($selected as $i => $number) {
                $minimum = isset($mixed[$i]) ? $this->nonWhitespaceLength($native[$i]) + 3 : 3;
                if ($this->nonWhitespaceLength($all[$i]) < $minimum) {
                    $retry[] = $number;
                }
            }
            if ($retry !== []) {
                $subset = $prefix.'-layout.pdf';
                $this->run([$this->toolBin('qpdf_bin', 'qpdf'), '--empty', '--pages', $pdf, implode(',', $retry), '--', $subset], $directory, $execution, $deadline);
                $layout = (new PaddleOcrFallback($this->process, $this->policy))->recognize($subset, $retry, $directory, $execution, $deadline);
                foreach ($layout as $number => $body) {
                    $i = $number - 1;
                    if ($this->nonWhitespaceLength($body) > $this->nonWhitespaceLength($all[$i])) {
                        $all[$i] = $body;
                    }
                }
            }
        }

        $pages = [];
        $text = '';
        foreach ($all as $i => $pageText) {
            $page = $range->start + $i + 1;
            $nativeNonWs = $this->nonWhitespaceLength($native[$i]);
            $ocrNonWs = $this->nonWhitespaceLength($pageText);
            $evidence = null;

            if ($nativeNonWs >= 3 && ! isset($mixed[$i])) {
                $status = PageTextStatus::NativeText;
                $chosenText = $native[$i];
            } elseif (isset($blanks[$i])) {
                $status = PageTextStatus::ProvedBlank;
                $evidence = $blanks[$i];
                $chosenText = '';
            } elseif (! isset($selected[$i])) {
                $status = PageTextStatus::NotAttempted;
                $chosenText = $native[$i];
            } else {
                $minimum = isset($mixed[$i]) ? $nativeNonWs + 3 : 3;
                $status = $ocrNonWs >= $minimum ? PageTextStatus::OcrText : PageTextStatus::Unrecognized;
                $chosenText = $pageText;
            }

            $pages[] = new PreparePage($page, $status, $evidence);
            $text .= '[page:'.$page."]\n".$chosenText."\n";
        }

        return new PdfBatchText($text, $pages, max(.001, (Monotonic::nanoseconds() - $started) / 1e9));
    }

    /** @return non-empty-list<string> */
    private function text(string $pdf, int $count, string $dir, ?ExecutionContext $ctx, float $deadline): array
    {
        $pdftotext = $this->toolBin('pdftotext_bin', 'pdftotext');
        $output = $this->run([$pdftotext, '-layout', '-enc', 'UTF-8', $pdf, '-'], $dir, $ctx, $deadline);
        $pages = explode("\f", $output);
        if (end($pages) === '') {
            array_pop($pages);
        }
        if (count($pages) === $count && $pages !== []) {
            return $pages;
        }

        // Literal form-feed characters inside PDF text can split page counts; fall back per page.
        if ($count < 1) {
            throw new ToolFailed('page_mapping_mismatch');
        }

        $perPage = [];
        for ($p = 1; $p <= $count; $p++) {
            $pageOut = $this->run([$pdftotext, '-layout', '-enc', 'UTF-8', '-f', (string) $p, '-l', (string) $p, $pdf, '-'], $dir, $ctx, $deadline);
            $perPage[] = str_replace("\f", '', $pageOut);
        }

        return $perPage;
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
        $raster = $this->pageRaster($batchPdf, $batchPageNumber, $dir, $ctx, $deadline);

        return $raster === null ? null : $this->analyzePgmBlank($raster);
    }

    private function pageRaster(string $batchPdf, int $batchPageNumber, string $dir, ?ExecutionContext $ctx, float $deadline): ?string
    {
        $prefix = $dir.'/blank-'.bin2hex(random_bytes(4)).'-p'.$batchPageNumber;
        $pgmPath = $prefix.'.pgm';

        try {
            $this->run([
                $this->toolBin('pdftoppm_bin', 'pdftoppm'), '-gray', '-r', '72',
                '-f', (string) $batchPageNumber,
                '-l', (string) $batchPageNumber,
                '-singlefile',
                $batchPdf,
                $prefix,
            ], $dir, $ctx, $deadline);

            if (! is_file($pgmPath)) {
                return null;
            }

            $raw = @file_get_contents($pgmPath);
            if (! is_string($raw) || $raw === '') {
                return null;
            }

            return $raw;
        } catch (ToolFailed) {
            return null;
        } finally {
            if (is_file($pgmPath)) {
                @unlink($pgmPath);
            }
        }
    }

    /** @return array{int, int, string}|null */
    private function rasterPixels(string $raw): ?array
    {
        $offset = 0;
        $tokens = [];
        $len = strlen($raw);

        while (count($tokens) < 4 && $offset < $len) {
            while ($offset < $len && ctype_space($raw[$offset])) {
                $offset++;
            }
            if ($offset < $len && $raw[$offset] === '#') {
                $nl = strpos($raw, "\n", $offset);
                $offset = $nl === false ? $len : $nl + 1;

                continue;
            }
            $start = $offset;
            while ($offset < $len && ! ctype_space($raw[$offset])) {
                $offset++;
            }
            if ($offset > $start) {
                $tokens[] = substr($raw, $start, $offset - $start);
            }
        }

        if (count($tokens) !== 4 || $tokens[0] !== 'P5') {
            return null;
        }

        $width = (int) $tokens[1];
        $height = (int) $tokens[2];
        $maxVal = (int) $tokens[3];
        if ($width < 1 || $height < 1 || $maxVal < 1 || $maxVal > 255 || $offset >= $len) {
            return null;
        }

        // Exactly one whitespace byte separates maxval from raw P5 pixel bytes.
        $pixels = substr($raw, $offset + 1);
        $expectedBytes = $width * $height;
        if (strlen($pixels) !== $expectedBytes) {
            return null;
        }

        return [$width, $height, $pixels];
    }

    private function hasBodyInk(string $raw): bool
    {
        $raster = $this->rasterPixels($raw);
        if ($raster === null) {
            return false;
        }
        [$width, $height, $pixels] = $raster;
        if ($width < 100 || $height < 100) {
            return false;
        }
        $margin = intdiv($width, 12);
        // A single logo, signature or rule must not qualify as a whole page of text.
        $bands = array_filter(range(2, 7), fn (int $band): bool => $this->bandHasInk($pixels, $width, $height, $margin, $band));

        return count($bands) >= 4;
    }

    private function bandHasInk(string $pixels, int $width, int $height, int $margin, int $band): bool
    {
        $lines = 0;
        $end = intdiv(($band + 1) * $height, 10);
        for ($y = intdiv($band * $height, 10); $y < $end; $y++) {
            $ink = 0;
            for ($x = $margin; $x < $width - $margin; $x++) {
                if (ord($pixels[$y * $width + $x]) < 160) {
                    $ink++;
                }
            }
            if ($ink >= $width * 0.02 && $ink <= $width * 0.6 && ++$lines >= 3) {
                return true;
            }
        }

        return false;
    }

    private function analyzePgmBlank(string $raw): ?string
    {
        $raster = $this->rasterPixels($raw);
        if ($raster === null) {
            return null;
        }
        [, , $pixels] = $raster;
        $count = strlen($pixels);

        $sum = 0;
        for ($i = 0; $i < $count; $i++) {
            $sum += ord($pixels[$i]);
        }
        $mean = $sum / $count;

        $sqDiff = 0.0;
        $inkPixels = 0;
        for ($i = 0; $i < $count; $i++) {
            $px = ord($pixels[$i]);
            $diff = $px - $mean;
            $sqDiff += $diff * $diff;
            if (abs($diff) > 25.0) {
                $inkPixels++;
            }
        }

        $stddev = sqrt($sqDiff / $count);
        $inkRatio = $inkPixels / $count;

        if ($mean >= 240.0 && $stddev <= 2.0 && $inkRatio <= 0.0005) {
            return sprintf('raster_blank:mean=%.1f;stddev=%.3f;ink_ratio=%.5f', $mean, $stddev, $inkRatio);
        }

        return null;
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
