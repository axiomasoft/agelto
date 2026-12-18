<?php

declare(strict_types=1);

namespace App\Console\Commands\Ops;

use App\Services\Ops\Checks\PipelineBalance;
use App\Services\Ops\Checks\PipelineMeasurements;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\CheckSlots;
use App\Services\Ops\Data\Policy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'ops:pipeline-analytics')]
final class PipelineAnalyticsCommand extends Command
{
    protected $signature = 'ops:pipeline-analytics';

    protected $description = 'Снимок SLO без записи слотов, инцидентов и уведомлений';

    public function handle(PipelineBalance $balance, PipelineMeasurements $pipeline): int
    {
        $snapshot = DB::transaction(static function () use ($balance, $pipeline): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            DB::statement("SET LOCAL statement_timeout = '10s'");
            DB::statement("SET LOCAL lock_timeout = '200ms'");
            $at = CheckSlots::now();
            $checks = $balance->collect($at);
            $stages = array_column($checks, 'stage');
            foreach ($pipeline->holds(new Rules($at, new Policy)) as $hold) {
                if (in_array($hold->stage, $stages, true)) {
                    $checks[] = $hold;
                }
            }

            return ['timestamp' => $at->getTimestamp(), 'checks' => $checks];
        });
        $this->line(json_encode($snapshot, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
