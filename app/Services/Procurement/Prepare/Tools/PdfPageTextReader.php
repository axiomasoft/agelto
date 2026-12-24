<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Support\Config\TypedConfig;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use App\Support\Time\Monotonic;
use Closure;
use Generator;

/**
 * Извлечение текста с сохранением границ страниц и бюджета одного PDF.
 *
 * @phpstan-import-type PageGeometry from PdfPageGeometry
 */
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

    /** @return array<int,true> One bounded inventory per batch, including images inside forms. */
    public function imagePages(string $pdf, int $count): array
    {
        $raw = $this->run([TypedConfig::nonEmptyString('ai.tools.pdfimages_bin', 'pdfimages'), '-list', $pdf],
            $pdf, $this->maxOutputBytes);
        $lines = explode("\n", trim($raw));
        if (! preg_match('/^page\s+num\s+type\s+width\s+height\b/', $lines[0]) || ! preg_match('/^-+$/', trim($lines[1] ?? ''))) {
            throw new ToolFailed('invalid_pdf_image_inventory');
        }
        $pages = [];
        foreach (array_slice($lines, 2) as $line) {
            if (! preg_match('/^\s*(\d+)\s+\d+\s+\S+\s+\d+\s+\d+\s/', $line, $match)
                || (int) $match[1] < 1 || (int) $match[1] > $count) {
                throw new ToolFailed('invalid_pdf_image_inventory');
            }
            $pages[(int) $match[1]] = true;
        }

        return $pages;
    }

    public static function preservesLayer(string $native, string $ocr): bool
    {
        return self::mixedText($native, $ocr) !== null;
    }

    /**
     * OCR may insert one or more tables between native lines. Keep the exact
     * native line (including column spacing), and reject changed or missing
     * lines instead of accepting a numeric prefix or joining different digits.
     */
    public static function mixedText(string $native, string $ocr): ?string
    {
        if (trim($native) === '') {
            return mb_strlen((string) preg_replace('/\s+/u', '', $ocr)) >= 3 ? $ocr : null;
        }
        if (substr_count($native, "\n") > 100000 || substr_count($ocr, "\n") > 100000) {
            return null;
        }
        $keys = [];
        $original = [];
        foreach (explode("\n", $native) as $line) {
            $key = preg_replace('/\h+/u', ' ', trim($line));
            if ($key !== null && $key !== '') {
                $keys[] = $key;
                $original[] = $line;
            }
        }
        $seen = 0;
        $extra = 0;
        $lines = explode("\n", $ocr);
        $index = array_flip($keys);
        foreach ($lines as $i => $line) {
            $key = preg_replace('/\h+/u', ' ', trim($line));
            if ($key === null) {
                return null;
            }
            if (($keys[$seen] ?? null) === $key) {
                $lines[$i] = $original[$seen] ?? throw new \LogicException("Missing native line at index {$seen}.");
                $seen++;
            } elseif (isset($index[$key])) {
                return null;
            } else {
                $extra += mb_strlen(str_replace(' ', '', $key));
            }
        }

        return $extra >= 3 && $seen === count($keys) ? implode("\n", $lines) : null;
    }

    /** @return array<int,int> */
    public function rotations(string $pdf, int $count): array
    {
        $pdf = $this->process->inputPath($pdf);
        $info = $this->run([TypedConfig::nonEmptyString('ai.tools.pdfinfo_bin', 'pdfinfo'), '-f', '1', '-l', (string) $count, $pdf],
            $pdf, $this->maxOutputBytes);
        $rotations = [];
        preg_match_all('/^Page\s+(\d+)\s+rot:\s+(0|90|180|270)\s*$/m', $info, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $rotations[(int) $match[1]] = (int) $match[2];
        }

        return $rotations;
    }

    /**
     * Не используем падение конвертера или пустой выход как доказательство
     * пустоты. Ошибки среды, лимиты и прерывания остаются у диспетчера.
     *
     * @param  Closure():string  $convert
     * @return non-empty-list<string>|null
     */
    public function readOcr(string $output, int $count, Closure $convert): ?array
    {
        try {
            $convert();
            if (is_link($output) || ! is_file($output) || ! filesize($output)) {
                return null;
            }

            return $this->read($output, $count);
        } catch (ToolFailed $failure) {
            self::assertRecoverableOcrFailure($failure);

            return null;
        }
    }

    public static function assertRecoverableOcrFailure(ToolFailed $failure): void
    {
        if (($failure->reason !== null && $failure->reason !== 'invalid_output')
            || in_array($failure->exitCode, [-9, 137], true)) {
            throw $failure;
        }
    }

    /**
     * При отклонении распознанной страницы координаты исходных слов тоже
     * берём из оригинала. OCR мог изменить ориентацию и состав слов.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $sources
     * @return list<array<string,mixed>>
     */
    public function layerGeometry(string $pdf, string $ocr, array $texts, array $sources, int $start = 0): array
    {
        $recognized = array_map(static fn (string $source): bool => in_array($source, ['mixed', 'ocr'], true), $sources);
        if (! in_array(true, $recognized, true)) {
            return $this->geometry($pdf, $texts, $sources, $start);
        }
        $converted = $this->geometry($ocr, $texts, $sources, $start);
        if (! in_array(false, $recognized, true)) {
            return $converted;
        }
        $native = $this->geometry($pdf, $texts, $sources, $start);
        $geometry = [];
        $remaining = PdfPageGeometry::MAX_WORDS;
        foreach ($recognized as $index => $useOcr) {
            $page = ($useOcr ? $converted : $native)[$index] ?? null;
            if ($page === null) {
                continue;
            }
            $count = count($page['words']);
            if ($count > $remaining) {
                $page['words'] = array_slice($page['words'], 0, $remaining);
                $page['unmapped'] += $count - $remaining;
            }
            $remaining = max(0, $remaining - $count);
            $geometry[] = $page;
        }

        return $geometry;
    }

    /**
     * @param  list<string>  $texts
     * @param  list<string>  $sources
     * @return list<PageGeometry>
     */
    public function geometry(string $pdf, array $texts, array $sources, int $start = 0): array
    {
        try {
            $rotations = $this->rotations($pdf, count($texts));
            if (count($rotations) !== count($texts)) {
                return [];
            }
            $pages = [];
            $pdf = $this->process->inputPath($pdf);
            $bin = TypedConfig::nonEmptyString('ai.tools.pdftotext_bin', 'pdftotext');
            $this->run([$bin, '-layout', '-tsv', '-enc', 'UTF-8', $pdf, '-'], $pdf, $this->maxOutputBytes,
                function ($stream) use (&$pages, $texts, $sources, $rotations, $start): void {
                    $pages = PdfPageGeometry::decode($stream, $texts, $sources, $rotations, $start, function (): void {
                        $this->execution?->tick();
                        if (Monotonic::seconds() >= $this->deadline) {
                            throw new ToolFailed('page_timeout', reason: 'page_timeout');
                        }
                    });
                });

            return $pages;
        } catch (ToolFailed $failure) {
            if ($failure->reason !== null || in_array($failure->exitCode, [-9, 137], true)) {
                throw $failure;
            }

            // Coordinate extraction can fail on a readable text layer. No fabricated boxes.
            return [];
        }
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
        $pages = [];
        $this->run([$bin, '-layout', '-enc', 'UTF-8', $pdf, '-'], $pdf, $remaining, function ($stream) use ($count, &$pages): void {
            $pages = $this->splitPages($stream, $count);
        });
        if (count($pages) === $count) {
            return $pages;
        }

        // При несовпадении числа страниц учитываем все байты повтора, включая удалённые разделители.
        unset($pages);
        $perPage = [];
        for ($p = 1; $p <= $count; $p++) {
            if ($remaining <= 0) {
                throw new ToolFailed('tool_output_limit', reason: 'tool_output_limit');
            }
            $page = '';
            $this->run(
                [$bin, '-layout', '-enc', 'UTF-8', '-f', (string) $p, '-l', (string) $p, $pdf, '-'],
                $pdf,
                $remaining,
                function ($stream) use (&$page, &$remaining): void {
                    foreach ($this->chunks($stream, $remaining) as $chunk) {
                        $remaining -= strlen($chunk);
                        $page .= str_replace("\f", '', $chunk);
                    }
                },
            );
            $perPage[] = $page;
        }

        return $perPage;
    }

    /**
     * Разделитель завершает даже пустую страницу. После последнего разделителя
     * добавляем страницу только при наличии текста, включая пробельные байты.
     *
     * @param  resource  $stream
     * @return list<string>
     */
    private function splitPages($stream, int $count): array
    {
        $pages = [];
        $page = '';
        foreach ($this->chunks($stream, $this->maxOutputBytes) as $chunk) {
            $offset = 0;
            while ($offset < strlen($chunk)) {
                if (count($pages) >= $count) {
                    return [];
                }
                $end = strpos($chunk, "\f", $offset);
                if ($end === false) {
                    $page .= substr($chunk, $offset);

                    break;
                }
                $page .= substr($chunk, $offset, $end - $offset);
                $pages[] = $page;
                $page = '';
                $offset = $end + 1;
            }
        }
        if ($page !== '') {
            $pages[] = $page;
        }

        return $pages;
    }

    /**
     * @param  resource  $stream
     * @return Generator<int, non-empty-string, void, void>
     */
    private function chunks($stream, int $limit): Generator
    {
        $size = fstat($stream)['size'] ?? null;
        try {
            $read = yield from BoundedStreamHasher::chunks($stream, $limit, 65536, hash: false, capReadLength: true,
                onTick: function (): void {
                    $this->execution?->tick();
                    if (Monotonic::seconds() >= $this->deadline) {
                        throw new ToolFailed('page_timeout', reason: 'page_timeout');
                    }
                });
        } catch (BoundedStreamException $failure) {
            if ($failure->reason === BoundedStreamException::REASON_OVERFLOW) {
                throw new ToolFailed('tool_output_limit', reason: 'tool_output_limit');
            }

            throw new ToolFailed('page_ocr_error', reason: 'invalid_output');
        }
        if ($read->bytes !== $size) {
            throw new ToolFailed('page_ocr_error', reason: 'invalid_output');
        }
    }

    /**
     * @param  non-empty-list<string>  $command
     * @param  (Closure(resource): void)|null  $consumeOutput
     */
    private function run(array $command, string $inputPath, int $maxOutputBytes, ?Closure $consumeOutput = null): string
    {
        return $this->process->run(
            $command,
            $this->directory,
            $this->execution,
            $this->deadline,
            $this->policy->tmpBytes,
            inputPath: $inputPath,
            consumeOutput: $consumeOutput,
            maxOutputBytes: $maxOutputBytes,
        );
    }
}
