<?php

declare(strict_types=1);

namespace App\Console\Commands\Ops;

use App\Repositories\Ops\InstallationRepository;
use App\Services\Ops\Delivery\DeliverOpsNotifications;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'ops:deliver')]
final class OpsDeliverCommand extends Command
{
    protected $signature = 'ops:deliver {--limit=50} {--json}';

    protected $description = 'Отправить готовые уведомления Ops за один проход';

    public function handle(DeliverOpsNotifications $deliveries, InstallationRepository $installation): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if (! is_int($limit) || ! $installation->canDeliver()) {
            $this->error('Проверьте схему Ops и лимит от 1 до 500.');

            return self::FAILURE;
        }

        $counts = $deliveries->run(app()->environment(), $limit);
        if ($this->option('json')) {
            $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
        } else {
            foreach ($counts as $outcome => $count) {
                $this->line("{$outcome}={$count}");
            }
        }

        return self::SUCCESS;
    }
}
