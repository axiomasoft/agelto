<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Repositories\Procurement\Process\Projection\RunReadRepository;
use App\Services\Procurement\Process\Daemons\DaemonReadiness;
use App\Services\Procurement\Process\Projection\RunProjector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[Description('Read one run from the ledger and return a compact JSON snapshot')]
#[AsCommand(name: 'process:run-status')]
#[Signature('process:run-status {run : Process run UUID}
    {--details : Include up to 20 work groups with reasons, retry times and example IDs}')]
final class ProcessRunStatusCommand extends Command
{
    public function handle(RunProjector $projector, RunReadRepository $reads, DaemonReadiness $daemons): int
    {
        try {
            $id = new ProcessUuid((string) $this->argument('run'));
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        $summary = $projector->summary($id);
        if ($summary === null) {
            $this->error('Process run not found.');

            return self::FAILURE;
        }
        $transitionSeq = DB::table('prc_process_runs')->where('id', $id->value)->value('transition_seq');
        $counts = $summary->required;
        $report = [
            'run_id' => $id->value,
            'state' => $summary->state->value,
            'transition_seq' => is_numeric($transitionSeq) ? (int) $transitionSeq : null,
            'terminal' => $summary->state->terminal(),
            'discovery' => $summary->discovery->value,
            'discovery_reason' => $summary->discoveryReason,
            'percent' => $summary->percent(),
            'required' => [
                'ready' => $counts->ready, 'admitted' => $counts->admitted, 'running' => $counts->running,
                'deferred' => $counts->deferred, 'blocked' => $counts->blocked, 'succeeded' => $counts->succeeded,
                'failed_item' => $counts->failedItem, 'cancelled' => $counts->cancelled, 'superseded' => $counts->superseded,
            ],
            'observes' => $summary->observes,
        ];
        if ($this->option('details')) {
            $groups = $reads->workGroups($id);
            $report['work_groups'] = $groups;
            $report['work_groups_truncated'] = count($groups) >= 20;
            $pausedScopes = Schema::hasTable('prc_control_scopes')
                ? DB::table('prc_control_scopes')->where('desired_mode', 'paused')->orderBy('scope_key')->pluck('scope_key')->all()
                : [];
            $unhealthyDaemons = [];
            if (Schema::hasTable('prc_process_daemon_heartbeats') && DB::table('prc_process_daemon_heartbeats')->exists()) {
                foreach (DaemonKind::activeKinds() as $kind) {
                    $status = $daemons->of($kind);
                    if ($status !== DaemonHealth::Healthy) {
                        $unhealthyDaemons[$kind->value] = $status->value;
                    }
                }
            }
            $report['blockers'] = [
                'paused_scopes' => $pausedScopes,
                'unhealthy_daemons' => $unhealthyDaemons,
            ];
        }
        $this->output->writeln(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
