<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:representations:gc', description: 'Проверить срок хранения заменённых представлений и архивировать их метаданные')]
#[Signature('documents:representations:gc {--apply : Освободить ссылки} {--limit=100 : Размер партии}')]
final class DocumentRepresentationGcCommand extends Command
{
    public function handle(RepresentationRetentionRepository $repository): int
    {
        $apply = $this->option('apply') === true;
        $days = Config::get('documents.retention.representation_days');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (! is_int($days) || $days < 1 || $days > 36500 || $limit === false) {
            $this->error('Проверьте срок хранения от 1 до 36500 дней и размер партии от 1 до 1000.');

            return self::INVALID;
        }
        if ($apply && ! Config::boolean('documents.retention.representations_enabled')) {
            $this->error('Очистка представлений выключена.');

            return self::FAILURE;
        }
        $rows = $repository->candidates($days, $limit);
        $failed = $retired = 0;
        if ($apply) {
            foreach ($rows as $candidate) {
                try {
                    $retired += (int) $repository->retire($candidate, $days);
                } catch (\Throwable $failure) {
                    $failed++;
                    $this->error('Ошибка архивации представления '.$candidate->int('id').' ('.$failure::class.').');
                }
            }
        }
        $this->line(($apply ? 'apply' : 'dry-run').' eligible='.count($rows).' archived='.$retired.' failed='.$failed);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
