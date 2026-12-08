<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Platform\Platform;
use App\Services\Procurement\Acquisition\Diagnostics\AdapterDiagnosticRunner;
use App\Services\Procurement\Health\PlatformHealthChecker;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Proxyma\Infrastructure\Database\PackageSchema;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Запускает healthcheck-проверки площадки по штатным данным')]
#[AsCommand(name: 'process:diagnose')]
#[Signature('process:diagnose
        {platform : Код площадки}
        {--kind= : Одна проверка: card_parse, listing_shape, estimate_fields или listing_filter}
        {--dry-run : Не записывать историю пассивных проверок}
        {--adapter= : Полная проверка контракта listing или detail без ingestion}
        {--crawler-id= : Профиль для проверки listing}
        {--procurement-id= : Закупка для проверки detail}
        {--release-input : Создать новый audited Process intent для failed_item карточки}
        {--reset-version= : Ожидаемая state_version для явного снятия adapter hold}
        {--actor-id= : Оператор с правом управления состоянием источника}
        {--reason= : Причина ручного восстановления}
        {--proxy-budgets : Показать бюджеты прокси, профили стадий и фактическую нагрузку за 5/60 минут}')]
final class ProcessDiagnoseCommand extends Command
{
    public function __construct(
        private readonly PlatformHealthChecker $checker,
        private readonly ?AdapterDiagnosticRunner $adapterRunner = null,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ((bool) $this->option('proxy-budgets')) {
            return $this->diagnoseProxyBudgets((string) $this->argument('platform'));
        }
        if ($this->option('adapter') !== null) {
            try {
                $report = ($this->adapterRunner ?? app(AdapterDiagnosticRunner::class))->diagnose(
                    (string) $this->argument('platform'), $this->option('adapter'), (bool) $this->option('dry-run'),
                    $this->option('crawler-id'), $this->option('procurement-id'), (bool) $this->option('release-input'),
                    $this->option('reset-version'), $this->option('actor-id'), $this->option('reason'),
                );
            } catch (\Throwable $exception) {
                $this->error('Контракт адаптера не принят: '.$exception->getMessage());

                return self::FAILURE;
            }
            if ($report['reset_info'] !== null) {
                $this->info($report['reset_info']);
            }
            if ($report['level'] !== null && $report['message'] !== null) {
                $this->{$report['level']}($report['message']);
            }

            return $report['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $platformOption = (string) $this->argument('platform');
        if ($platformOption === '') {
            $this->error('Код площадки должен быть непустой строкой.');

            return self::INVALID;
        }
        $kind = $this->option('kind');
        $checkKind = null;
        if (is_string($kind) && $kind !== '') {
            $checkKind = PlatformCheckKind::tryFrom($kind);
            if ($checkKind === null) {
                $allowed = implode(', ', array_map(static fn (PlatformCheckKind $k): string => $k->value, PlatformCheckKind::cases()));
                $this->error("Неизвестный --kind={$kind}. Допустимо: {$allowed}.");

                return self::INVALID;
            }
        }

        try {
            $platform = Platform::query()->where('code', $platformOption)->first();
            if ($platform === null) {
                $this->error("Площадка '{$platformOption}' не найдена в prc_platforms.");

                return self::FAILURE;
            }
            $to = now();
            $windowHours = config('process.diagnostics.window_hours');
            if (! is_int($windowHours) || $windowHours <= 0) {
                throw new \UnexpectedValueException('process.diagnostics.window_hours must be a positive integer.');
            }
            $results = $this->checker->run($platform, $to->copy()->subHours($windowHours), $to, $checkKind, (bool) $this->option('dry-run'));
        } catch (\Throwable $exception) {
            $this->warn("Healthcheck не выполнен: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $hasBroken = false;
        foreach ($results as $result) {
            $line = "{$result->kind->value}: {$result->verdict->value}; {$result->message}";
            if ($result->verdict === PlatformCheckVerdict::Broken) {
                $hasBroken = true;
                $this->error($line);
            } elseif ($result->verdict === PlatformCheckVerdict::Ok) {
                $this->info($line);
            } else {
                $this->warn($line);
            }
        }

        return $hasBroken ? self::FAILURE : self::SUCCESS;
    }

    private function diagnoseProxyBudgets(string $platformCode): int
    {
        try {
            $definition = app(PlatformRegistry::class)->get(new PlatformCode($platformCode));
        } catch (\Throwable $exception) {
            $this->error('Не удалось загрузить конфигурацию площадки: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! Schema::hasTable(PackageSchema::table('budgets'))) {
            $this->error('Таблицы Proxyma не инициализированы.');

            return self::FAILURE;
        }

        $rows = DB::table(PackageSchema::table('budgets'))->where('tenant_key', 'system')
            ->orderBy('scope_key')->limit(100)->get(['scope_key', 'emission_interval_us', 'burst', 'max_inflight', 'cooldown_until']);
        $this->table(['Scope', 'Interval µs', 'Burst', 'Max inflight', 'Cooldown'],
            $rows->map(static fn ($row): array => array_values((array) $row))->all());

        if (Schema::hasTable(PackageSchema::table('route_profiles')) && Schema::hasTable(PackageSchema::table('route_profile_members')) && Schema::hasTable(PackageSchema::table('routes'))) {
            $profileKeys = array_values(array_unique(array_filter(array_map(
                static fn (StageCode $stage): ?string => $definition->stageRouteProfileKey($stage),
                [StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh],
            ))));
            if ($profileKeys !== []) {
                $profileRows = [];
                foreach ($profileKeys as $key) {
                    $profileId = DB::table(PackageSchema::table('route_profiles'))
                        ->where('tenant_key', 'system')
                        ->where('profile_key', $key)
                        ->whereNull('retired_at')
                        ->value('id');
                    $activeMembers = is_string($profileId)
                        ? DB::table(PackageSchema::table('route_profile_members').' as m')
                            ->join(PackageSchema::table('routes').' as r', 'r.id', '=', 'm.route_id')
                            ->where('m.tenant_key', 'system')
                            ->where('m.profile_id', $profileId)
                            ->whereNull('r.retired_at')
                            ->where('r.enabled', true)
                            ->count()
                        : 0;
                    $profileRows[] = [$key, is_string($profileId) ? 'present' : 'missing', $activeMembers];
                }
                $this->table(['Stage profile', 'Status', 'Active routes'], $profileRows);
            }
        }

        if (Schema::hasTable(PackageSchema::table('route_health'))) {
            $unhealthy = DB::table(PackageSchema::table('route_health'))
                ->where('tenant_key', 'system')
                ->whereIn('state', ['open', 'half_open'])
                ->orderBy('route_id')
                ->limit(50)
                ->get(['route_id', 'state', 'reason_code', 'open_until']);
            if ($unhealthy->isNotEmpty()) {
                $this->table(
                    ['Route ID', 'Health', 'Reason', 'Open until'],
                    $unhealthy->map(static fn ($row): array => [$row->route_id, $row->state, $row->reason_code ?? '—', $row->open_until ?? '—'])->all(),
                );
            }
        }

        $attemptsTable = PackageSchema::table('attempts');
        if (Schema::hasTable($attemptsTable)) {
            $load = DB::selectOne("
                SELECT
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes') AS req_5m,
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes' AND (result_summary->>'status')::integer = 403) AS http_403_5m,
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes' AND (result_summary->>'status')::integer = 429) AS http_429_5m,
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes') AS req_60m,
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes' AND (result_summary->>'status')::integer = 403) AS http_403_60m,
                    COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes' AND (result_summary->>'status')::integer = 429) AS http_429_60m
                FROM {$attemptsTable}
                WHERE tenant_key = 'system'
                  AND completed_at >= clock_timestamp() - interval '60 minutes'
            ");
            if (is_object($load)) {
                $toInt = static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
                $this->line(sprintf(
                    'Traffic load: 5m=%d (403=%d, 429=%d) | 60m=%d (403=%d, 429=%d)',
                    $toInt($load->req_5m ?? 0),
                    $toInt($load->http_403_5m ?? 0),
                    $toInt($load->http_429_5m ?? 0),
                    $toInt($load->req_60m ?? 0),
                    $toInt($load->http_403_60m ?? 0),
                    $toInt($load->http_429_60m ?? 0),
                ));
            }
        }

        $this->info('Network authority: Proxyma. Archive: explicit historical request reader.');

        return self::SUCCESS;
    }
}
