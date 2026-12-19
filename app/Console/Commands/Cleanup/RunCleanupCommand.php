<?php

declare(strict_types=1);

namespace App\Console\Commands\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupRegistry;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cleanup:run', description: 'Проверить или применить политики очистки')]
#[Signature('cleanup:run {--handler=* : Ключ обработчика} {--except-outbox : Общая группа без process.outbox} {--dry-run : Предпросмотр по умолчанию} {--apply : Применить изменения} {--due : Соблюдать интервал} {--limit= : Уменьшить размер партии}')]
final class RunCleanupCommand extends Command
{
    public function handle(CleanupPipeline $pipeline, CleanupRegistry $registry): int
    {
        $apply = $this->option('apply') === true;
        $only = $this->option('handler');
        $limit = $this->option('limit') === null ? null : filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (($apply && $this->option('dry-run')) || $limit === false || in_array(null, $only, true) || array_diff($only, $registry->keys()) !== []) {
            $this->error('Проверьте --handler, --limit и совместимость --apply с --dry-run.');

            return self::INVALID;
        }

        if ($this->option('except-outbox')) {
            if ($only !== []) {
                return self::INVALID;
            }
            $only = array_diff($registry->keys(), [CleanupHandlerKey::ProcessOutbox->value]);
            if ($only === []) {
                return self::SUCCESS;
            }
        }

        $exit = self::SUCCESS;
        foreach ($pipeline->run(array_values(array_filter($only, 'is_string')), ! $apply, $this->option('due') === true, $limit) as $key => $result) {
            $this->line(($apply ? 'apply' : 'dry-run')." {$key} {$result->status()} eligible={$result->eligible} deleted={$result->deleted} archived={$result->archived} failed={$result->failed} {$result->reason}");
            if ($result->failed > 0) {
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
