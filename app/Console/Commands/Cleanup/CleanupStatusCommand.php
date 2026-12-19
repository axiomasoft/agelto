<?php

declare(strict_types=1);

namespace App\Console\Commands\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Cleanup\CleanupSignals;
use App\Repositories\Cleanup\OutboxCleanup;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Cleanup\OutboxCatchUp;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cleanup:status', description: 'Показать последние попытки, успешные проходы и отставание очистки')]
final class CleanupStatusCommand extends Command
{
    public function handle(CleanupRegistry $registry, CleanupPolicyRepository $policies, CleanupSignals $signals, OutboxCleanup $outbox, OutboxCatchUp $catchUp, ProcessClock $clock): int
    {
        $now = $clock->dbNow()->value;
        $overrides = $policies->overrides();
        $report = [];
        $alarm = false;
        foreach (array_keys($registry->all()) as $key) {
            $policy = $policies->get($key, $overrides);
            $report[$key] = $signals->read($key, $policy, $now->getTimestamp()) + ['policy' => $policy->toArray()];
            $alarm = $alarm || $report[$key]['alarm'];
            if ($key === CleanupHandlerKey::ProcessOutbox->value) {
                $report[$key]['effective_batch'] = $catchUp->effective($policy, $now, true)->batch_limit;
                $report[$key]['outbox'] = $outbox->pressure($now, $policy->hours(), $policy->interval_minutes)
                    + $outbox->capacity($now, $policy->hours(), $policy->interval_minutes)
                    + ['incoming_day' => $outbox->incomingDay($now, $policy->hours())];
            }
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $alarm ? self::FAILURE : self::SUCCESS;
    }
}
