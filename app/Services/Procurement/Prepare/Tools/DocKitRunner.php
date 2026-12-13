<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Enums\Procurement\Prepare\DocKitFailure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Thin PHP wrapper around the compiled Rust CLI `agelto-doc-kit` (`tools/doc-kit`).
 * Used both for deterministic document pre-inspection and for generating compact
 * `role: reference` bundles attached alongside raw PDF/Excel files in AgentHub CLI jobs.
 *
 * Каждый вызов возвращает результат или {@see DocKitFailure}: таймаут больше не
 * пробрасывается исключением, а причина отказа доступна вызывающему для журнала.
 */
final readonly class DocKitRunner
{
    public const int DEFAULT_REFERENCE_BYTES = 2_097_152;

    /** Код выхода `validate-estimate`, когда отчёт сформирован, но смета невалидна. */
    private const int VALIDATION_FAILED_EXIT = 2;

    public function __construct(
        private ?string $binaryPath = null,
        private float $timeoutSeconds = 30.0,
    ) {}

    public function binary(): ?string
    {
        $configured = $this->binaryPath ?? config('llm.agenthub.doc_kit_binary');
        $candidates = array_filter([
            is_string($configured) && trim($configured) !== '' ? trim($configured) : null,
            base_path('tools/estimates-kit/target/release/agelto-estimates-kit'),
            base_path('tools/estimates-kit/target/debug/agelto-estimates-kit'),
            base_path('tools/doc-kit/target/release/agelto-doc-kit'),
            base_path('tools/doc-kit/target/debug/agelto-doc-kit'),
        ]);

        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    public function isAvailable(): bool
    {
        return $this->binary() !== null;
    }

    /** @return array<string, mixed>|DocKitFailure */
    public function inspect(string $filePath): array|DocKitFailure
    {
        $resolved = $this->resolveInput($filePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }

        $process = $this->run(['inspect', $resolved]);
        if ($process instanceof DocKitFailure) {
            return $process;
        }
        if (! $process->isSuccessful()) {
            return DocKitFailure::ExitFailure;
        }

        return self::decodeObject($process->getOutput());
    }

    public function prepareReferenceBundle(
        string $filePath,
        ?string $pages = null,
        int $maxBytes = self::DEFAULT_REFERENCE_BYTES,
    ): string|DocKitFailure {
        if ($maxBytes < 1) {
            return DocKitFailure::MalformedOutput;
        }

        $resolved = $this->resolveInput($filePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }

        $args = ['prepare-reference', $resolved, '--max-bytes', (string) $maxBytes];
        if ($pages !== null && trim($pages) !== '') {
            $cleanPages = trim($pages);
            if (str_starts_with($cleanPages, '-')) {
                return DocKitFailure::MalformedOutput;
            }
            $args[] = '--pages';
            $args[] = $cleanPages;
        }

        $process = $this->run($args);
        if ($process instanceof DocKitFailure) {
            return $process;
        }
        if (! $process->isSuccessful()) {
            return DocKitFailure::ExitFailure;
        }

        $output = $process->getOutput();

        return strlen($output) <= $maxBytes && trim($output) !== '' ? $output : DocKitFailure::MalformedOutput;
    }

    /** @return array<string, mixed>|DocKitFailure */
    public function validateEstimateJson(string $jsonFilePath): array|DocKitFailure
    {
        $resolved = $this->resolveInput($jsonFilePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }

        $process = $this->run(['validate-estimate', $resolved]);
        if ($process instanceof DocKitFailure) {
            return $process;
        }
        if (! $process->isSuccessful() && $process->getExitCode() !== self::VALIDATION_FAILED_EXIT) {
            return DocKitFailure::ExitFailure;
        }

        return self::decodeObject($process->getOutput());
    }

    private function resolveInput(string $input): string|DocKitFailure
    {
        if ($this->binary() === null) {
            return DocKitFailure::Unavailable;
        }
        $resolved = realpath($input);
        if ($resolved === false || ! is_file($resolved) || str_starts_with($resolved, '-')) {
            return DocKitFailure::MissingInput;
        }

        return $resolved;
    }

    /** @param list<string> $args */
    private function run(array $args): Process|DocKitFailure
    {
        $binary = $this->binary();
        if ($binary === null) {
            return DocKitFailure::Unavailable;
        }

        $process = new Process([$binary, ...$args]);
        $process->setTimeout($this->timeoutSeconds);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return DocKitFailure::Timeout;
        }

        return $process;
    }

    /** @return array<string, mixed>|DocKitFailure */
    private static function decodeObject(string $output): array|DocKitFailure
    {
        $decoded = json_decode($output, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            return DocKitFailure::MalformedOutput;
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
