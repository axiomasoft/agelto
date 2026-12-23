<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Repositories\Procurement\Intelligence\Ir\InspectionResults;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Сохраняет наблюдения ВОР, ТЗ или спецификации без публикации и загрузки документов.')]
#[AsCommand(name: 'intel:document:inspect')]
#[Signature('intel:document:inspect {--actor-id=} {--procurement-id=} {--version-id=} {--scope=}')]
final class InspectDocumentCommand extends Command
{
    public function handle(InspectionResults $results): int
    {
        $scope = $this->option('scope');
        if (! is_string($scope) || ! isset(InspectionResults::TABLES[$scope])) {
            return self::INVALID;
        }
        $ids = [];
        foreach (['actor-id', 'procurement-id', 'version-id'] as $name) {
            $id = filter_var($this->option($name), FILTER_VALIDATE_INT);
            if (! is_int($id) || $id < 1) {
                return self::INVALID;
            }
            $ids[] = $id;
        }
        try {
            $result = $results->run($ids[0], $ids[1], $ids[2], $scope);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Проверка остановлена. Проверьте доступ, паузы, версию и результаты предыдущей проверки.');

            return self::FAILURE;
        }
    }
}
