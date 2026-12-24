<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Repositories\Procurement\Intelligence\Ir\WorkbookChecks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Проверяет суммы или кэш формул по сохранённым блокам XLSX. Выводит только счётчики.')]
#[AsCommand(name: 'intel:workbook:check')]
#[Signature('intel:workbook:check {--actor-id=} {--procurement-id=} {--version-id=} {--scope=} {--blocks=64}')]
final class CheckWorkbookCommand extends Command
{
    public function handle(WorkbookChecks $checks): int
    {
        $scope = $this->option('scope');
        $actor = filter_var($this->option('actor-id'), FILTER_VALIDATE_INT);
        $procurement = filter_var($this->option('procurement-id'), FILTER_VALIDATE_INT);
        $version = filter_var($this->option('version-id'), FILTER_VALIDATE_INT);
        $budget = filter_var($this->option('blocks'), FILTER_VALIDATE_INT);
        if (! in_array($scope, ['amount', 'formula'], true) || ! is_int($actor) || $actor < 1 || ! is_int($procurement) || $procurement < 1
            || ! is_int($version) || $version < 1 || ! is_int($budget) || $budget < 1 || $budget > 4096) {
            return self::INVALID;
        }
        try {
            $result = $checks->run($actor, $procurement, $version, $scope, $budget);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Проверка остановлена. Проверьте паузы, версию, квитанцию и наличие блоков.');

            return self::FAILURE;
        }
    }
}
