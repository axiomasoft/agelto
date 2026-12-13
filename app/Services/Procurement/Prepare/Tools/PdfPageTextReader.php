<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Support\Config\TypedConfig;

/** Извлечение текста с сохранением границ страниц и бюджета одного PDF. */
final readonly class PdfPageTextReader
{
    private int $maxOutputBytes;

    public function __construct(
        private BoundedToolProcess $process,
        private PreparePolicy $policy,
        private string $directory,
        private ?ExecutionContext $execution,
        private float $deadline,
    ) {
        $this->maxOutputBytes = PreparedArtifactPublisher::resolveArtifactMaxBytes($policy);
    }

    public function pageCount(string $pdf): int
    {
        $pdf = $this->process->inputPath($pdf);
        $bin = TypedConfig::nonEmptyString('ai.tools.pdfinfo_bin', 'pdfinfo');
        $info = $this->run([$bin, $pdf], $pdf, $this->maxOutputBytes);
        if (preg_match('/^Pages:\s+(\d+)$/m', $info, $match) !== 1 || (int) $match[1] < 1) {
            throw new ToolFailed('invalid_pdf_page_count');
        }

        return (int) $match[1];
    }

    /** @return non-empty-list<string> */
    public function read(string $pdf, int $count): array
    {
        // Верхняя граница исходного документа в PrepareOcrCheckpoint.
        if ($count < 1 || $count > 100_000) {
            throw new ToolFailed('page_mapping_mismatch');
        }

        $pdf = $this->process->inputPath($pdf);
        $bin = TypedConfig::nonEmptyString('ai.tools.pdftotext_bin', 'pdftotext');
        $remaining = $this->maxOutputBytes;
        $output = $this->run([$bin, '-layout', '-enc', 'UTF-8', $pdf, '-'], $pdf, $remaining);
        // Достаточно места для завершающего разделителя и одного лишнего фрагмента.
        $pages = explode("\f", $output, $count + 2);
        if (end($pages) === '') {
            array_pop($pages);
        }
        if (count($pages) === $count) {
            return $pages;
        }

        // При лишних разделителях повторная выгрузка по страницам сохраняет общий лимит партии.
        unset($pages, $output);
        $perPage = [];
        for ($p = 1; $p <= $count; $p++) {
            if ($remaining <= 0) {
                throw new ToolFailed('tool_output_limit', reason: 'tool_output_limit');
            }
            $page = $this->run(
                [$bin, '-layout', '-enc', 'UTF-8', '-f', (string) $p, '-l', (string) $p, $pdf, '-'],
                $pdf,
                $remaining,
            );
            $remaining -= strlen($page);
            $perPage[] = str_replace("\f", '', $page);
        }

        return $perPage;
    }

    /** @param non-empty-list<string> $command */
    private function run(array $command, string $inputPath, int $maxOutputBytes): string
    {
        return $this->process->run(
            $command,
            $this->directory,
            $this->execution,
            $this->deadline,
            $this->policy->tmpBytes,
            inputPath: $inputPath,
            maxOutputBytes: $maxOutputBytes,
        );
    }
}
