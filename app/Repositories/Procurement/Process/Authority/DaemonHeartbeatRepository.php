<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Authority;

use App\Dto\Procurement\Process\Governance\DaemonHeartbeat;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

/**
 * Writer/reader prc_process_daemon_heartbeats. Heartbeat — liveness loop: время всегда
 * DB clock, не PHP. Readiness отдельно: last_error_code хранит текущую dependency/processing ошибку
 * и сбрасывается первым чистым tick. Authority над work это не даёт: таблица только для health.
 */
final readonly class DaemonHeartbeatRepository
{
    /** Instance, молчащий дольше этого срока, — след прошлого рестарта, а не живой daemon. */
    private const int STALE_RETENTION_SECONDS = 86_400;

    public function register(ProcessUuid $instance, DaemonKind $kind, ?string $errorCode = null): void
    {
        DB::delete(
            'DELETE FROM prc_process_daemon_heartbeats WHERE last_tick_at < clock_timestamp() - make_interval(secs => ?)',
            [self::STALE_RETENTION_SECONDS],
        );
        DB::insert(
            'INSERT INTO prc_process_daemon_heartbeats (instance_id, daemon, host, pid, started_at, last_tick_at, last_error_code)
             VALUES (?, ?, ?, ?, clock_timestamp(), clock_timestamp(), ?)
             ON CONFLICT (instance_id) DO UPDATE SET last_tick_at = clock_timestamp(), last_error_code = EXCLUDED.last_error_code',
            [$instance->value, $kind->value, gethostname() ?: 'unknown', getmypid() ?: 0, $errorCode],
        );
    }

    /** false — строки нет: loop повторит регистрацию живого instance перед следующим heartbeat. */
    public function beat(ProcessUuid $instance, ?string $errorCode): bool
    {
        return DB::update(
            'UPDATE prc_process_daemon_heartbeats SET last_tick_at = clock_timestamp(), last_error_code = ? WHERE instance_id = ?',
            [$errorCode, $instance->value],
        ) === 1;
    }

    /** Graceful stop: instance исчезает, а не изображает живой daemon до истечения live window. */
    public function retire(ProcessUuid $instance): void
    {
        DB::delete('DELETE FROM prc_process_daemon_heartbeats WHERE instance_id = ?', [$instance->value]);
    }

    public function health(DaemonKind $kind, int $liveSeconds): DaemonHealth
    {
        return $this->snapshot($liveSeconds)[$kind->value]->health ?? DaemonHealth::Down;
    }

    /**
     * Общий момент отсечения для всех ролей. Последний экземпляр нужен для диагностики,
     * но работоспособность роли определяется по всем живым экземплярам.
     *
     * @return array<string, DaemonHeartbeat> по имени роли, отсутствующие строки означают Down
     */
    public function snapshot(int $liveSeconds): array
    {
        $rows = LedgerRow::all(<<<'SQL'
            WITH cutoff AS MATERIALIZED (SELECT clock_timestamp() - make_interval(secs => ?) AS since)
            SELECT DISTINCT ON (daemon) daemon, instance_id, host, pid, last_tick_at, last_error_code,
                   last_tick_at >= since AS live,
                   bool_or(last_tick_at >= since AND last_error_code IS NULL) OVER (PARTITION BY daemon) AS healthy
            FROM prc_process_daemon_heartbeats CROSS JOIN cutoff
            ORDER BY daemon, (last_tick_at >= since AND last_error_code IS NULL) DESC, last_tick_at DESC, instance_id
            SQL, [$liveSeconds]);

        $observed = [];
        foreach ($rows as $row) {
            $observed[$row->string('daemon')] = new DaemonHeartbeat(
                health: match (true) {
                    $row->bool('healthy') => DaemonHealth::Healthy,
                    $row->bool('live') => DaemonHealth::Degraded,
                    default => DaemonHealth::Down,
                },
                instanceId: $row->string('instance_id'),
                host: $row->string('host'),
                pid: $row->int('pid'),
                lastTickAt: $row->string('last_tick_at'),
                lastErrorCode: $row->nullableString('last_error_code'),
            );
        }

        return $observed;
    }
}
