<?php

declare(strict_types=1);

namespace App\Console\Commands\Cleanup;

use App\Repositories\Cleanup\OperationalRetentionRepository;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupRegistry;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'ops:retention', description: 'Проверить, применить или измерить TTL-очистку операционных таблиц через CleanupPipeline')]
#[Signature('ops:retention {--dry-run : Предпросмотр без удаления (по умолчанию)} {--apply : Применить батч-очистку} {--table=* : Ограничить операционной таблицей} {--metrics : Вывести метрики retention в JSON} {--due : Соблюдать интервал расписания} {--limit= : Уменьшить размер партии}')]
final class OpsRetentionCommand extends Command
{
    public function handle(
        CleanupPipeline $pipeline,
        CleanupRegistry $registry,
        OperationalRetentionRepository $repository,
    ): int {
        $apply = $this->option('apply') === true;
        $dryRunFlag = $this->option('dry-run') === true;
        $metricsOnly = $this->option('metrics') === true && ! $apply && ! $dryRunFlag;
        $requestedTables = $this->option('table');
        $rawLimit = $this->option('limit');
        $limit = $rawLimit === null ? null : filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $tableMap = $registry->operationalTables();
        if (($apply && $dryRunFlag) || $limit === false || in_array(null, $requestedTables, true)) {
            $this->error('Проверьте --table, --limit и совместимость --apply с --dry-run.');

            return self::INVALID;
        }

        /** @var list<string> $tables */
        $tables = $requestedTables === []
            ? array_keys($tableMap)
            : array_values(array_unique(array_filter($requestedTables, 'is_string')));

        if (array_diff($tables, array_keys($tableMap)) !== []) {
            $this->error('Неизвестная таблица retention. Доступны: '.implode(', ', array_keys($tableMap)));

            return self::INVALID;
        }

        if ($metricsOnly) {
            $this->line(json_encode($repository->collectMetrics($tables), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $handlerKeys = array_map(
            static fn (string $table): string => $tableMap[$table],
            $tables,
        );
        $results = $pipeline->run($handlerKeys, dryRun: ! $apply, due: $this->option('due') === true, limit: $limit);
        $metrics = $repository->collectMetrics($tables);

        $exit = self::SUCCESS;
        $mode = $apply ? 'apply' : 'dry-run';
        foreach ($tables as $table) {
            $handlerKey = $tableMap[$table];
            $result = $results[$handlerKey];
            $metric = $metrics[$table];
            $saturated = $metric['saturated'] ? 'true' : 'false';
            $suffix = $result->reason === null ? '' : " {$result->reason}";
            $this->line(
                "{$mode} {$table} {$handlerKey} {$result->status()} eligible={$result->eligible} deleted={$result->deleted} failed={$result->failed}"
                ." lag_seconds={$metric['lag_seconds']} saturated={$saturated} oldest_row_age_seconds={$metric['oldest_row_age_seconds']} table_bytes={$metric['table_bytes']}{$suffix}"
            );
            if ($result->failed > 0) {
                $exit = self::FAILURE;
            }
        }

        if ($this->option('metrics') === true) {
            $this->line(json_encode($metrics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }

        return $exit;
    }
}
