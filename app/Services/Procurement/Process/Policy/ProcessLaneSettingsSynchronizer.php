<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use App\Enums\Procurement\Process\Core\ManagedLane;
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

    public static function acquireTransactionLock(): void
    {
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('agelto.process_lanes_settings_sync', 0))");
    }

    /** @return array<string, array{running: int, outstanding: int, low_watermark: int}> */
    public static function laneTargets(PipelineConcurrencySettings $settings): array
    {
        $targets = [];
        foreach (ManagedLane::cases() as $lane) {
            $targets[$lane->value] = [
                'running' => $lane->maxRunning($settings),
                'outstanding' => $lane->maxOutstanding($settings),
                'low_watermark' => $lane->lowWatermark($settings),
            ];
        }

        return $targets;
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

        $keys = array_map(static fn (ManagedLane $lane): string => $lane->value, ManagedLane::cases());
        $placeholders = LedgerRow::placeholders(count($keys));

        $this->transaction->run(static function () use ($settings, $keys, $placeholders): void {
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
                $lane = ManagedLane::from($row->string('lane_key'));
                $laneKey = $lane->value;
                $laneId = $row->string('id');
                $targetRunning = $lane->maxRunning($settings);
                $targetOutstanding = $lane->maxOutstanding($settings);
                $active = $reservationsByLaneId[$laneId] ?? ['outstanding' => 0, 'running' => 0];
                $property = $lane->settingsProperty();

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
                $lane = ManagedLane::from($row->string('lane_key'));
                $maxRunning = $lane->maxRunning($settings);
                $maxOutstanding = $lane->maxOutstanding($settings);
                $lowWatermark = $lane->lowWatermark($settings);

                if (
                    $row->int('max_running') === $maxRunning
                    && $row->int('max_outstanding') === $maxOutstanding
                    && $row->int('low_watermark') === $lowWatermark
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
                    [$maxRunning, $maxOutstanding, $lowWatermark, $maxRunning, $row->string('id')],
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
