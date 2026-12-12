<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Execution\StageRegistry;

final readonly class ProcessLedgerInspector
{
    public function __construct(
        private ?StageRegistry $stageRegistry = null,
        private ?DaemonReadiness $daemons = null,
        private ?DaemonPolicy $daemonPolicy = null,
        private ProcessLedgerReadRepository $diagnostics = new ProcessLedgerReadRepository,
    ) {}

    /** @return array<string, string> */
    public function openIncidents(): array
    {
        $count = $this->diagnostics->openIncidents();

        if ($count === 0) {
            return [];
        }

        $top = $this->diagnostics->topIncidents();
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
        $count = $this->diagnostics->blocked();

        if ($count === 0) {
            return [];
        }

        $top = $this->diagnostics->topBlocked();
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
        $count = $this->diagnostics->staleOutbox();

        if ($count === 0) {
            return [];
        }

        return ['stale_outbox' => "Неопубликованных сообщений в outbox (>15мин): {$count}"];
    }

    /** @return array<string, string> */
    public function handlerHolds(): array
    {
        $active = [];
        foreach ($this->diagnostics->orderedHolds() as $row) {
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
        if ($this->daemons === null) {
            return [];
        }

        // На пустой тестовой БД без записей heartbeats не генерируем ложный шум.
        if (app()->environment('testing') && ! $this->diagnostics->hasHeartbeats()) {
            return [];
        }

        $liveSeconds = $this->daemonPolicy !== null ? $this->daemonPolicy->liveSeconds : 30;
        $unhealthy = [];
        foreach (DaemonKind::activeKinds() as $kind) {
            $status = $this->daemons->of($kind);
            if ($status === DaemonHealth::Healthy) {
                continue;
            }
            $latest = $this->diagnostics->latestHeartbeat($kind);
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
