<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Infrastructure;

use App\Enums\Procurement\Process\Outcomes\ClaimStatus;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Enums\Telemetry\LogChannel;

/**
 * Sanitized non-throwing telemetry Process runtime. Пишет только bounded коды и IDs: класс
 * исключения и SQLSTATE, но не message, SQL bindings, payload и secrets. Ошибка logger не
 * ломает ни ACK job, ни committed ledger state, и ничего в authority не меняет.
 */
final class ProcessLog
{
    /** @var array<string, array{int, int}> Last emitted monotonic second and identical repeats per process. */
    private static array $daemonErrors = [];

    public static function dependencyUnavailable(Dependency $dependency, \Throwable $failure): void
    {
        self::write('warning', 'process.dependency_unavailable', ['dependency' => $dependency->value, ...self::failure($failure)]);
    }

    public static function jobFailed(string $workId, int $dispatchGeneration, ?\Throwable $failure): void
    {
        self::write('error', 'process.job_failed', [
            'work_id' => $workId, 'dispatch_generation' => $dispatchGeneration, ...($failure === null ? [] : self::failure($failure)),
        ]);
    }

    public static function handlerFault(string $workId, string $stage, int $generation, string $faultSignature, \Throwable $failure): void
    {
        self::write('error', 'process.handler_fault', [
            'work_id' => $workId,
            'stage' => $stage,
            'generation' => $generation,
            'fault_signature' => $faultSignature,
            'file' => basename($failure->getFile()),
            'line' => $failure->getLine(),
            ...self::failure($failure),
        ]);
    }

    /** Best-effort delivery_rejected: arrival counter диагностики, не durable work counter. */
    public static function deliveryRejected(string $workId, int $dispatchGeneration, ClaimStatus $reason): void
    {
        self::write('info', 'process.delivery_rejected', ['work_id' => $workId, 'dispatch_generation' => $dispatchGeneration, 'reason' => $reason->value]);
    }

    /** @param array<string, mixed> $context */
    public static function deliveryWarning(string $event, array $context = [], ?\Throwable $failure = null): void
    {
        self::write('warning', 'process.'.$event, ['event' => $event, ...$context, ...($failure === null ? [] : self::failure($failure))]);
    }

    /** @param array<string, int|string> $context */
    public static function quarantined(string $code, array $context): void
    {
        self::write('error', 'process.quarantined', ['code' => $code, ...$context]);
    }

    /** @param array<string, int|string> $context */
    public static function daemonError(string $daemon, string $code, ?\Throwable $failure = null, array $context = []): void
    {
        $location = $failure === null ? [] : [
            'file' => basename($failure->getFile()),
            'line' => $failure->getLine(),
        ];
        $fields = ['daemon' => $daemon, 'code' => $code, ...$context, ...$location, ...($failure === null ? [] : self::failure($failure))];
        // Coalesce identical polling failures only. A different work ID, SQLSTATE,
        // failure site or daemon always gets its own first record.
        $key = hash('sha256', serialize($fields));
        $now = hrtime()[0];
        if (isset(self::$daemonErrors[$key])) {
            [$last, $repeats] = self::$daemonErrors[$key];
            if ($now - $last < 300 && $repeats < 1000) {
                self::$daemonErrors[$key][1]++;

                return;
            }
            $fields['suppressed_repeats'] = $repeats;
            unset(self::$daemonErrors[$key]);
        }
        if (count(self::$daemonErrors) >= 2048) {
            unset(self::$daemonErrors[array_key_first(self::$daemonErrors)]);
        }
        self::$daemonErrors[$key] = [$now, 0];
        self::write('error', 'process.daemon_error', $fields);
    }

    /** Optional sink упал после commit: видимо, но не меняет исход работы и не повторяет handler. */
    public static function sinkFailed(string $sink, \Throwable $failure): void
    {
        self::write('warning', 'process.sink_failed', ['sink' => $sink, ...self::failure($failure)]);
    }

    /** @param array<string, int|string> $evidence */
    public static function incidentOpened(string $incidentId, string $scopeKey, string $kind, array $evidence): void
    {
        self::write('error', 'process.incident_opened', [
            'incident_id' => $incidentId,
            'scope_key' => $scopeKey,
            'kind' => $kind,
            'evidence' => $evidence,
        ]);
    }

    /** @return array{exception: class-string<\Throwable>, sqlstate?: string} */
    private static function failure(\Throwable $failure): array
    {
        $context = ['exception' => $failure::class];
        if ($failure instanceof \PDOException) {
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && strlen($state) === 5) {
                $context['sqlstate'] = $state;
            }
        }

        return $context;
    }

    /** @param array<string, mixed> $context */
    private static function write(string $level, string $message, array $context): void
    {
        try {
            LogChannel::Process->log($level, $message, $context);
        } catch (\Throwable) {
            // Telemetry никогда не меняет исход delivery или tick.
        }
    }
}
