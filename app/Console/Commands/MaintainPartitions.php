<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Storage\PartitionMaintenanceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Premake и безопасное снятие (`DETACH PARTITION ... CONCURRENTLY` + `DROP` вне TX)
 * дневных и месячных партиций (`config('partitioning.tables')`).
 * Основной путь — `pg_partman` (`partman.run_maintenance()`) + app-level pre-DROP hooks;
 * если расширение недоступно — fallback через `PartitionRepository` и `PartitionCoverage`.
 */
#[Description('Premake и безопасное снятие (DETACH CONCURRENTLY) дневных и месячных партиций')]
#[AsCommand(name: 'partitions:maintain')]
#[Signature('partitions:maintain')]
final class MaintainPartitions extends Command
{
    public function handle(PartitionMaintenanceService $service = new PartitionMaintenanceService): int
    {
        if (! $service->acquireAdvisoryLock()) {
            $this->info('Обслуживание партиций уже выполняется другим процессом.');

            return self::SUCCESS;
        }

        try {
            if ($service->maintain()) {
                $this->info('Партиции обновлены через pg_partman (run_maintenance, вкл. retention-DROP по part_config).');

                return self::SUCCESS;
            }

            $this->info('pg_partman недоступен — партиции досозданы и просрочённые дропнуты fallback-командой.');

            return self::SUCCESS;
        } finally {
            $service->releaseAdvisoryLock();
        }
    }
}
