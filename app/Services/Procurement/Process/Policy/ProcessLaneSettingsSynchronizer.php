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

    /** @var array<string, string> managed lane key => settings property */
    private const array LANE_PROPERTIES = [
        'download' => 'download_max_parallel',
        'prepare' => 'prepare_max_parallel',
        'analysis' => 'analysis_max_parallel_documents',
        'analysis.screening' => 'analysis_max_parallel_documents',
        'analysis.extraction' => 'analysis_max_parallel_documents',
        'publication' => 'publication_max_parallel',
    ];

    public function __construct(private ProcessTransaction $transaction) {}

    public static function acquireTransactionLock(): void
    {
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('agelto.process_lanes_settings_sync', 0))");
    }

    /** @return array<string, int> */
    public static function laneTargets(PipelineConcurrencySettings $settings): array
    {
        return [
            'download' => $settings->download_max_parallel,
            'prepare' => $settings->prepare_max_parallel,
            'analysis' => $settings->analysis_max_parallel_documents,
            'analysis.screening' => $settings->analysis_max_parallel_documents,
            'analysis.extraction' => $settings->analysis_max_parallel_documents,
            'publication' => $settings->publication_max_parallel,
        ];
    }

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

        $laneTargets = self::laneTargets($settings);
        $keys = array_keys($laneTargets);
        $placeholders = LedgerRow::placeholders(count($keys));

        $this->transaction->run(static function () use ($laneTargets, $keys, $placeholders): void {
            self::acquireTransactionLock();

            $rows = LedgerRow::all(
                "SELECT id, lane_key, max_running, max_outstanding, low_watermark, refill_max
                 FROM prc_process_lanes
                 WHERE lane_key IN ({$placeholders})
                 ORDER BY id FOR UPDATE",
                $keys,
            );

            if ($rows === []) {
                return;
            }

            $laneIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $rows);
            $idPlaceholders = LedgerRow::placeholders(count($laneIds));
            $reservationRows = LedgerRow::all(
                "SELECT lane_id,
                        count(*) AS outstanding,
                        count(*) FILTER (WHERE state = 'running') AS running
                 FROM prc_process_reservations
                 WHERE lane_id IN ({$idPlaceholders})
                 GROUP BY lane_id",
                $laneIds,
            );

            $reservationsByLaneId = [];
            foreach ($reservationRows as $reservationRow) {
                $reservationsByLaneId[$reservationRow->string('lane_id')] = [
                    'outstanding' => $reservationRow->int('outstanding'),
                    'running' => $reservationRow->int('running'),
                ];
            }

            $errors = [];
            foreach ($rows as $row) {
                $laneKey = $row->string('lane_key');
                $laneId = $row->string('id');
                $targetRunning = $laneTargets[$laneKey];
                $targetOutstanding = $targetRunning * 2;
                $active = $reservationsByLaneId[$laneId] ?? ['outstanding' => 0, 'running' => 0];
                $property = self::LANE_PROPERTIES[$laneKey];

                if ($targetRunning < $row->int('max_running') && $active['running'] > $targetRunning) {
                    $errors[$property][] = sprintf(
                        "Cannot lower %s to %d while lane '%s' has %d active running reservation(s).",
                        $property,
                        $targetRunning,
                        $laneKey,
                        $active['running'],
                    );
                }

                if ($targetOutstanding < $row->int('max_outstanding') && $active['outstanding'] > $targetOutstanding) {
                    $errors[$property][] = sprintf(
                        "Cannot lower %s to %d (max_outstanding=%d) while lane '%s' has %d active outstanding reservation(s).",
                        $property,
                        $targetRunning,
                        $targetOutstanding,
                        $laneKey,
                        $active['outstanding'],
                    );
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($rows as $row) {
                $maxRunning = $laneTargets[$row->string('lane_key')];
                $maxOutstanding = $maxRunning * 2;

                if (
                    $row->int('max_running') === $maxRunning
                    && $row->int('max_outstanding') === $maxOutstanding
                    && $row->int('low_watermark') === $maxRunning
                    && $row->int('refill_max') === $maxRunning
                ) {
                    continue;
                }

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
