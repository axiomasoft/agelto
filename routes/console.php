<?php

declare(strict_types=1);

use App\Enums\Telemetry\LogChannel;
use App\Notifications\PipelineAlert;
use App\Services\Health\ApplicationReadiness;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Proxyma\Infrastructure\Database\PackageSchema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('partitions:maintain')->daily()->withoutOverlapping(60);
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
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    };
})();

Schedule::command('process:schedule-acquisition')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_acquisition_schedules'));

// Delivery, recovery and document due production belong to durable daemons.
Schedule::command('process:retention --batches=20')
    ->hourly()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => $hasTable('prc_process_transitions'));
Schedule::command('documents:representations:gc --apply --limit=100')
    ->hourly()
    ->withoutOverlapping(30)
    ->onOneServer()
    ->when(static fn (): bool => Config::boolean('documents.retention.representations_enabled'));
Schedule::command('documents:representations:gc --non-estimates --apply --limit=100')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->onOneServer()
    ->when(static fn (): bool => Config::boolean('documents.retention.enabled') && Config::boolean('documents.retention.representations_enabled'));
Schedule::command('documents:blobs:gc --apply --limit=100')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->onOneServer()
    ->when(static fn (): bool => Config::boolean('documents.retention.enabled'));
// Garbage collection of stale /pipeline-tmp/tool_ctl_* files.
Schedule::command('documents:purge-temp')
    ->hourly()
    ->withoutOverlapping(30);
Schedule::command('proxyma:prune')
    ->hourly()
    ->withoutOverlapping(30)
    ->when(static fn (): bool => $hasTable(table: PackageSchema::tables()['operations'], connection: Config::string('proxyma.connection')));
Schedule::command('process:health-report')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_process_transitions'));
Schedule::command('process:diagnostics')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->when(static fn (): bool => $hasTable('prc_process_transitions'));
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

// 3. Очистка истёкших файлов провайдеров + legacy Gemini 3/2.5 Explicit Cache:
Schedule::command('ai:caches prune')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->when(static fn (): bool => $hasTable('llm_file_assets') || $hasTable('llm_context_caches'));

// 4. Метрики Laravel Horizon:
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->withoutOverlapping(3);
