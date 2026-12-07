<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Events\SettingsSaved;

/**
 * Synchronizes `PipelineConcurrencySettings` into `prc_process_lanes` inside a single
 * ProcessTransaction without restarting Horizon or Process Core daemons.
 */
final readonly class ProcessLaneSettingsSynchronizer
{
    /** @var array<string, string> settings property => Horizon supervisor key */
    private const array HORIZON_SUPERVISORS = [
        'download_max_parallel' => 'supervisor-process-download',
        'prepare_max_parallel' => 'supervisor-process-prepare',
        'analysis_max_parallel_documents' => 'supervisor-process-ai',
        'publication_max_parallel' => 'supervisor-process-publication',
    ];

    public function __construct(private ProcessTransaction $transaction) {}

    public function handle(SettingsSaved $event): void
    {
        if (! $event->settings instanceof PipelineConcurrencySettings) {
            return;
        }

        $this->sync($event->settings);
    }

    public function sync(PipelineConcurrencySettings $settings): void
    {
        $this->validateAgainstHorizon($settings);

        $laneTargets = [
            'download' => $settings->download_max_parallel,
            'prepare' => $settings->prepare_max_parallel,
            'analysis' => $settings->analysis_max_parallel_documents,
            'analysis.screening' => $settings->analysis_max_parallel_documents,
            'analysis.extraction' => $settings->analysis_max_parallel_documents,
            'publication' => $settings->publication_max_parallel,
        ];

        $keys = array_keys($laneTargets);
        $placeholders = LedgerRow::placeholders(count($keys));

        $this->transaction->run(static function () use ($laneTargets, $keys, $placeholders): void {
            $rows = LedgerRow::all(
                "SELECT id, lane_key FROM prc_process_lanes WHERE lane_key IN ({$placeholders}) ORDER BY id FOR UPDATE",
                $keys,
            );

            foreach ($rows as $row) {
                $maxRunning = $laneTargets[$row->string('lane_key')];
                $maxOutstanding = $maxRunning * 2;

                DB::update(
                    'UPDATE prc_process_lanes
                     SET max_running = ?,
                         max_outstanding = ?,
                         low_watermark = ?,
                         refill_max = ?,
                         policy_version = policy_version + 1
                     WHERE id = ?',
                    [$maxRunning, $maxOutstanding, $maxRunning, $maxRunning, $row->string('id')],
                );
            }
        });
    }

    public function validateAgainstHorizon(PipelineConcurrencySettings $settings): void
    {
        $errors = [];

        foreach (self::HORIZON_SUPERVISORS as $property => $supervisor) {
            $maxProcesses = config("horizon.defaults.{$supervisor}.maxProcesses");
            if (! is_numeric($maxProcesses)) {
                continue;
            }

            $maxAllowed = (int) $maxProcesses - 1;
            $value = (int) $settings->{$property};

            if ($value > $maxAllowed) {
                $errors[$property] = [
                    "Value {$value} for {$property} must not exceed {$supervisor}.maxProcesses - 1 ({$maxAllowed}).",
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
