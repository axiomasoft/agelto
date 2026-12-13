<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:blobs:reconcile', description: 'Проверить оригиналы с неподтверждённым удалением')]
#[Signature('documents:blobs:reconcile {--id= : UUID объекта} {--generation= : Поколение удаления} {--confirm-stopped : Очистка выключена, обработчик и его запросы завершены}')]
final class ReconcileDocumentBlobsCommand extends Command
{
    public function handle(BlobRetentionRepository $repository, DocumentBlobEviction $eviction): int
    {
        $id = $this->option('id');
        $generation = filter_var($this->option('generation'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $confirm = $this->option('confirm-stopped') === true;
        if ($confirm && (! is_string($id) || $generation === false || Config::boolean('documents.retention.enabled'))) {
            $this->error('Для сверки остановите очистку и укажите --id и --generation из отчёта.');

            return self::FAILURE;
        }
        try {
            $tickets = $repository->uncertain(is_string($id) ? new ProcessUuid($id) : null);
            foreach ($tickets as $ticket) {
                $this->line("id={$ticket->blob->id->value} generation={$ticket->generation}");
                if ($confirm && $ticket->generation === $generation) {
                    $eviction->reconcileStopped($ticket);

                    return self::SUCCESS;
                }
            }
        } catch (\Throwable $error) {
            $this->error('Сверка не завершена ('.$error::class.').');

            return self::FAILURE;
        }
        if ($confirm) {
            $this->error('Ожидающее удаление с указанным поколением не найдено.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
