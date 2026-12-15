<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskRepository;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Execution\StageRegistry;

final readonly class ProcessLedgerInspector
{
    public const int CONTROL_OUTBOX_STALE_SECONDS = 300;

    public function __construct(
        private StageRegistry $stageRegistry,
        private DaemonReadiness $daemons,
        private DaemonPolicy $daemonPolicy,
        private ProcessLedgerReadRepository $diagnostics = new ProcessLedgerReadRepository,
        private ?BrowseHubTaskRepository $browseHubTasks = null,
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
    public function staleControlOutbox(int $thresholdSeconds = self::CONTROL_OUTBOX_STALE_SECONDS): array
    {
        $pushEnabled = (bool) config('browsehub.centrifugo.push_enabled', false)
            || (bool) config('services.desktop_centrifugo.push_enabled', false);

        if (! $pushEnabled) {
            return [];
        }

        $tasks = $this->browseHubTasks ?? app(BrowseHubTaskRepository::class);
        $backlog = $tasks->controlOutboxBacklog();

        if ($backlog['oldest_age_seconds'] === null || $backlog['pending_count'] === 0 || $backlog['oldest_age_seconds'] < $thresholdSeconds) {
            return [];
        }

        return [
            'stale_control_outbox' => sprintf(
                'Очередь bh_control_outbox не разбирается (oldest_age_seconds=%d, pending_count=%d, threshold=%dс; проверьте consumer Centrifugo)',
                $backlog['oldest_age_seconds'],
                $backlog['pending_count'],
                $thresholdSeconds,
            ),
        ];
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
            $activeVersion = $stageCode !== null ? $this->stageRegistry->handlerVersion($stageCode) : null;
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
                .'. Проверьте инциденты, выполните выкладку исправления и разблокируйте обработчик через php artisan process:control validate-handler',
        ];
    }

    /** @return array<string, string> */
    public function daemonHealth(): array
    {
        $snapshot = $this->daemons->snapshot();

        // На пустой тестовой БД без записей heartbeats не генерируем ложный шум.
        if (app()->environment('testing') && $snapshot === []) {
            return [];
        }

        $liveSeconds = $this->daemonPolicy->liveSeconds;
        $unhealthy = [];
        foreach (DaemonKind::activeKinds() as $kind) {
            $latest = $snapshot[$kind->value] ?? null;
            $status = $latest->health ?? DaemonHealth::Down;
            if ($status === DaemonHealth::Healthy) {
                continue;
            }
            $err = ($latest?->lastErrorCode !== null && $latest->lastErrorCode !== '') ? " error={$latest->lastErrorCode}" : '';
            $tick = $latest !== null ? " last_tick={$latest->lastTickAt}" : ' no_heartbeat';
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
