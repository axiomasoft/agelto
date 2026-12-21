<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Services\Procurement\Process\Projection\ProjectionCheckpointer;
use App\Services\Procurement\Process\Projection\ProjectionRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Снимает неизменяемый checkpoint одного или всех зарегистрированных проекторов для закрытых окон
 * `(-inf, covered_until)` с соблюдением `safety_margin` (ADR 0012).
 */
#[Description('Снимает неизменяемый checkpoint проекций для закрытых окон переходов')]
#[AsCommand(name: 'process:projection-checkpoint')]
#[Signature('process:projection-checkpoint {projector? : projector_key (по умолчанию все зарегистрированные)} {--safety-margin=300 : Запас в секундах до clock_timestamp()} {--covered-until= : Явная верхняя граница окна (ISO-8601/timestamptz)}')]
final class ProjectionCheckpointCommand extends Command
{
    public function handle(ProjectionCheckpointer $checkpointer, ProjectionRegistry $registry): int
    {
        $projectorArg = $this->argument('projector');
        $allKeys = array_keys($registry->all());
        if (is_string($projectorArg) && $projectorArg !== '') {
            if (! in_array($projectorArg, $allKeys, strict: true)) {
                $this->error('Неизвестный projector. Допустимо: '.implode(', ', $allKeys).'.');

                return self::INVALID;
            }
            $targets = [$projectorArg];
        } else {
            $targets = $allKeys;
        }

        $safetyMargin = filter_var($this->option('safety-margin'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($safetyMargin === false) {
            $this->error('--safety-margin должен быть положительным целым числом секунд.');

            return self::INVALID;
        }

        $coveredUntilOption = $this->option('covered-until');
        $coveredUntil = null;
        if (is_string($coveredUntilOption) && $coveredUntilOption !== '') {
            try {
                new \DateTimeImmutable($coveredUntilOption);
            } catch (\Throwable) {
                $this->error('--covered-until должен быть корректной меткой времени (ISO-8601/timestamptz).');

                return self::INVALID;
            }
            $coveredUntil = $coveredUntilOption;
        }

        $refused = false;
        foreach ($targets as $key) {
            $result = $checkpointer->takeCheckpoint($key, $safetyMargin, $coveredUntil);
            if ($result['status'] === 'created' && $result['checkpoint'] !== null) {
                $cp = $result['checkpoint'];
                $this->info(sprintf(
                    'Checkpoint %s: generation %d, covered_until %s, событий %d, серий %d, digest %s.',
                    $key,
                    $cp['checkpoint_generation'],
                    $cp['covered_until'],
                    $cp['event_count'],
                    count($cp['totals']),
                    $cp['digest'],
                ));

                continue;
            }
            if ($result['status'] === 'noop' && $result['checkpoint'] !== null) {
                $cp = $result['checkpoint'];
                $this->line(sprintf(
                    'Checkpoint %s: уже покрыт generation %d (covered_until %s), повтор пропущен.',
                    $key,
                    $cp['checkpoint_generation'],
                    $cp['covered_until'],
                ));

                continue;
            }
            $refused = true;
            $this->warn(sprintf('Checkpoint %s отклонён: %s.', $key, $result['reason'] ?? 'unknown'));
        }

        return $refused ? self::FAILURE : self::SUCCESS;
    }
}
