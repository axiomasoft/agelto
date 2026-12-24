<?php

declare(strict_types=1);

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Telemetry\LogChannel;
use App\Notifications\PipelineAlert;
use App\Services\Health\ApplicationReadiness;
use App\Services\Ops\Data\Mode;
use App\Settings\OpsSupervisorSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('partitions:maintain')->hourly()->withoutOverlapping(60);
Schedule::call(ApplicationReadiness::recordSchedulerHeartbeat(...))->everyMinute();
Schedule::command('browsehub:legacy-observation --sample')->everyMinute()->onOneServer();

// `$hasTable` — ленивый schema-guard внутри `when()`, который не обращается к БД при загрузке
// `routes/console.php` (на `composer install`, `package:discover` и старт воркеров) и не роняет
// `schedule:work` при временном отказе БД: отказ кэшируется на тик и логируется один раз без сырого
// текста исключения (чтобы не раскрывать DSN/секреты).
$hasTable = (static function (): Closure {
    /** @var array<string, true> $unavailableConnections */
    $unavailableConnections = [];
    /** @var array<string, bool> $tableCache */
    $tableCache = [];

    return static function (string $table, ?string $connection = null) use (&$unavailableConnections, &$tableCache): bool {
        $connection ??= DB::getDefaultConnection();
        if (isset($unavailableConnections[$connection])) {
            return false;
        }
        $cacheKey = $connection.':'.$table;
        if (array_key_exists($cacheKey, $tableCache)) {
            return $tableCache[$cacheKey];
        }

        try {
            $exists = Schema::connection($connection)->hasTable($table);
            $tableCache[$cacheKey] = $exists;

            return $exists;
        } catch (Throwable $exception) {
            $unavailableConnections[$connection] = true;
            LogChannel::Alerts->warning('Планировщик: БД недоступна, задачи, зависящие от таблиц, пропущены.', [
                'error_code' => 'scheduler_schema_unavailable',
                'connection' => $connection,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    };
})();

Schedule::command('intel:ir:reconcile --pending --limit=50 --apply')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => config('intel.ir.enabled') === true && $hasTable('prc_document_version_runtime_states'));

Schedule::command('intel:partitions:ensure')
    ->daily()
    ->withoutOverlapping(60)
    ->when(static fn (): bool => $hasTable('intel_document_syntheses', 'intel'));

$opsEnabled = static function () use ($hasTable): bool {
    if (! $hasTable('prc_settings') || ! $hasTable('prc_ops_checks') || ! $hasTable('prc_ops_deliveries')) {
        return false;
    }

    try {
        $settings = new OpsSupervisorSettings;
        $settings->refresh();

        return in_array($settings->mode, [Mode::Shadow->value, Mode::Live->value], true);
    } catch (Throwable $exception) {
        LogChannel::Alerts->warning('Планировщик пропустил Ops из-за недоступных настроек.', [
            'exception_class' => $exception::class,
        ]);

        return false;
    }
};

Schedule::command('ops:supervise --due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2)
    ->runInBackground()
    ->when($opsEnabled);
Schedule::command('ops:deliver')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2)
    ->runInBackground()
    ->when($opsEnabled);

Schedule::command('process:schedule-acquisition')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_acquisition_schedules'));

// Delivery, recovery and document due production belong to durable daemons.
$cleanupReady = static fn (): bool => $hasTable('cleanup_handler_runs') && $hasTable('prc_settings');
Schedule::command('cleanup:run --handler='.CleanupHandlerKey::ProcessOutbox->value.' --due --apply')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(3)
    ->runInBackground()
    ->when($cleanupReady);
Schedule::command('cleanup:run --due --apply --except-outbox')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(3)
    ->runInBackground()
    ->when($cleanupReady);
Schedule::command('process:health-report')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_process_transitions'));
Schedule::command('process:diagnostics')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_process_transitions'));
Schedule::command('process:projection-checkpoint')
    ->hourly()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => $hasTable('prc_process_projection_checkpoints'));
Schedule::call(static fn (): int => app(PipelineAlert::class)->retryPendingResolved())
    ->name('pipeline-alerts-retry-resolved')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->when(static fn (): bool => $hasTable('prc_settings'));
Schedule::command('process:platform-readiness eis')
    ->weekly()
    ->withoutOverlapping(10)
    ->when(static fn (): bool => $hasTable('prc_platforms'));

// 1. Живая синхронизация каталога, статусов и квот 5h/7d из AgentHub:
Schedule::command('llm:agenthub:sync')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->when(static fn (): bool => $hasTable('llm_execution_targets'));

// 2. Сверка фактических расходов OpenAI (/v1/organization/costs):
Schedule::command('llm:billing:sync')
    ->hourly()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => $hasTable('llm_accounts'));

// 2.1. Дневная витрина стоимости и токенов LLM (llm_cost_daily):
Schedule::command('llm:cost:rollup-daily --days=2')
    ->daily()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => $hasTable('llm_cost_daily'));

// 3. Метрики Laravel Horizon:
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->withoutOverlapping(3);
