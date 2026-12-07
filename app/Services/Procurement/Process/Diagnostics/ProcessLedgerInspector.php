<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Execution\StageRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final readonly class ProcessLedgerInspector
{
    public function __construct(
        private ?StageRegistry $stageRegistry = null,
        private ?DaemonReadiness $daemons = null,
        private ?DaemonPolicy $daemonPolicy = null,
    ) {}

    /** @return array<string, string> */
    public function openIncidents(): array
    {
        if (! Schema::hasTable('prc_process_incidents')) {
            return [];
        }

        $count = DB::table('prc_process_incidents')->where('state', 'open')->count();

        if ($count === 0) {
            return [];
        }

        $top = DB::table('prc_process_incidents')
            ->where('state', 'open')
            ->selectRaw('kind, scope_key, count(*) as total')
            ->groupBy('kind', 'scope_key')
            ->orderByDesc('total')
            ->orderBy('kind')
            ->limit(5)
            ->get();
        $breakdown = [];
        foreach ($top as $row) {
            $kind = is_string($row->kind ?? null) ? $row->kind : 'unknown';
            $scope = is_string($row->scope_key ?? null) ? $row->scope_key : 'unknown';
            $total = is_numeric($row->total ?? null) ? (int) $row->total : 0;
            $breakdown[] = "{$kind}@{$scope}={$total}";
        }
        $suffix = $breakdown !== [] ? ' ('.implode(', ', $breakdown).'; см. php artisan process:control ack-incident)' : '';

        return ['open_incidents' => "Открытых инцидентов (prc_process_incidents): {$count}{$suffix}"];
    }

    /** @return array<string, string> */
    public function blockedWork(): array
    {
        if (! Schema::hasTable('prc_process_work')) {
            return [];
        }

        $count = DB::table('prc_process_work')
            ->where('state', 'blocked')
            ->whereRaw("reason_code IS DISTINCT FROM 'paused'")
            ->count();

        if ($count === 0) {
            return [];
        }

        $top = DB::table('prc_process_work')
            ->where('state', 'blocked')
            ->whereRaw("reason_code IS DISTINCT FROM 'paused'")
            ->selectRaw("stage, COALESCE(reason_code, 'unknown') AS reason_code, count(*) AS total")
            ->groupBy('stage', 'reason_code')
            ->orderByDesc('total')
            ->orderBy('stage')
            ->limit(5)
            ->get();
        $breakdown = [];
        foreach ($top as $row) {
            $stage = is_string($row->stage ?? null) ? $row->stage : 'unknown';
            $reason = is_string($row->reason_code ?? null) ? $row->reason_code : 'unknown';
            $total = is_numeric($row->total ?? null) ? (int) $row->total : 0;
            $breakdown[] = "{$stage}:{$reason}={$total}";
        }
        $suffix = $breakdown !== [] ? ' ('.implode(', ', $breakdown).'; см. php artisan process:status)' : '';

        return ['blocked_work' => "Заблокированных работ (prc_process_work, кроме paused): {$count}{$suffix}"];
    }

    /** @return array<string, string> */
    public function staleOutbox(): array
    {
        if (! Schema::hasTable('prc_process_outbox')) {
            return [];
        }

        $count = DB::table('prc_process_outbox')
            ->whereNull('published_at')
            ->whereRaw("available_at < clock_timestamp() - interval '15 minutes'")
            ->count();

        if ($count === 0) {
            return [];
        }

        return ['stale_outbox' => "Неопубликованных сообщений в outbox (>15мин): {$count}"];
    }

    /** @return array<string, string> */
    public function handlerHolds(): array
    {
        if (! Schema::hasTable('prc_process_handler_holds')) {
            return [];
        }

        $active = [];
        foreach (DB::table('prc_process_handler_holds')->where('state', 'held')->orderBy('stage')->get(['stage', 'handler_version']) as $row) {
            $stageKey = is_string($row->stage ?? null) ? $row->stage : '';
            $version = is_string($row->handler_version ?? null) ? $row->handler_version : '';
            if ($stageKey === '') {
                continue;
            }
            $stageCode = StageCode::tryFrom($stageKey);
            $activeVersion = $stageCode !== null ? $this->stageRegistry?->handlerVersion($stageCode) : null;
            if ($activeVersion !== null && $activeVersion !== $version) {
                continue;
            }
            $active[] = "{$stageKey}@{$version}";
        }

        if ($active === []) {
            return [];
        }

        return [
            'handler_holds' => 'Активные handler_hold (стадии остановлены после повторяющихся сбоев обработчика): '
                .implode(', ', $active)
                .'. Проверьте инциденты и выполните выкладку исправления или php artisan process:control retry-fault',
        ];
    }

    /** @return array<string, string> */
    public function daemonHealth(): array
    {
        if (! Schema::hasTable('prc_process_daemon_heartbeats') || $this->daemons === null) {
            return [];
        }

        // На пустой тестовой БД без записей heartbeats не генерируем ложный шум.
        if (app()->environment('testing') && ! DB::table('prc_process_daemon_heartbeats')->exists()) {
            return [];
        }

        $liveSeconds = $this->daemonPolicy !== null ? $this->daemonPolicy->liveSeconds : 30;
        $unhealthy = [];
        foreach (DaemonKind::activeKinds() as $kind) {
            $status = $this->daemons->of($kind);
            if ($status === DaemonHealth::Healthy) {
                continue;
            }
            $latest = DB::table('prc_process_daemon_heartbeats')
                ->where('daemon', $kind->value)
                ->orderByDesc('last_tick_at')
                ->first(['last_tick_at', 'last_error_code']);
            $latestErr = $latest !== null && is_string($latest->last_error_code ?? null) ? $latest->last_error_code : '';
            $latestTick = $latest !== null && is_string($latest->last_tick_at ?? null) ? $latest->last_tick_at : '';
            $err = $latestErr !== '' ? " error={$latestErr}" : '';
            $tick = $latestTick !== '' ? " last_tick={$latestTick}" : ' no_heartbeat';
            $unhealthy[] = "{$kind->value}={$status->value}({$tick}{$err})";
        }

        if ($unhealthy === []) {
            return [];
        }

        return [
            'daemon_unhealthy' => "Нездоровые демоны Process Core (live_window={$liveSeconds}с): "
                .implode(', ', $unhealthy)
                .'. Проверьте контейнеры process-* и php artisan process:daemon <kind> --health -v',
        ];
    }
}
