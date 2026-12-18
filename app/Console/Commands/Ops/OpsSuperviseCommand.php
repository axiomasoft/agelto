<?php

declare(strict_types=1);

namespace App\Console\Commands\Ops;

use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Supervisor;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\OpsSupervisorSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OpsSuperviseCommand extends Command
{
    protected $signature = 'ops:supervise {--due} {--dry-run} {--json}';

    protected $description = 'Проверить состояние конвейера и зафиксировать инциденты Ops';

    public function handle(Supervisor $supervisor): int
    {
        if (! Schema::hasTable('prc_ops_checks') || ! Schema::hasTable('prc_settings')
            || ! DB::table('prc_settings')->where('group', OpsSupervisorSettings::group())->where('name', 'mode')->exists()) {
            if ($this->option('due')) {
                return self::SUCCESS;
            }
            $this->error('Схема Ops не установлена.');

            return self::FAILURE;
        }

        $settings = new OpsSupervisorSettings;
        $settings->refresh();
        $dryRun = (bool) $this->option('dry-run');
        $telegram = $settings->mode === Mode::Live->value
            && (new AlertingAndDiagnosticsSettings)->telegram_alerts_enabled;
        $policy = Policy::fromSettings($settings, $telegram);
        $report = $policy->mode === Mode::Off && ! $dryRun
            ? [] : $supervisor->run(app()->environment(), $policy, $dryRun);

        if ($this->option('json')) {
            $this->line(json_encode(['mode' => $policy->mode, 'dry_run' => $dryRun, 'checks' => $report], JSON_THROW_ON_ERROR));
        } else {
            $this->info('Ops '.$policy->mode->value.' · '.count($report).' групп');
            foreach ($report as $results) {
                foreach ($results as $result) {
                    $this->line(implode(' ', [$result->rule, $result->scope, $result->status->value, $result->diagnostic]));
                }
            }
        }

        return self::SUCCESS;
    }
}
