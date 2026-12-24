<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Dto\Procurement\Process\Governance\DaemonTick;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\DaemonErrorCode;
use App\Enums\Procurement\Process\Governance\SupervisorEvent;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Process\Authority\DaemonHeartbeatRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ProcessDaemon;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Policy\ProcessSettingsReset;
use App\Support\Process\SupervisorSocketNotifier;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Цикл долгоживущего daemon: tick → heartbeat → пауза. Heartbeat каждые
 * heartbeat_seconds (DB clock в repository) и сразу при смене кода ошибки, в том числе во время
 * длинной паузы backoff. Неожиданное исключение tick не убивает loop и не выдаётся за успех:
 * sanitized лог, degraded код в heartbeat и экспоненциальный backoff 1→30 s. Loop завершается
 * по stop-флагу (SIGTERM/SIGINT/SIGQUIT ставит command), max runtime, memory limit
 * или опциональному max ticks —
 * процесс перезапускает docker. Сбой самого heartbeat (DB недоступна) не ломает loop: liveness
 * честно устареет, readiness покажет Down. Сетевой I/O внутри DB transaction здесь невозможен:
 * loop сам транзакций не открывает.
 */
final class DaemonLoop
{
    public const string STOP_SIGNAL = 'signal';

    public const string STOP_MAX_RUNTIME = 'max_runtime';

    public const string STOP_MEMORY = 'memory_limit';

    public const string STOP_MAX_TICKS = 'max_ticks';

    /** Пауза режется на куски: stop-флаг и heartbeat проверяются, а не ждут конца backoff. */
    private const int SLEEP_CHUNK_MS = 250;

    /** @var Closure(): int */
    private Closure $memoryUsage;

    /** @param (Closure(): int)|null $memoryUsage байты; по умолчанию реальная память процесса */
    public function __construct(
        private readonly ProcessClock $clock,
        private readonly DaemonHeartbeatRepository $heartbeats,
        private readonly DaemonPolicy $policy,
        ?Closure $memoryUsage = null,
    ) {
        $this->memoryUsage = $memoryUsage ?? static fn (): int => memory_get_usage(true);
    }

    /**
     * @param  Closure(): bool  $shouldStop
     * @return string STOP_* причина выхода
     */
    public function run(ProcessDaemon $daemon, ProcessUuid $instance, Closure $shouldStop, bool $jitter = false): string
    {
        $heartbeatNs = Duration::seconds($this->policy->heartbeatSeconds)->nanos();
        $maxRuntimeSeconds = $jitter ? $this->policy->maxRuntimeJitteredSeconds() : $this->policy->maxRuntimeSeconds;
        $started = $this->clock->monotonicNs();
        $lastBeat = $started;
        $reportedError = null;
        $failures = 0;
        $ticks = 0;
        $boundary = new DaemonTransactionBoundary;
        $kindValue = $daemon->kind()->value;
        try {
            $this->heartbeats->register($instance, $daemon->kind());
        } catch (\Throwable $failure) {
            ProcessLog::daemonError($kindValue, 'heartbeat_register_failed', $failure);
        }
        $this->notifySupervisor(SupervisorEvent::Ready, $kindValue, $instance->value);
        $heartbeat = function (bool $interruptible = false) use ($daemon, $instance, $heartbeatNs, $kindValue, &$lastBeat, &$reportedError, $started, $maxRuntimeSeconds, $shouldStop): void {
            if ($interruptible) {
                $stop = $this->stopReason($started, $maxRuntimeSeconds, $shouldStop);
                if ($stop !== null) {
                    throw new DaemonStopRequested($stop);
                }
            }
            if ($this->clock->monotonicNs() - $lastBeat >= $heartbeatNs) {
                $this->beat($daemon, $instance, $reportedError);
                $this->notifySupervisor(SupervisorEvent::Heartbeat, $kindValue, $instance->value, $reportedError);
                $lastBeat = $this->clock->monotonicNs();
            }
        };

        try {
            while (true) {
                $stop = $this->stopReason($started, $maxRuntimeSeconds, $shouldStop);
                if ($stop !== null) {
                    return $stop;
                }
                $this->notifySupervisor(SupervisorEvent::TickStart, $kindValue, $instance->value, $reportedError);
                try {
                    ProcessSettingsReset::forgetAll();
                    $tick = $daemon->tick(heartbeat: $heartbeat);
                    $boundary->assertClean();
                    $delayMs = $daemon->delayMs($tick);
                    $boundary->assertClean();
                    $failures = 0;
                } catch (DaemonStopRequested $stop) {
                    $boundary->restore();

                    return $stop->getMessage();
                } catch (\Throwable $failure) {
                    $failures++;
                    $boundary->restore();
                    if (DatabaseFailureClassifier::isTransient($failure) && ! DatabaseFailureClassifier::isContention($failure)
                        && DB::connection()->transactionLevel() === 0) {
                        $this->purgeConnection();
                    }
                    $tick = new DaemonTick(0, self::errorCode($failure));
                    ProcessLog::daemonError($kindValue, (string) $tick->errorCode, $failure);
                    $delayMs = $jitter ? $this->policy->backoffJitteredMs($failures) : $this->policy->backoffMs($failures);
                } finally {
                    libxml_clear_errors();
                    $ticks++;
                    gc_collect_cycles();
                    if ($ticks % 64 === 0 || ($this->memoryUsage)() >= (int) ($this->policy->memoryLimitMb * 512 * 1024)) {
                        gc_mem_caches();
                    }
                }
                $this->notifySupervisor(SupervisorEvent::TickDone, $kindValue, $instance->value, $tick->errorCode);
                if ($tick->errorCode !== $reportedError) {
                    $reportedError = $tick->errorCode;
                    $this->beat($daemon, $instance, $reportedError);
                    $lastBeat = $this->clock->monotonicNs();
                } else {
                    $heartbeat();
                }
                if ($this->policy->maxTicks !== null && $ticks >= $this->policy->maxTicks) {
                    $stop = $this->stopReason($started, $maxRuntimeSeconds, $shouldStop);
                    if ($stop !== null) {
                        return $stop;
                    }

                    return self::STOP_MAX_TICKS;
                }
                while ($delayMs > 0) {
                    if ($this->stopReason($started, $maxRuntimeSeconds, $shouldStop) !== null) {
                        break;
                    }
                    $chunk = min($delayMs, self::SLEEP_CHUNK_MS);
                    $this->clock->sleep(new Duration($chunk));
                    $delayMs -= $chunk;
                    $heartbeat();
                }
            }
        } finally {
            $this->notifySupervisor(SupervisorEvent::Stopping, $kindValue, $instance->value, $reportedError);
            $this->retire($daemon, $instance);
        }
    }

    /** @param Closure(): bool $shouldStop */
    private function stopReason(int $started, int $maxRuntimeSeconds, Closure $shouldStop): ?string
    {
        if ($shouldStop()) {
            return self::STOP_SIGNAL;
        }
        if ($this->clock->monotonicNs() - $started >= Duration::seconds($maxRuntimeSeconds)->nanos()) {
            return self::STOP_MAX_RUNTIME;
        }
        if (($this->memoryUsage)() >= $this->policy->memoryLimitMb * 1024 * 1024) {
            return self::STOP_MEMORY;
        }

        return null;
    }

    private function beat(ProcessDaemon $daemon, ProcessUuid $instance, ?string $errorCode): void
    {
        try {
            if (! $this->heartbeats->beat($instance, $errorCode)) {
                // Startup may have raced a DB outage, or retention may have removed a stale row.
                // Restore this live instance and retain the current processing error.
                $this->heartbeats->register($instance, $daemon->kind(), $errorCode);
            }
        } catch (\Throwable $failure) {
            ProcessLog::daemonError($daemon->kind()->value, 'heartbeat_failed', $failure);
        }
    }

    private function retire(ProcessDaemon $daemon, ProcessUuid $instance): void
    {
        try {
            $this->heartbeats->retire($instance);
        } catch (\Throwable $failure) {
            ProcessLog::daemonError($daemon->kind()->value, 'heartbeat_retire_failed', $failure);
        }
    }

    private function purgeConnection(): void
    {
        try {
            DB::purge();
            app()->forgetScopedInstances();
        } catch (\Throwable) {
        }
    }

    /** Fail-open non-blocking SOCK_DGRAM datagram emitter for external Rust supervisor. */
    private function notifySupervisor(SupervisorEvent $event, string $daemon, string $instanceId, ?string $errorCode = null): void
    {
        $sockPath = getenv('AGELTO_SUPERVISOR_SOCK');
        if (! is_string($sockPath) || $sockPath === '') {
            return;
        }

        $role = getenv('AGELTO_SUPERVISOR_ROLE');
        $daemonName = is_string($role) && $role !== '' ? $role : $daemon;
        $pid = getmypid();

        try {
            $payload = json_encode([
                'event' => $event->value,
                'daemon' => $daemonName,
                'instance_id' => $instanceId,
                'pid' => $pid === false ? 0 : $pid,
                'error_code' => $errorCode,
                'ts' => (int) floor(microtime(true) * 1000),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            SupervisorSocketNotifier::sendDatagram($sockPath, $payload);
        } catch (\Throwable) {
        }
    }

    /** Transient DB — отдельный код; всё остальное — дефект tick, видимый как degraded. */
    private static function errorCode(\Throwable $failure): string
    {
        return DatabaseFailureClassifier::isTransient($failure)
            ? DaemonErrorCode::DatabaseUnavailable->value
            : DaemonErrorCode::TickFailed->value;
    }
}
