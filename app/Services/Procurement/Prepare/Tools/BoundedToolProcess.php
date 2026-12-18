<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\ExecutionInterrupted;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Telemetry\TraceId;
use App\Support\Time\Monotonic;
use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

/** No shell, alarms or heartbeat fork. The independent wrapper enforces the hard wall bound. */
final readonly class BoundedToolProcess
{
    public const int DEFAULT_MEMORY_BYTES = 2_147_483_648;

    private const int MAX_STDERR_BYTES = 1_048_576;

    private const array ALLOWED_ENV = [
        'PATH',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'LD_LIBRARY_PATH',
        'TESSDATA_PREFIX',
        'FONTCONFIG_PATH',
        'SOURCE_DATE_EPOCH',
        'TZ',
    ];

    /**
     * @param  non-empty-list<string>  $command
     * @param  (Closure(resource): void)|null  $consumeOutput
     * @param  list<string>  $roDirs
     * @param  non-empty-list<int>  $allowedExitCodes
     */
    public function run(
        array $command,
        string $directory,
        ?ExecutionContext $execution,
        float $deadline,
        int $tmpBytes = 1073741824,
        int $memoryBytes = self::DEFAULT_MEMORY_BYTES,
        int $cpuSeconds = 200,
        bool $includeStderr = false,
        ?string $inputPath = null,
        ?Closure $consumeOutput = null,
        int $maxOutputBytes = 8388608,
        bool $reportStderr = false,
        array $roDirs = [],
        ?string $activeDirectory = null,
        array $allowedExitCodes = [0],
    ): string {
        $execution?->tick();
        $seconds = $deadline - Monotonic::seconds();
        if ($execution !== null) {
            $seconds = min($seconds, $execution->remainingSlice()->milliseconds / 1000 - 4);
        }
        if ($seconds <= 0) {
            throw new ToolFailed('page_timeout', reason: 'page_timeout');
        }
        $controlDir = PipelineTemporaryFile::createDirectory('tool_ctl_');
        $toolId = 'tool-'.bin2hex(random_bytes(8));
        $receipt = $controlDir.'/'.$toolId;
        $activeDir = rtrim($activeDirectory ?? $directory, '/');
        $workspaceActive = $activeDir.'/'.$toolId.'.active';
        $supervisorLock = $activeDir.'/'.$toolId.'.lock';
        $workspaceStopReceipt = $activeDir.'/'.$toolId.'.stopped';
        $startedFile = $receipt.'.started';
        $proofToken = bin2hex(random_bytes(32));
        $startupTemp = $workspaceActive.'.new';
        $startupHandle = @fopen($startupTemp, 'x+b');
        if (! is_resource($startupHandle)) {
            PipelineTemporaryFile::deleteDirectory($controlDir);

            throw new RuntimeException("Unable to create tool active marker: {$workspaceActive}");
        }
        @chmod($startupTemp, 0600);
        if (! flock($startupHandle, LOCK_EX | LOCK_NB)
            || fwrite($startupHandle, 'starting') !== 8
            || ! fflush($startupHandle)) {
            flock($startupHandle, LOCK_UN);
            fclose($startupHandle);
            @unlink($startupTemp);
            PipelineTemporaryFile::deleteDirectory($controlDir);

            throw new RuntimeException("Unable to lock tool startup handoff: {$workspaceActive}");
        }
        if (! @rename($startupTemp, $workspaceActive)) {
            flock($startupHandle, LOCK_UN);
            fclose($startupHandle);
            @unlink($startupTemp);
            PipelineTemporaryFile::deleteDirectory($controlDir);

            throw new RuntimeException("Unable to publish tool active marker: {$workspaceActive}");
        }
        file_put_contents($receipt.'.active', 'supervised');
        $options = $inputPath === null ? [] : ["--input-file={$inputPath}"];
        $options[] = "--max-output-bytes={$maxOutputBytes}";
        $options[] = '--max-stderr-bytes='.self::MAX_STDERR_BYTES;
        $options[] = "--active-marker={$workspaceActive}";
        $options[] = "--lock-file={$supervisorLock}";
        $options[] = "--started-file={$startedFile}";
        $options[] = "--stop-receipt={$workspaceStopReceipt}";
        foreach ($roDirs as $dir) {
            $options[] = "--ro-dir={$dir}";
        }
        $process = new Process(
            ['python3', __DIR__.'/tool_supervisor.py', $receipt, (string) $seconds,
                (string) $tmpBytes, (string) $memoryBytes, (string) $cpuSeconds, ...$options, ...$command],
            $directory,
            $this->supervisorEnv($directory, $proofToken),
        );
        $process->setTimeout(null);
        $cleanupControl = true;
        $interrupted = null;
        $status = null;
        $started = false;
        $releaseStartupHandoff = static function () use (&$startupHandle): void {
            if (is_resource($startupHandle)) {
                flock($startupHandle, LOCK_UN);
                fclose($startupHandle);
                $startupHandle = null;
            }
        };
        try {
            try {
                $process->start();
                $started = true;
                while (! is_file($startedFile) && $this->running($process)) {
                    $execution?->tick();
                    usleep(5000);
                }
                $releaseStartupHandoff();
                // Poll fast while the tool is young (most converters finish well under a second), then back off
                // to 100 ms; a fixed 100 ms wasted on average 50 ms after every short tool run.
                $pollUntilNs = Monotonic::nanoseconds() + 1_000_000_000;
                while ($this->running($process)) {
                    $execution?->tick();
                    usleep(Monotonic::nanoseconds() < $pollUntilNs ? 5000 : 100000);
                }
            } catch (ExecutionInterrupted $exception) {
                $interrupted = $exception;
            } finally {
                $releaseStartupHandoff();
                if (! $started) {
                    if (is_file($workspaceActive) || is_link($workspaceActive)) {
                        @unlink($workspaceActive);
                    }
                } else {
                    // Signal supervisor only: it stops the entire tool group and reaps before acknowledging.
                    if ($this->running($process)) {
                        $process->signal(SIGTERM);
                        $until = Monotonic::nanoseconds() + 4_000_000_000;
                        while (Monotonic::nanoseconds() < $until) {
                            if (! $this->running($process)) {
                                break;
                            }
                            usleep(20000);
                        }
                    }
                    $unconfirmedMessage = null;
                    $stillRunning = $this->running($process);
                    if ($stillRunning || ! is_file($receipt)) {
                        $unconfirmedMessage = 'Converter group stop/reap is unconfirmed; retain tmp reservation.';
                    } else {
                        try {
                            $process->wait();
                        } catch (\Throwable) {
                        }
                        try {
                            $decoded = json_decode((string) file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
                            $status = is_array($decoded) ? $decoded : null;
                        } catch (\JsonException) {
                            $status = null;
                        }
                        if (! is_array($status)
                            || ($status['stopped'] ?? null) !== true
                            || ! is_string($status['token'] ?? null)
                            || ! hash_equals($proofToken, $status['token'])
                            || is_file($receipt.'.active')) {
                            $unconfirmedMessage = 'Converter group is not confirmed stopped.';
                        }
                    }
                    if ($unconfirmedMessage !== null) {
                        $cleanupControl = false;
                        // If the supervisor itself already exited unconfirmed, keep explicit marker;
                        // while the supervisor is still running, its own flock() holds the workspace.
                        if (! $stillRunning) {
                            $unconfirmedTemp = $workspaceActive.'.new';
                            if (@file_put_contents($unconfirmedTemp, 'unconfirmed') !== false) {
                                @rename($unconfirmedTemp, $workspaceActive);
                            }
                        }
                        if ($interrupted === null) {
                            throw new ToolCleanupUnconfirmed($unconfirmedMessage);
                        }
                    } elseif (is_file($workspaceActive) && (is_file($workspaceStopReceipt) || (! is_file($supervisorLock) && ! is_file($startedFile)))) {
                        @unlink($workspaceActive);
                    }
                }
            }
            if ($interrupted !== null) {
                throw $interrupted;
            }
            if (! is_array($status)) {
                throw new ToolCleanupUnconfirmed('Converter group is not confirmed stopped.');
            }
            $reason = is_string($status['reason'] ?? null) ? $status['reason'] : null;
            $exit = is_int($status['exit'] ?? null) ? $status['exit'] : null;
            if ($execution !== null && config()->boolean('documents.prepare.measure')) {
                try {
                    logger()->debug('prepare.tool', [
                        'attempt_id' => $execution->lease()->attemptId->value,
                        'wall_ms' => $status['wall_ms'] ?? null,
                        'peak_group_rss' => $status['peak_group_rss'] ?? null,
                        'reason' => $reason, 'exit' => $exit,
                    ]);
                } catch (\Throwable) {
                    // A telemetry failure must not change a verified tool result.
                }
            }
            if ($exit === 127
                || ($exit === 126 && $reason === null)
                || in_array($reason, ['sandbox_setup_failed', 'unsupported_sandbox_architecture'], true)) {
                throw new ToolUnavailable($reason ?? 'converter_unavailable');
            }
            if ($exit === null || ! in_array($exit, $allowedExitCodes, true) || $reason !== null) {
                $detail = $reportStderr ? $this->errorDetail($receipt.'.err') : '';
                $message = ($reason === 'page_timeout' || $reportStderr) ? ($reason ?? 'page_ocr_error') : 'page_ocr_error';

                throw new ToolFailed($detail !== '' ? $detail : $message, reason: $reason, exitCode: $exit);
            }
            $stdout = $receipt.'.out';
            $stderr = $receipt.'.err';
            if (is_link($stdout) || ! is_file($stdout) || ($includeStderr && (is_link($stderr) || ! is_file($stderr)))) {
                throw new ToolFailed('page_ocr_error', reason: 'invalid_output', exitCode: $exit);
            }
            $size = filesize($stdout);
            if ($size === false || $size + ($includeStderr ? (filesize($stderr) ?: 0) : 0) > $maxOutputBytes) {
                throw new ToolFailed('tool_output_limit', reason: 'tool_output_limit', exitCode: $exit);
            }
            if ($consumeOutput !== null) {
                $stream = fopen($stdout, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to open converter output.');
                }
                try {
                    $consumeOutput($stream);
                } finally {
                    fclose($stream);
                }

                return '';
            }

            return (string) file_get_contents($stdout).($includeStderr ? (string) file_get_contents($stderr) : '');
        } finally {
            if ($cleanupControl) {
                PipelineTemporaryFile::deleteDirectory($controlDir);
            }
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(string): TResult  $operation
     * @return TResult
     */
    public function inWorkspace(string $prefix, Closure $operation): mixed
    {
        $directory = PipelineTemporaryFile::createDirectory($prefix);
        $cleanup = true;
        try {
            return $operation($directory);
        } catch (ToolCleanupUnconfirmed $exception) {
            $cleanup = false;

            throw $exception;
        } finally {
            if ($cleanup && ! PrepareWorkspace::directoryHasActiveTools($directory)) {
                PipelineTemporaryFile::deleteDirectory($directory);
            }
        }
    }

    public function copyOutput(string $source, string $target): void
    {
        if (is_link($source) || ! is_file($source) || ! copy($source, $target)) {
            throw new ToolFailed('Не удалось получить выходной файл конвертера.', reason: 'invalid_output');
        }
    }

    public function inputPath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false || ! is_file($resolved) || is_link($path)) {
            throw new ToolFailed('Входной файл конвертера недоступен.', reason: 'invalid_converter_input');
        }

        return $resolved;
    }

    private function errorDetail(string $stderr): string
    {
        return is_file($stderr) && ! is_link($stderr)
            ? trim((string) file_get_contents(filename: $stderr, length: 4096))
            : '';
    }

    /** @return array<string, string|false> */
    public function sanitizeEnvironment(string $directory, string $proofToken = ''): array
    {
        return $this->supervisorEnv($directory, $proofToken);
    }

    /** @return array<string, string|false> */
    private function supervisorEnv(string $directory, string $proofToken): array
    {
        $env = [];
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $key) {
            if (is_string($key) && $key !== '') {
                $env[$key] = false;
            }
        }
        foreach (self::ALLOWED_ENV as $key) {
            $value = getenv($key);
            if (! is_string($value) || $value === '') {
                $candidate = $_ENV[$key] ?? $_SERVER[$key] ?? null;
                $value = is_string($candidate) ? $candidate : '';
            }
            if ($value !== '') {
                $env[$key] = $value;
            }
        }
        $env['TMPDIR'] = $directory;
        $env['HOME'] = $directory;
        $env['OMP_THREAD_LIMIT'] = '1';
        $traceId = TraceId::current();
        $env['AGELTO_TRACE_ID'] = $traceId !== null && preg_match('/^[0-9a-f]{32}$/D', $traceId) === 1
            ? $traceId
            : false;
        if ($proofToken !== '') {
            $env['_AGELTO_SUPERVISOR_TOKEN'] = $proofToken;
        }
        if (function_exists('app') && app()->bound('env') && app()->environment('testing')) {
            $testLog = config('documents.prepare.test_tool_log');
            if (is_string($testLog) && $testLog !== '') {
                $env['_AGELTO_TEST_LOG_FILE'] = $testLog;
            }
        }

        return $env;
    }

    /** @phpstan-impure */
    private function running(Process $process): bool
    {
        return $process->isRunning();
    }
}
