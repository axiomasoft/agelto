<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Crawler\AdapterDiagnosticRepository;
use App\Repositories\Procurement\Proxy\ProxyDiagnosticsRepository;
use App\Services\Procurement\Acquisition\Diagnostics\AdapterDiagnosticRunner;
use App\Services\Procurement\Health\PlatformHealthChecker;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Diagnostics\WorkChainDiagnostics;
use App\Support\Telemetry\TraceId;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * @phpstan-import-type ChainReport from WorkChainDiagnostics
 * @phpstan-import-type ChainNode from WorkChainDiagnostics
 * @phpstan-import-type ChainLlmCall from WorkChainDiagnostics
 */
#[Description('Запускает healthcheck-проверки площадки и графовую диагностику цепочек обработки')]
#[AsCommand(name: 'process:diagnose')]
#[Signature('process:diagnose
        {platform? : Код площадки}
        {--kind= : Одна проверка: card_parse, listing_shape, estimate_fields или listing_filter}
        {--dry-run : Не записывать историю пассивных проверок}
        {--adapter= : Полная проверка контракта listing или detail без ingestion}
        {--crawler-id= : Профиль для проверки listing}
        {--procurement-id= : Закупка для проверки detail или --chain}
        {--release-input : Создать новый audited Process intent для failed_item карточки}
        {--reset-version= : Ожидаемая state_version для явного снятия adapter hold}
        {--actor-id= : Оператор с правом управления состоянием источника}
        {--reason= : Причина ручного восстановления}
        {--proxy-budgets : Показать бюджеты прокси, профили стадий и фактическую нагрузку за 5/60 минут}
        {--work-id= : Диагностировать цепочку обработки по UUID работы (prc_process_work.id)}
        {--trace-id= : Диагностировать цепочку обработки по 32-hex trace_id}
        {--chain : Диагностировать полную цепочку обработки закупки (требует --procurement-id=)}
        {--json : Вывести диагностику цепочки в JSON}')]
final class ProcessDiagnoseCommand extends Command
{
    public function __construct(
        private readonly PlatformHealthChecker $checker,
        private readonly ?AdapterDiagnosticRunner $adapterRunner = null,
        private readonly AdapterDiagnosticRepository $adapters = new AdapterDiagnosticRepository,
        private readonly ProxyDiagnosticsRepository $diagnostics = new ProxyDiagnosticsRepository,
        private readonly ?WorkChainDiagnostics $chainDiagnostics = null,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $workIdOption = $this->option('work-id');
        $traceIdOption = $this->option('trace-id');
        $chainOption = (bool) $this->option('chain');
        $jsonOption = (bool) $this->option('json');

        $hasWorkId = $workIdOption !== null;
        $hasTraceId = $traceIdOption !== null;
        $chainModeCount = ($hasWorkId ? 1 : 0) + ($hasTraceId ? 1 : 0) + ($chainOption ? 1 : 0);

        if ($chainModeCount > 1) {
            $this->error('Опции --work-id, --trace-id и --chain взаимоисключающие.');

            return self::INVALID;
        }

        if ($chainModeCount === 1) {
            return $this->handleChainDiagnostics(
                $hasWorkId ? $workIdOption : null,
                $hasTraceId ? $traceIdOption : null,
                $chainOption,
                $jsonOption,
            );
        }

        if ($jsonOption) {
            $this->error('Опция --json поддерживается только в режиме цепочки (--work-id, --trace-id или --chain).');

            return self::INVALID;
        }

        $platformOption = trim((string) ($this->argument('platform') ?? ''));
        if ($platformOption === '') {
            $this->error('Код площадки обязателен в обычном режиме.');

            return self::INVALID;
        }

        if ((bool) $this->option('proxy-budgets')) {
            return $this->diagnoseProxyBudgets($platformOption);
        }
        if ($this->option('adapter') !== null) {
            try {
                $report = ($this->adapterRunner ?? app(AdapterDiagnosticRunner::class))->diagnose(
                    $platformOption, $this->option('adapter'), (bool) $this->option('dry-run'),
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
            $platform = $this->adapters->findPlatform($platformOption);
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

        $rows = $this->diagnostics->systemBudgets();
        $this->table(['Scope', 'Interval µs', 'Burst', 'Max inflight', 'Cooldown'],
            $rows->map(static fn ($row): array => array_values((array) $row))->all());

        $profileKeys = array_values(array_unique(array_filter(array_map(
            static fn (StageCode $stage): ?string => $definition->stageRouteProfileKey($stage),
            [StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh],
        ))));
        if ($profileKeys !== []) {
            $profileRows = [];
            foreach ($profileKeys as $key) {
                $profileId = $this->diagnostics->activeProfileId($key);
                $activeMembers = is_string($profileId)
                    ? $this->diagnostics->enabledMembers($profileId)
                    : 0;
                $profileRows[] = [$key, is_string($profileId) ? 'present' : 'missing', $activeMembers];
            }
            $this->table(['Stage profile', 'Status', 'Active routes'], $profileRows);
        }

        $unhealthy = $this->diagnostics->unhealthyRoutes();
        if ($unhealthy->isNotEmpty()) {
            $this->table(
                ['Route ID', 'Health', 'Reason', 'Open until'],
                $unhealthy->map(static fn ($row): array => [$row->route_id, $row->state, $row->reason_code ?? '—', $row->open_until ?? '—'])->all(),
            );
        }

        $load = $this->diagnostics->attemptLoad();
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

        $this->info('Network authority: Proxyma. Archive: explicit historical request reader.');

        return self::SUCCESS;
    }

    private function handleChainDiagnostics(
        mixed $workIdOption,
        mixed $traceIdOption,
        bool $chainOption,
        bool $jsonOption,
    ): int {
        $forbiddenValueOptions = ['adapter', 'kind', 'crawler-id', 'reset-version', 'actor-id', 'reason'];
        foreach ($forbiddenValueOptions as $option) {
            if ($this->option($option) !== null) {
                $this->error("Опция --{$option} запрещена в режиме диагностики цепочки.");

                return self::INVALID;
            }
        }

        foreach (['proxy-budgets', 'dry-run', 'release-input'] as $flag) {
            if ((bool) $this->option($flag)) {
                $this->error("Флаг --{$flag} запрещён в режиме диагностики цепочки.");

                return self::INVALID;
            }
        }

        $diagnostics = $this->chainDiagnostics ?? app(WorkChainDiagnostics::class);

        if ($workIdOption !== null) {
            if (! is_string($workIdOption) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $workIdOption) !== 1) {
                $this->error('Опция --work-id должна быть валидным UUID.');

                return self::INVALID;
            }
            $report = $diagnostics->diagnoseWork($workIdOption);
        } elseif ($traceIdOption !== null) {
            $normalizedTrace = TraceId::normalize($traceIdOption);
            if ($normalizedTrace === null) {
                $this->error('Опция --trace-id должна быть валидным 32-hex trace_id или UUID.');

                return self::INVALID;
            }
            $report = $diagnostics->diagnoseTrace($normalizedTrace);
        } elseif ($chainOption) {
            $procurementRaw = $this->option('procurement-id');
            $procurementId = is_string($procurementRaw) && preg_match('/^[1-9]\d*$/D', $procurementRaw) === 1
                ? (int) $procurementRaw
                : 0;

            if ($procurementId <= 0) {
                $this->error('Режим --chain требует положительный --procurement-id.');

                return self::INVALID;
            }

            $platformArg = $this->argument('platform');
            $platformCode = is_string($platformArg) && trim($platformArg) !== '' ? trim($platformArg) : null;
            $report = $diagnostics->diagnoseProcurement($procurementId, $platformCode);
        } else {
            return self::INVALID;
        }

        if ($report === null) {
            $this->error('Цепочка обработки не найдена.');

            return self::FAILURE;
        }

        if ($jsonOption) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->renderChainReport($report);

        return self::SUCCESS;
    }

    /** @param ChainReport $report */
    private function renderChainReport(array $report): void
    {
        $this->info('trace_id: '.$report['primary_trace_id']);
        if (count($report['trace_ids']) > 1) {
            $this->line('trace_ids: '.implode(', ', $report['trace_ids']));
        }
        $this->line('works_count: '.$report['works_count']);
        $this->line('Цепочка этапов:');

        /** @var array<string, ChainNode> $nodesById */
        $nodesById = [];
        /** @var array<string, list<string>> $childrenByParent */
        $childrenByParent = [];
        foreach ($report['nodes'] as $node) {
            $nodesById[$node['work_id']] = $node;
        }

        $roots = [];
        foreach ($report['nodes'] as $node) {
            $workId = $node['work_id'];
            $parentId = $node['parent_work_id'];
            if ($parentId !== null && isset($nodesById[$parentId])) {
                $childrenByParent[$parentId][] = $workId;
            } else {
                $roots[] = $workId;
            }
        }

        $visited = [];
        $renderNode = function (string $workId, int $depth) use (&$renderNode, &$visited, $nodesById, $childrenByParent): void {
            if (isset($visited[$workId]) || ! isset($nodesById[$workId])) {
                return;
            }
            $visited[$workId] = true;
            $node = $nodesById[$workId];
            $indent = str_repeat('  ', $depth);

            $meta = [];
            if ($node['reason_code'] !== null) {
                $meta[] = 'reason='.$node['reason_code'];
            }
            if ($node['error_code'] !== null) {
                $meta[] = 'error='.$node['error_code'];
            }
            if ($node['failure_code'] !== null) {
                $meta[] = 'failure_code='.$node['failure_code'];
            }
            if ($node['failure_recovery'] !== null) {
                $meta[] = 'failure_recovery='.$node['failure_recovery'];
            }
            if ($node['quarantine_tier'] !== null) {
                $meta[] = 'quarantine='.$node['quarantine_tier'];
            }
            if ($node['is_operational_wait']) {
                $meta[] = 'operational_wait';
            }

            $suffix = $meta !== [] ? ' ('.implode(', ', $meta).')' : '';
            $this->line(sprintf('%s- [%s] %s: %s%s', $indent, $node['stage'], $workId, $node['state'], $suffix));

            if ($node['next_action'] !== null) {
                $this->line($indent.'  next_action: '.$node['next_action']);
            }
            if (is_string($node['diagnostics_rel_path'] ?? null) && $node['diagnostics_rel_path'] !== '') {
                $this->line($indent.'  diagnostics_rel_path: '.$node['diagnostics_rel_path']);
            }

            foreach ($node['browsehub_tasks'] as $task) {
                $this->line(sprintf(
                    '%s  browsehub: task_id=%s kind=%s active=%s status=%s tier=%s attempts=%d error=%s%s',
                    $indent,
                    $task['task_id'],
                    $task['task_kind'],
                    $task['is_active'] ? 'true' : 'false',
                    $task['status'],
                    $task['transport_tier'] ?? '—',
                    $task['attempts'],
                    $task['error_code'] ?? '—',
                    $task['error_detail'] !== null ? ' detail='.$task['error_detail'] : '',
                ));
            }

            foreach ($this->extractLlmCalls($node) as $call) {
                $this->line(sprintf(
                    '%s  llm_call: id=%s model=%s surface=%s http=%s outcome=%s failure=%s timeout=%s finish=%s',
                    $indent,
                    $call['physical_call_id'],
                    $call['model'],
                    $call['api_surface'],
                    $call['http_status'] !== null ? (string) $call['http_status'] : '—',
                    $call['outcome'] ?? '—',
                    $call['failure_code'] ?? '—',
                    $call['timeout_phase'] ?? '—',
                    $call['finish_reason'] ?? '—',
                ));
            }

            foreach ($childrenByParent[$workId] ?? [] as $childId) {
                $renderNode($childId, $depth + 1);
            }
        };

        foreach ($roots as $rootId) {
            $renderNode($rootId, 0);
        }
        foreach (array_keys($nodesById) as $workId) {
            if (! isset($visited[$workId])) {
                $renderNode($workId, 0);
            }
        }

        $this->line('Root cause:');
        if ($report['root_causes'] === []) {
            $this->info('  Активных первопричин отказа не обнаружено.');

            return;
        }

        foreach ($report['root_causes'] as $cause) {
            $this->error(sprintf(
                '  - [%s] work_id=%s state=%s failure_code=%s failure_node=%s failure_recovery=%s error_code=%s',
                $cause['stage'],
                $cause['work_id'],
                $cause['state'],
                $cause['failure_code'] ?? '—',
                $cause['failure_node'] ?? '—',
                $cause['failure_recovery'] ?? '—',
                $cause['error_code'] ?? '—',
            ));
            $this->line('    summary: '.$cause['summary']);
            if ($cause['next_action'] !== null) {
                $this->line('    next_action: '.$cause['next_action']);
            }
            if ($cause['browsehub_error_code'] !== null) {
                $this->line('    browsehub_error_code: '.$cause['browsehub_error_code']);
            }
            if ($cause['llm_failure_code'] !== null) {
                $this->line('    llm_failure_code: '.$cause['llm_failure_code']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<ChainLlmCall>
     */
    private function extractLlmCalls(array $node): array
    {
        $calls = $node[WorkChainDiagnostics::LLM_CALLS_KEY] ?? null;
        if (! is_array($calls)) {
            return [];
        }

        /** @var list<ChainLlmCall> $calls */
        return $calls;
    }
}
