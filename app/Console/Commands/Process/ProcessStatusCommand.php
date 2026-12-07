<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Projection\PlatformMetricsReadRepository;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:status')]
#[Signature('process:status {--platform= : Registered platform code}')]
final class ProcessStatusCommand extends Command
{
    protected $description = 'Read platform coverage and replayable process metrics without executing work';

    public function handle(PlatformRegistry $platforms, PlatformMetricsReadRepository $metrics, DaemonReadiness $daemons): int
    {
        $filter = $this->option('platform');
        try {
            $definitions = is_string($filter) && $filter !== ''
                ? [$platforms->get(new PlatformCode($filter))] : $platforms->all();
        } catch (\InvalidArgumentException $failure) {
            $this->error($failure->getMessage());

            return self::INVALID;
        }
        foreach ($definitions as $definition) {
            $snapshot = $metrics->read($definition->code);
            $this->info($definition->code->value.' measured_at='.$snapshot->measuredAt->value->format(DATE_ATOM));
            $control = $snapshot->acquisitionControl;
            $this->line('acquisition_control='.($control === null ? 'unknown' : $control->value)
                .($snapshot->pausedScopes === [] ? '' : ': '.implode(', ', $snapshot->pausedScopes)));
            $this->printDocumentsControl($definition->code);
            $this->line('covered_through='.($snapshot->coveredThrough ?? 'unknown'));
            $this->line('acquisition_watermark_lag_seconds='.$snapshot->acquisitionWatermarkLag->label());
            $this->line('listing_closed_complete_ratio='.$snapshot->listingClosedCompleteRatio->label());
            $this->line('closed_partitions='.$snapshot->closedPartitions.' collecting_partitions='.$snapshot->collectingPartitions);
            $this->line('projection_lag_seconds='.$snapshot->projectionLag->label());
            $this->line('detail_due_lag_seconds='.$snapshot->detailDueLag->label());
            $this->line('status_refresh_due_lag_seconds='.$snapshot->statusRefreshDueLag->label());
            $projection = $snapshot->projection;
            $this->line('projection_mode='.($projection === null ? 'unknown' : $projection->mode->value)
                .' generation='.($projection === null ? 'unknown' : (string) $projection->activeGeneration));
            foreach ($snapshot->counters as $counter) {
                $this->line($counter->metricKey.' '.$counter->dimensionKey.' '.$counter->value);
            }
            if ($snapshot->counters === []) {
                $this->line('counters=unknown (no_data)');
            }
            foreach ($snapshot->workCounts as $work) {
                $this->line('work_'.$work->state->value.' stage='.$work->stage->value
                    .' reason='.($work->reason === null ? 'none' : $work->reason->value).' count='.$work->count);
            }
        }
        $this->printRuntimeBlockers($daemons);

        return self::SUCCESS;
    }

    private function printDocumentsControl(PlatformCode $platform): void
    {
        if (! Schema::hasTable('prc_control_scopes')) {
            return;
        }
        $paused = DB::table('prc_control_scopes')
            ->where('desired_mode', 'paused')
            ->where(static function (Builder $query) use ($platform): void {
                $query->where('scope_key', 'system')
                    ->orWhere('scope_key', 'documents')
                    ->orWhere('scope_key', 'like', 'documents:stage:%')
                    ->orWhere('scope_key', 'documents:platform:'.$platform->value);
            })
            ->orderBy('scope_key')
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->values()
            ->all();
        if ($paused !== []) {
            $this->line('documents_control=paused: '.implode(', ', $paused));
        }
    }

    private function printRuntimeBlockers(DaemonReadiness $daemons): void
    {
        if (Schema::hasTable('prc_process_daemon_heartbeats') && DB::table('prc_process_daemon_heartbeats')->exists()) {
            $parts = [];
            foreach (DaemonKind::activeKinds() as $kind) {
                $status = $daemons->of($kind);
                $err = '';
                if ($status->value !== 'healthy') {
                    $code = DB::table('prc_process_daemon_heartbeats')
                        ->where('daemon', $kind->value)
                        ->orderByDesc('last_tick_at')
                        ->value('last_error_code');
                    if (is_string($code) && $code !== '') {
                        $err = "({$code})";
                    }
                }
                $parts[] = "{$kind->value}:{$status->value}{$err}";
            }
            $this->line('daemons='.implode(' ', $parts));
        }

        if (Schema::hasTable('prc_process_handler_holds')) {
            $holds = DB::table('prc_process_handler_holds')
                ->where('state', 'held')
                ->orderBy('stage')
                ->get(['stage', 'handler_version'])
                ->map(static function (object $row): string {
                    $stageKey = is_string($row->stage ?? null) ? $row->stage : 'unknown';
                    $ver = is_string($row->handler_version ?? null) ? $row->handler_version : 'unknown';

                    return "{$stageKey}@{$ver}";
                })
                ->all();
            if ($holds !== []) {
                $this->line('handler_holds='.implode(', ', $holds));
            }
        }

        if (Schema::hasTable('prc_process_incidents')) {
            $openIncidents = DB::table('prc_process_incidents')->where('state', 'open')->count();
            if ($openIncidents > 0) {
                $this->line('open_incidents='.$openIncidents);
            }
        }
    }
}
