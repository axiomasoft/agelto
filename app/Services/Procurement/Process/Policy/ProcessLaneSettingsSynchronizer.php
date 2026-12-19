<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use App\Enums\Procurement\Process\Core\ManagedLane;
use App\Enums\Procurement\Process\Delivery\ProcessSupervisor;
use App\Repositories\Procurement\Process\Authority\LaneSettingsRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Events\SettingsSaved;

/**
 * Synchronizes `PipelineConcurrencySettings` into `prc_process_lanes` inside a single
 * ProcessTransaction without restarting Horizon or Process Core daemons.
 */
final readonly class ProcessLaneSettingsSynchronizer
{
    /** @var array<string, ProcessSupervisor> settings property => Horizon supervisor */
    private const array HORIZON_SUPERVISORS = [
        'download_max_parallel' => ProcessSupervisor::Download,
        'prepare_max_parallel' => ProcessSupervisor::Prepare,
        'analysis_max_parallel_documents' => ProcessSupervisor::Ai,
        'publication_max_parallel' => ProcessSupervisor::Publication,
    ];

    public function __construct(private ProcessTransaction $transaction,
        private LaneSettingsRepository $lanes = new LaneSettingsRepository,
    ) {}

    public static function acquireTransactionLock(): void
    {
        LaneSettingsRepository::lockSettings();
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

        $this->transaction->run(function () use ($settings, $keys): void {
            self::acquireTransactionLock();

            $rows = $this->lanes->lockLanes($keys);

            if ($rows === []) {
                return;
            }

            $laneIds = array_map(static fn (LedgerRow $row): string => $row->string('id'), $rows);
            $reservationRows = $this->lanes->reservations($laneIds);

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

                $this->lanes->updateLimits($row->string('id'), $maxRunning, $maxOutstanding, $lowWatermark);
            }
        });
    }

    public function validateAgainstHorizon(PipelineConcurrencySettings $settings): void
    {
        $errors = [];

        foreach (self::HORIZON_SUPERVISORS as $property => $supervisor) {
            $maxProcesses = config("horizon.defaults.{$supervisor->value}.maxProcesses");
            if (! is_numeric($maxProcesses)) {
                continue;
            }

            $maxAllowed = (int) $maxProcesses - 1;
            $value = (int) $settings->{$property};

            if ($value > $maxAllowed) {
                $errors[$property] = [
                    "Value {$value} for {$property} must not exceed {$supervisor->value}.maxProcesses - 1 ({$maxAllowed}).",
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
