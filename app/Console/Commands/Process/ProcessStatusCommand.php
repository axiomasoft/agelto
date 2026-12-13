<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Diagnostics\ProcessLedgerReadRepository;
use App\Repositories\Procurement\Process\Projection\PlatformMetricsReadRepository;
use App\Repositories\Procurement\Proxy\ProxyPoolRepository;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:status')]
#[Signature('process:status {--platform= : Registered platform code}')]
final class ProcessStatusCommand extends Command
{
    protected $description = 'Read platform coverage and replayable process metrics without executing work';

    public function __construct(private readonly ProcessLedgerReadRepository $diagnostics)
    {
        parent::__construct();
    }

    public function handle(
        PlatformRegistry $platforms,
        PlatformMetricsReadRepository $metrics,
        DaemonReadiness $daemons,
        ProxyPoolRepository $proxies,
    ): int {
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
        foreach ($proxies->status() as $row) {
            $stage = $row->string('stage');
            $oldest = $row->int('oldest_seconds');
            $this->line("Ожидание прокси stage={$stage} priority=".ProxyPool::weight($stage)
                .' occupied='.$row->int('occupied').' waiting='.$row->int('waiting').' oldest_seconds='.$oldest
                .($oldest >= 300 ? ' Проверьте доступность прокси и профилей' : ''));
        }
        $this->printRuntimeBlockers($daemons);

        return self::SUCCESS;
    }

    private function printDocumentsControl(PlatformCode $platform): void
    {
        $paused = $this->diagnostics->pausedDocumentScopes($platform);
        if ($paused !== []) {
            $this->line('documents_control=paused: '.implode(', ', $paused));
        }
    }

    private function printRuntimeBlockers(DaemonReadiness $daemons): void
    {
        $snapshot = $daemons->snapshot();
        if ($snapshot !== []) {
            $parts = [];
            foreach (DaemonKind::activeKinds() as $kind) {
                $status = $snapshot[$kind->value]->health ?? DaemonHealth::Down;
                $err = '';
                if ($status !== DaemonHealth::Healthy) {
                    $code = $snapshot[$kind->value]->lastErrorCode ?? null;
                    if (is_string($code) && $code !== '') {
                        $err = "({$code})";
                    }
                }
                $parts[] = "{$kind->value}:{$status->value}{$err}";
            }
            $this->line('daemons='.implode(' ', $parts));
        }

        $holds = $this->diagnostics->orderedHolds()
            ->map(static function (object $row): string {
                $stageKey = is_string($row->stage ?? null) ? $row->stage : 'unknown';
                $ver = is_string($row->handler_version ?? null) ? $row->handler_version : 'unknown';

                return "{$stageKey}@{$ver}";
            })
            ->all();
        if ($holds !== []) {
            $this->line('handler_holds='.implode(', ', $holds));
        }

        $openIncidents = $this->diagnostics->openIncidents();
        if ($openIncidents > 0) {
            $this->line('open_incidents='.$openIncidents);
        }
    }
}
