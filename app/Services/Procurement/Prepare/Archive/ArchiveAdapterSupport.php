<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Config\TypedConfig;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use App\Support\Time\Monotonic;
use Closure;
use RuntimeException;
use Throwable;

/** Shared stream, encoding, deadline, and external tool helpers for archive adapters. */
final class ArchiveAdapterSupport
{
    public static function decodeEntryName(string $rawName, bool $utf8Flag = false, string $preferredEncoding = 'Windows-1251'): string
    {
        if ($utf8Flag && mb_check_encoding($rawName, 'UTF-8')) {
            return $rawName;
        }

        if (mb_check_encoding($rawName, 'UTF-8') && preg_match('/[\x{0080}-\x{009F}]/u', $rawName) !== 1) {
            return $rawName;
        }

        $candidates = $preferredEncoding === 'CP866'
            ? ['CP866', 'Windows-1251']
            : ['Windows-1251', 'CP866'];

        $bestName = null;
        $bestScore = PHP_INT_MIN;

        foreach ($candidates as $encoding) {
            $converted = @iconv($encoding, 'UTF-8', $rawName);
            if (! is_string($converted) || $converted === '' || ! mb_check_encoding($converted, 'UTF-8')) {
                continue;
            }

            $score = self::readabilityScore($converted);
            if ($encoding === $preferredEncoding && preg_match('/[\x{2500}-\x{259F}\x{0080}-\x{009F}]/u', $converted) !== 1) {
                // Honour archive-level vote for ambiguous short names (e.g. CP866 '№1.xls' vs Win-1251 'ь1.xls')
                // while still allowing decisively readable alternate-encoding entries in mixed archives.
                $score += 5;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestName = $converted;
            }
        }

        if ($bestName !== null) {
            return $bestName;
        }

        throw new ArchiveUnsupportedException('не удалось декодировать имя записи архива');
    }

    /**
     * Archive-level encoding voting across all legacy non-UTF-8 non-ASCII entries.
     * Prefers CP866 when DOS/OEM ZIP creator OS is set or archive-level readability favours CP866.
     *
     * @param  list<string>  $rawNames
     */
    public static function voteLegacyEncoding(array $rawNames, bool $dosCreator = false): string
    {
        $totals = ['Windows-1251' => 0, 'CP866' => 0];

        foreach ($rawNames as $rawName) {
            foreach (['Windows-1251', 'CP866'] as $encoding) {
                $converted = @iconv($encoding, 'UTF-8', $rawName);
                if (! is_string($converted) || $converted === '' || ! mb_check_encoding($converted, 'UTF-8')) {
                    $totals[$encoding] -= 100;

                    continue;
                }
                $totals[$encoding] += self::readabilityScore($converted);
            }
        }

        if ($totals['CP866'] > $totals['Windows-1251']) {
            return 'CP866';
        }
        if ($totals['Windows-1251'] > $totals['CP866']) {
            return 'Windows-1251';
        }

        return $dosCreator ? 'CP866' : 'Windows-1251';
    }

    /**
     * Scores CP866 vs Windows-1251 candidates by Russian readability:
     * Cyrillic letters [А-Яа-яЁё] = +3, common Russian typography = +1,
     * box drawing (U+2500..U+259F) or C1 control chars (U+0080..U+009F) = -10.
     */
    private static function readabilityScore(string $text): int
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($chars)) {
            return PHP_INT_MIN;
        }

        $score = 0;
        foreach ($chars as $char) {
            $code = mb_ord($char, 'UTF-8');
            if (($code >= 0x0410 && $code <= 0x044F) || $code === 0x0401 || $code === 0x0451) {
                $score += 3;

                continue;
            }
            if (($code >= 0x2500 && $code <= 0x259F) || ($code >= 0x0080 && $code <= 0x009F)) {
                $score -= 10;

                continue;
            }
            if (str_contains('«»–—№.,-_()[] /\\', $char)) {
                $score += 1;
            }
        }

        return $score;
    }

    /** @param resource $input */
    public static function copyBounded(
        mixed $input,
        string $targetPath,
        ArchiveEntry $entry,
        ArchiveBudget $budget,
        int &$totalBytes,
        ?float $deadlineAt,
    ): void {
        $output = fopen($targetPath, 'xb');
        if ($output === false) {
            throw new RuntimeException("не удалось создать временный файл entry: {$targetPath}");
        }

        $maxBytes = min($entry->declaredSize, $budget->maxEntryBytes, max(0, $budget->maxTotalBytes - $totalBytes));

        try {
            $result = BoundedStreamHasher::process(
                source: $input,
                maxBytes: $maxBytes,
                sink: $output,
                chunkSize: 65536,
                hash: false,
                onTick: static fn () => self::assertWithinDeadline($deadlineAt),
            );
            $bytes = $result->bytes;
            if ($bytes !== $entry->declaredSize) {
                throw new ArchiveValidationException('фактический размер записи не совпал с metadata', ArchiveViolation::CorruptMetadata);
            }
        } catch (BoundedStreamException $exception) {
            fclose($output);
            unlink($targetPath);

            throw match ($exception->reason) {
                BoundedStreamException::REASON_OVERFLOW => new ArchiveValidationException('фактические байты записи архива превысили бюджет', ArchiveViolation::ResourceLimit, previous: $exception),
                BoundedStreamException::REASON_READ => new ArchiveUnsupportedException('ошибка чтения записи архива', previous: $exception),
                default => new RuntimeException('не удалось записать временный файл entry', previous: $exception),
            };
        } catch (Throwable $exception) {
            fclose($output);
            unlink($targetPath);

            throw $exception;
        }

        fclose($output);
        $totalBytes += $bytes;
    }

    public static function assertWithinDeadline(?float $deadlineAt): void
    {
        if ($deadlineAt !== null && microtime(true) >= $deadlineAt - self::persistenceReserveSeconds()) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: 0, requiredSeconds: 1);
        }
    }

    /**
     * @param  non-empty-list<string>  $command
     * @param  (Closure(resource): void)|null  $consumeOutput
     */
    public static function runTool(
        BoundedToolProcess $tools,
        array $command,
        string $archivePath,
        ?float $deadlineAt,
        ?string $member = null,
        ?Closure $consumeOutput = null,
        int $maxOutputBytes = 8388608,
        ?string $workspaceDirectory = null,
        ?ExecutionContext $execution = null,
        bool $separateMember = false,
    ): string {
        $deadline = Monotonic::seconds() + self::timeout($deadlineAt);

        try {
            $source = $tools->inputPath($archivePath);
            $command[] = $source;
            if ($member !== null) {
                if ($separateMember) {
                    $command[] = '--';
                }
                $command[] = $member;
            }

            return $tools->inWorkspace(
                prefix: 'archive_tool_',
                operation: static fn (string $directory): string => $tools->run(
                    command: $command,
                    directory: $directory,
                    execution: $execution,
                    deadline: $deadline,
                    tmpBytes: $maxOutputBytes + 1048576,
                    inputPath: $source,
                    consumeOutput: $consumeOutput,
                    maxOutputBytes: $maxOutputBytes,
                    reportStderr: true,
                    activeDirectory: $workspaceDirectory,
                ),
            );
        } catch (ToolUnavailable $exception) {
            throw $exception;
        } catch (ToolFailed $exception) {
            if ($exception->reason === 'page_timeout') {
                if ($deadlineAt !== null && $deadlineAt - microtime(true) - self::persistenceReserveSeconds() < 1) {
                    throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: 0, requiredSeconds: 1);
                }

                throw new ArchiveValidationException('превышено время работы распаковщика', ArchiveViolation::ResourceLimit, previous: $exception);
            }
            if (in_array($exception->reason, ['tool_output_limit', 'tool_stderr_limit', 'tmp_limit'], true)) {
                throw new ArchiveValidationException('вывод распаковщика превысил бюджет', ArchiveViolation::ResourceLimit, previous: $exception);
            }

            self::rejectByOutput($exception->getMessage());
        }
    }

    public static function rejectByOutput(string $output): never
    {
        $output = trim($output);
        $lower = mb_strtolower($output, 'UTF-8');
        if (
            str_contains($lower, 'password')
            || str_contains($lower, 'passphrase')
            || str_contains($lower, 'can not open encrypted archive')
            || str_contains($lower, 'cannot open encrypted archive')
            || str_contains($lower, 'encryption is not supported')
            || str_contains($lower, 'encryption support unavailable')
            || str_contains($lower, 'encrypted file is unsupported')
            || str_contains($lower, 'decryption is unsupported')
            || str_contains($lower, 'cannot decrypt')
            || preg_match('/^encrypted\s*=\s*\+/mi', $output) === 1
        ) {
            throw new ArchivePasswordProtectedException($output !== '' ? $output : 'архив защищён паролем');
        }

        throw new ArchiveUnsupportedException($output !== '' ? $output : 'распаковщик не смог обработать архив');
    }

    public static function requiredString(mixed $value, string $field): string
    {
        if (! is_string($value) || $value === '') {
            throw new ArchiveUnsupportedException("{$field} должен быть непустой строкой");
        }

        return $value;
    }

    public static function nonNegativeInt(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new ArchiveUnsupportedException("{$field} должен быть неотрицательным целым числом");
        }

        return $value;
    }

    private static function timeout(?float $deadlineAt): int
    {
        $configured = TypedConfig::nonNegativeInt(
            'ai.prepare.archive.timeout_seconds',
            TypedConfig::nonNegativeInt('ai.tools.default_timeout_seconds', 180),
        );

        if ($deadlineAt === null) {
            return $configured;
        }

        $remaining = (int) floor($deadlineAt - microtime(true) - self::persistenceReserveSeconds());
        if ($remaining < 1) {
            throw OperationBudgetExceeded::forOperation(operation: 'распаковка архива', availableSeconds: $remaining, requiredSeconds: 1);
        }

        return min($configured, $remaining);
    }

    private static function persistenceReserveSeconds(): int
    {
        return TypedConfig::nonNegativeInt('documents.format_tools.persistence_seconds', 120);
    }
}
