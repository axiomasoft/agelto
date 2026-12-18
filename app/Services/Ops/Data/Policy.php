<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

use App\Settings\OpsSupervisorSettings;
use Illuminate\Support\Facades\Validator;

final readonly class Policy
{
    public function __construct(
        public Mode $mode = Mode::Off,
        public int $interval = 5,
        public int $infrastructureInterval = 1,
        public int $confirm = 2,
        public int $recover = 2,
        public int $diskWarn = 85,
        public int $diskCritical = 90,
        public int $diskClear = 82,
        public int $minReady = 10,
        public int $windowMinutes = 30,
        public bool $telegramEnabled = false,
    ) {}

    public static function fromSettings(OpsSupervisorSettings $settings, bool $telegramEnabled): self
    {
        Validator::make($settings->toArray(), $settings::rules())->validate();

        return new self(
            Mode::from($settings->mode),
            $settings->interval_minutes,
            $settings->infrastructure_interval_minutes,
            $settings->confirm_samples,
            $settings->recover_samples,
            $settings->disk_warn_pct,
            $settings->disk_critical_pct,
            $settings->disk_clear_pct,
            $settings->extraction_min_ready,
            $settings->output_window_minutes,
            $telegramEnabled,
        );
    }

    public function period(Checker $checker): int
    {
        return 60 * match ($checker) {
            Checker::Queues, Checker::Estimates, Checker::Balance => $this->interval,
            default => $this->infrastructureInterval,
        };
    }

    public function version(): string
    {
        return hash('sha256', json_encode($this, JSON_THROW_ON_ERROR));
    }
}
