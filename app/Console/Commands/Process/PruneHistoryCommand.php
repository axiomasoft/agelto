<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Repositories\Procurement\Process\Projection\ProjectionCheckpointRepository;
use App\Repositories\Procurement\Process\Projection\ProjectionRepository;
use App\Repositories\Procurement\Process\Projection\TransitionStorage;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Projection\ProjectionRegistry;
use App\Services\Procurement\Process\Projection\RetentionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Ограниченная серия batch retention transition history. --dry-run считает кандидатов первого batch.
 * Maintenance rebuild откладывает текущий batch и завершает проход; повтор безопасен.
 * Каждый вывод сообщает полноту истории projectors: после prune rebuild недоступен (history_unavailable),
 * поэтому архив не выдаёт себя за полный.
 */
#[Description('Пакетно удаляет устаревшие transition events с подтверждёнными projections (--dry-run только считает)')]
#[AsCommand(name: 'process:prune-history')]
#[Signature('process:prune-history {--dry-run : только показать число кандидатов первого batch} {--max-batches=20 : максимальное число batch за запуск}')]
final class PruneHistoryCommand extends Command
{
    private const int TIME_BUDGET_NS = 30_000_000_000;

    public function handle(
        RetentionService $retention,
        ProjectionRegistry $registry,
        ProjectionRepository $projections,
        ProcessClock $clock,
        ProjectionCheckpointRepository $checkpoints,
    ): int {
        $maxBatches = filter_var($this->option('max-batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($maxBatches === false) {
            $this->error('--max-batches должен быть положительным целым числом.');

            return self::INVALID;
        }

        $now = $clock->dbNow()->value;
        if ($this->option('dry-run')) {
            $this->info('Кандидатов в этом batch: '.count($retention->candidates($now)).'.');
            $this->reportCompleteness($registry, $projections, $checkpoints);

            return self::SUCCESS;
        }

        if (! app(TransitionStorage::class)->allowsLegacyPrune()) {
            $this->error('Построчная очистка запрещена. Используйте partitions:maintain с проверкой checkpoint и холодного архива.');

            return self::FAILURE;
        }

        $deadline = $clock->monotonicNs() + self::TIME_BUDGET_NS;
        $pruned = 0;
        $ineligible = 0;
        // Revisit retained rows on the next run, not again on every page of this pass.
        $cursor = null;
        for ($batch = 0; $batch < $maxBatches && $clock->monotonicNs() < $deadline; $batch++) {
            $result = $retention->prune($now, $cursor);
            if ($result->deferredForMaintenance) {
                $this->warn('Rebuild в maintenance: batch отложен, ничего не удалено.');
                if ($batch === 0) {
                    $this->reportCompleteness($registry, $projections, $checkpoints);

                    return self::SUCCESS;
                }

                break;
            }
            $pruned += $result->pruned;
            $ineligible += $result->ineligible;
            if ($cursor === null) {
                break;
            }
        }
        $this->info("Удалено {$pruned}, оставлено до подтверждения projections {$ineligible}.");
        $this->reportCompleteness($registry, $projections, $checkpoints);

        return self::SUCCESS;
    }

    private function reportCompleteness(
        ProjectionRegistry $registry,
        ProjectionRepository $projections,
        ProjectionCheckpointRepository $checkpoints,
    ): void {
        $incompleteNoCheckpoint = [];
        $checkpointOnly = [];
        foreach (array_keys($registry->all()) as $key) {
            $state = $projections->state($key);
            if ($state === null || $state->historyComplete) {
                continue;
            }
            if ($checkpoints->latestCheckpoint($key) !== null) {
                $checkpointOnly[] = $key;
            } else {
                $incompleteNoCheckpoint[] = $key;
            }
        }
        if ($incompleteNoCheckpoint === [] && $checkpointOnly === []) {
            $this->info('История всех projectors полна: rebuild доступен.');

            return;
        }
        if ($checkpointOnly !== []) {
            $this->warn('Полная история с нуля архивирована, доступен rebuild от checkpoint: '.implode(', ', $checkpointOnly).'.');
        }
        if ($incompleteNoCheckpoint !== []) {
            $this->warn('История неполна, rebuild недоступен (history_unavailable): '.implode(', ', $incompleteNoCheckpoint).'.');
        }
    }
}
