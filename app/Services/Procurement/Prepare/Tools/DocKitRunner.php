<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Support\Telemetry\TraceId;
use App\Support\Time\Monotonic;
use Symfony\Component\Process\Exception\RuntimeException as SymfonyProcessRuntimeException;

/**
 * Thin PHP wrapper around the compiled Rust CLI `agelto-estimates-kit` (`tools/estimates-kit`,
 * fallback `tools/doc-kit`). Runs inside {@see BoundedToolProcess} (`tool_supervisor.py`) for
 * process-group reaping, sanitized environment, bounded stdout, and cooperative cancellation.
 */
final readonly class DocKitRunner
{
    public const int DEFAULT_REFERENCE_BYTES = 2_097_152;

    private const int DEFAULT_JSON_OUTPUT_BYTES = 8_388_608;

    /** Код выхода `validate-estimate`, когда отчёт сформирован, но смета невалидна. */
    private const int VALIDATION_FAILED_EXIT = 2;

    public function __construct(
        private ?string $binaryPath = null,
        private float $timeoutSeconds = 30.0,
        private ?BoundedToolProcess $tools = null,
        private ?bool $supportsTraceIdArg = null,
    ) {}

    /** @return non-empty-string|null */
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
                if (str_starts_with($path, '/')) {
                    return $path;
                }
                $resolved = realpath($path);
                if (is_string($resolved)) {
                    return $resolved;
                }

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
    public function inspect(string $filePath, ?ExecutionContext $execution = null, ?string $traceId = null): array|DocKitFailure
    {
        $resolved = $this->resolveInput($filePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }
        [$binary, $inputPath] = $resolved;

        $output = $this->runBounded(
            binary: $binary,
            args: $this->withTraceIdArgs($binary, ['inspect', $inputPath], $traceId),
            inputPath: $inputPath,
            maxOutputBytes: self::DEFAULT_JSON_OUTPUT_BYTES,
            execution: $execution,
        );
        if ($output instanceof DocKitFailure) {
            return $output;
        }

        return self::decodeObject($output);
    }

    public function prepareReferenceBundle(
        string $filePath,
        ?string $pages = null,
        int $maxBytes = self::DEFAULT_REFERENCE_BYTES,
        ?ExecutionContext $execution = null,
        ?string $traceId = null,
    ): string|DocKitFailure {
        if ($maxBytes < 1) {
            return DocKitFailure::MalformedOutput;
        }

        $resolved = $this->resolveInput($filePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }
        [$binary, $inputPath] = $resolved;

        $args = ['prepare-reference', $inputPath, '--max-bytes', (string) $maxBytes];
        if ($pages !== null && trim($pages) !== '') {
            $cleanPages = trim($pages);
            if (str_starts_with($cleanPages, '-')) {
                return DocKitFailure::MalformedOutput;
            }
            $args[] = '--pages';
            $args[] = $cleanPages;
        }

        $output = $this->runBounded(
            binary: $binary,
            args: $this->withTraceIdArgs($binary, $args, $traceId),
            inputPath: $inputPath,
            maxOutputBytes: $maxBytes,
            execution: $execution,
        );
        if ($output instanceof DocKitFailure) {
            return $output;
        }

        return strlen($output) <= $maxBytes && trim($output) !== '' ? $output : DocKitFailure::MalformedOutput;
    }

    /** @return array<string, mixed>|DocKitFailure */
    public function validateEstimateJson(string $jsonFilePath, ?ExecutionContext $execution = null, ?string $traceId = null): array|DocKitFailure
    {
        $resolved = $this->resolveInput($jsonFilePath);
        if ($resolved instanceof DocKitFailure) {
            return $resolved;
        }
        [$binary, $inputPath] = $resolved;

        $output = $this->runBounded(
            binary: $binary,
            args: $this->withTraceIdArgs($binary, ['validate-estimate', $inputPath], $traceId),
            inputPath: $inputPath,
            maxOutputBytes: self::DEFAULT_JSON_OUTPUT_BYTES,
            execution: $execution,
            allowedExitCodes: [0, self::VALIDATION_FAILED_EXIT],
        );
        if ($output instanceof DocKitFailure) {
            return $output;
        }

        return self::decodeObject($output);
    }

    /**
     * @param  list<string>  $args
     * @return list<string>
     */
    private function withTraceIdArgs(string $binary, array $args, ?string $traceId): array
    {
        $supported = $this->supportsTraceIdArg ?? (basename($binary) === 'agelto-estimates-kit');
        if (! $supported) {
            return $args;
        }
        $normalized = $traceId === null ? TraceId::current() : TraceId::normalize($traceId);
        if ($normalized !== null) {
            $args[] = '--trace-id';
            $args[] = $normalized;
        }

        return $args;
    }

    /** @return array{0: non-empty-string, 1: non-empty-string}|DocKitFailure */
    private function resolveInput(string $input): array|DocKitFailure
    {
        $binary = $this->binary();
        if ($binary === null) {
            return DocKitFailure::Unavailable;
        }
        $resolved = realpath($input);
        if ($resolved === false || ! is_file($resolved) || str_starts_with($resolved, '-')) {
            return DocKitFailure::MissingInput;
        }

        return [$binary, $resolved];
    }

    /**
     * @param  non-empty-string  $binary
     * @param  list<string>  $args
     * @param  non-empty-string  $inputPath
     * @param  non-empty-list<int>  $allowedExitCodes
     */
    private function runBounded(
        string $binary,
        array $args,
        string $inputPath,
        int $maxOutputBytes,
        ?ExecutionContext $execution = null,
        array $allowedExitCodes = [0],
    ): string|DocKitFailure {
        $tools = $this->tools ?? new BoundedToolProcess;
        $deadline = Monotonic::seconds() + $this->timeoutSeconds;
        $cpuSeconds = max(200, (int) ceil(max(1.0, $this->timeoutSeconds)) + 10);

        try {
            return $tools->inWorkspace(
                prefix: 'dockit_',
                operation: static fn (string $directory): string => $tools->run(
                    command: [$binary, ...$args],
                    directory: $directory,
                    execution: $execution,
                    deadline: $deadline,
                    cpuSeconds: $cpuSeconds,
                    inputPath: $inputPath,
                    maxOutputBytes: $maxOutputBytes,
                    allowedExitCodes: $allowedExitCodes,
                ),
            );
        } catch (ExecutionInterrupted|ToolCleanupUnconfirmed $exception) {
            throw $exception;
        } catch (ToolUnavailable) {
            return DocKitFailure::Unavailable;
        } catch (ToolFailed $exception) {
            return match ($exception->reason) {
                'page_timeout' => DocKitFailure::Timeout,
                'invalid_converter_input' => DocKitFailure::MissingInput,
                'tool_output_limit', 'invalid_output' => DocKitFailure::MalformedOutput,
                'converter_unavailable' => DocKitFailure::Unavailable,
                default => DocKitFailure::ExitFailure,
            };
        } catch (SymfonyProcessRuntimeException) {
            return DocKitFailure::Unavailable;
        }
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
