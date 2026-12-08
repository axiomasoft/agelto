<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Ai\PipelineDeadlineExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use RuntimeException;

/**
 * Резка первых N страниц PDF через `qpdf` CLI (`docs/dev/ai/estimate-extraction.md`
 * §4в) — НЕ `setasign/fpdi`: бесплатная версия не читает PDF ≥1.5 с compressed cross-reference/
 * object streams (массовый формат вывода Гранд-Сметы/принтеров ЕИС/MS Office), `qpdf` их
 * нативно поддерживает. Документ с числом страниц ≤ N возвращается КАК ЕСТЬ, без реза
 * — вызывающий код отличает срез от оригинала по совпадению путей
 * и не удаляет оригинал в `finally`.
 */
final readonly class PdfPageSlicer
{
    public function __construct(private ?BoundedToolProcess $tools = null) {}

    /**
     * Первые `$pages` страниц `$inputPath` во временный файл; документ короче/равен `$pages` —
     * возвращает `$inputPath` без изменений. Бросает `RuntimeException` с сырым stderr `qpdf`
     * на нечитаемом/зашифрованном PDF — классификация unreadable_format/password_protected
     * — ответственность вызывающего кода (`ScreeningProcessor`), не этого класса.
     */
    public function slice(string $inputPath, int $pages, ?float $deadlineAt = null, ?ExecutionContext $execution = null): string
    {
        $totalPages = $this->pageCount(path: $inputPath, deadlineAt: $deadlineAt, execution: $execution);

        if ($totalPages <= $pages) {
            return $inputPath;
        }

        $outputPath = PipelineTemporaryFile::create(prefix: 'screening_slice_', extension: 'pdf');

        try {
            $tools = $this->tools();
            $source = $tools->inputPath($inputPath);
            $deadline = Monotonic::seconds() + $this->timeout(deadlineAt: $deadlineAt, execution: $execution);
            $tools->inWorkspace(prefix: 'pdf_slice_', operation: function (string $directory) use ($tools, $source, $pages, $outputPath, $deadline, $execution): void {
                $stagedOutput = $directory.'/slice.pdf';
                $tools->run(
                    command: ['qpdf', '--', $source, '--pages', '.', "1-{$pages}", '--', $stagedOutput],
                    directory: $directory,
                    execution: $execution,
                    deadline: $deadline,
                    inputPath: $source,
                    reportStderr: true,
                );
                $tools->copyOutput(source: $stagedOutput, target: $outputPath);
            });

            return $outputPath;
        } catch (ToolCleanupUnconfirmed|PipelineDeadlineExceeded $e) {
            @unlink($outputPath);

            throw $e;
        } catch (ToolFailed|ToolUnavailable $e) {
            @unlink($outputPath);

            throw new RuntimeException("qpdf: не удалось вырезать первые {$pages} стр.: ".$e->getMessage(), previous: $e);
        } catch (\Throwable $e) {
            @unlink($outputPath);

            throw $e;
        }
    }

    /**
     * Число страниц документа (`qpdf --show-npages`) — preflight скрининга (нужно N страниц ли
     * резать) и общий preflight транспортных лимитов.
     */
    public function pageCount(string $path, ?float $deadlineAt = null, ?ExecutionContext $execution = null): int
    {
        try {
            $execution?->tick();
            $tools = $this->tools();
            $source = $tools->inputPath($path);
            $deadline = Monotonic::seconds() + $this->timeout(deadlineAt: $deadlineAt, execution: $execution);
            $output = $tools->inWorkspace(
                prefix: 'pdf_npages_',
                operation: fn (string $directory): string => $tools->run(
                    command: ['qpdf', '--show-npages', '--', $source],
                    directory: $directory,
                    execution: $execution,
                    deadline: $deadline,
                    inputPath: $source,
                    reportStderr: true,
                ),
            );

            return (int) trim($output);
        } catch (ToolCleanupUnconfirmed|PipelineDeadlineExceeded $e) {
            throw $e;
        } catch (ToolFailed|ToolUnavailable $e) {
            throw new RuntimeException('qpdf: не удалось прочитать документ: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * Произвольный диапазон страниц `[$pageStart, $pageEnd]` (1-based, включительно) `$inputPath`
     * во ВСЕГДА НОВЫЙ временный файл (оконный путь §4.2 — в отличие от `slice`, здесь нет
     * короткого пути «документ короче диапазона» — вызывающий код, `WindowedChunkSource`, сам
     * отвечает за удаление среза сразу после использования, `finally`). Страницы среза
     * нумеруются заново с 1 — глобальную нумерацию исходного документа несёт вызывающий код
     * через offset-инструкцию в промте, не этот метод.
     */
    public function sliceRange(string $inputPath, int $pageStart, int $pageEnd, ?float $deadlineAt = null, ?ExecutionContext $execution = null): string
    {
        $outputPath = PipelineTemporaryFile::create(prefix: 'extraction_window_', extension: 'pdf');

        try {
            $execution?->tick();
            $tools = $this->tools();
            $source = $tools->inputPath($inputPath);
            $deadline = Monotonic::seconds() + $this->timeout(deadlineAt: $deadlineAt, execution: $execution);
            $tools->inWorkspace(prefix: 'pdf_range_', operation: function (string $directory) use ($tools, $source, $pageStart, $pageEnd, $outputPath, $deadline, $execution): void {
                $stagedOutput = $directory.'/slice.pdf';
                $tools->run(
                    command: ['qpdf', '--', $source, '--pages', '.', "{$pageStart}-{$pageEnd}", '--', $stagedOutput],
                    directory: $directory,
                    execution: $execution,
                    deadline: $deadline,
                    inputPath: $source,
                    reportStderr: true,
                );
                $tools->copyOutput(source: $stagedOutput, target: $outputPath);
            });

            return $outputPath;
        } catch (ToolCleanupUnconfirmed|PipelineDeadlineExceeded $e) {
            @unlink($outputPath);

            throw $e;
        } catch (ToolFailed|ToolUnavailable $e) {
            @unlink($outputPath);

            throw new RuntimeException("qpdf: не удалось вырезать страницы {$pageStart}-{$pageEnd}: ".$e->getMessage(), previous: $e);
        } catch (\Throwable $e) {
            @unlink($outputPath);

            throw $e;
        }
    }

    /**
     * Детерминированное планирование разбиения большого PDF (>120 стр.) на ограниченные
     * пересекающиеся/стыкованные чанки (1-based inclusive). Каждая целевая страница покрывается
     * ровно один раз (`target_start..target_end`), а `slice_start..slice_end` включает до
     * `$overlapPages` ведущих read-only страниц контекста при общем размере среза `<= $maxPagesPerChunk`.
     *
     * @param  list<array{page_start: int, page_end: int, estimate_ordinal?: int}>|null  $segmentRanges
     * @return list<array{chunk_index: int, target_start: int, target_end: int, slice_start: int, slice_end: int, context_lead_pages: int, estimate_ordinal?: int}>
     */
    public function planPageChunks(
        int $totalPages,
        int $maxPagesPerChunk = 120,
        int $overlapPages = 1,
        ?array $segmentRanges = null,
    ): array {
        if ($totalPages < 1) {
            throw new \InvalidArgumentException('Total PDF pages must be >= 1.');
        }
        if ($maxPagesPerChunk < 2 || $overlapPages < 0 || $overlapPages >= $maxPagesPerChunk) {
            throw new \InvalidArgumentException('Invalid large-PDF chunk bounds.');
        }

        $segments = $segmentRanges ?? [['page_start' => 1, 'page_end' => $totalPages]];
        if ($segments === []) {
            throw new \InvalidArgumentException('Segment ranges cannot be empty.');
        }

        $chunks = [];
        $chunkIndex = 0;
        foreach ($segments as $segment) {
            $segStart = $segment['page_start'];
            $segEnd = $segment['page_end'];
            $estimateOrdinal = $segment['estimate_ordinal'] ?? null;
            if ($segStart < 1 || $segEnd < $segStart || $segEnd > $totalPages) {
                throw new \InvalidArgumentException("Invalid PDF segment range [{$segStart}, {$segEnd}] for {$totalPages} pages.");
            }

            for ($targetStart = $segStart; $targetStart <= $segEnd;) {
                $contextLead = $targetStart > $segStart ? min($overlapPages, $targetStart - $segStart) : 0;
                $maxTargetSpan = $maxPagesPerChunk - $contextLead;
                $targetEnd = min($segEnd, $targetStart + $maxTargetSpan - 1);
                $sliceStart = $targetStart - $contextLead;

                $chunk = [
                    'chunk_index' => $chunkIndex++,
                    'target_start' => $targetStart,
                    'target_end' => $targetEnd,
                    'slice_start' => $sliceStart,
                    'slice_end' => $targetEnd,
                    'context_lead_pages' => $contextLead,
                ];
                if (is_int($estimateOrdinal) && $estimateOrdinal >= 1) {
                    $chunk['estimate_ordinal'] = $estimateOrdinal;
                }
                $chunks[] = $chunk;

                $targetStart = $targetEnd + 1;
            }
        }

        return $chunks;
    }

    /**
     * Физическая нарезка PDF >120 стр. (или многосметного тома по сегментам) через ограниченный `qpdf`.
     * Если документ укладывается в `$maxPagesPerChunk` и `$segmentRanges === null`, возвращает единственный
     * дескриптор, указывающий на `$inputPath` без создания копии (вызывающий код удаляет только `path !== $inputPath`).
     *
     * @param  list<array{page_start: int, page_end: int}>|null  $segmentRanges
     * @return list<array{chunk_index: int, path: string, target_start: int, target_end: int, slice_start: int, slice_end: int, context_lead_pages: int}>
     */
    public function splitLargePdf(
        string $inputPath,
        int $maxPagesPerChunk = 120,
        int $overlapPages = 1,
        ?array $segmentRanges = null,
        ?float $deadlineAt = null,
        ?ExecutionContext $execution = null,
    ): array {
        $totalPages = $this->pageCount(path: $inputPath, deadlineAt: $deadlineAt, execution: $execution);
        $planned = $this->planPageChunks($totalPages, $maxPagesPerChunk, $overlapPages, $segmentRanges);

        if (count($planned) === 1 && $planned[0]['slice_start'] === 1 && $planned[0]['slice_end'] === $totalPages) {
            return [[
                ...$planned[0],
                'path' => $inputPath,
            ]];
        }

        $createdPaths = [];
        $result = [];

        try {
            foreach ($planned as $chunk) {
                $path = $this->sliceRange($inputPath, $chunk['slice_start'], $chunk['slice_end'], $deadlineAt, $execution);
                $createdPaths[] = $path;
                $result[] = [
                    ...$chunk,
                    'path' => $path,
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            foreach ($createdPaths as $path) {
                @unlink($path);
            }

            throw $e;
        }
    }

    private function tools(): BoundedToolProcess
    {
        return $this->tools ?? new BoundedToolProcess;
    }

    private function timeout(?float $deadlineAt, ?ExecutionContext $execution = null): int
    {
        $configured = config('documents.format_tools.pdf_slice_seconds', 60);

        if (! is_int($configured) || $configured < 1) {
            throw new RuntimeException('Screening PDF timeout must be a positive integer.');
        }

        $effectiveDeadline = $deadlineAt;
        if ($execution !== null) {
            $executionDeadline = microtime(true) + max(0.0, $execution->remainingSlice()->milliseconds / 1000.0);
            $effectiveDeadline = $effectiveDeadline === null ? $executionDeadline : min($effectiveDeadline, $executionDeadline);
        }

        if ($effectiveDeadline === null) {
            return $configured;
        }

        $remaining = (int) floor($effectiveDeadline - microtime(true));

        if ($remaining < 1) {
            throw new PipelineDeadlineExceeded('Screening PDF deadline is exhausted.');
        }

        return min($configured, $remaining);
    }
}
