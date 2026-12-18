<?php

declare(strict_types=1);

namespace App\Settings;

final class OpsSupervisorSettings extends AgeltoSettings
{
    public string $mode;

    public int $interval_minutes;

    public int $infrastructure_interval_minutes;

    public int $confirm_samples;

    public int $recover_samples;

    public int $disk_warn_pct;

    public int $disk_critical_pct;

    public int $disk_clear_pct;

    public int $extraction_min_ready;

    public int $output_window_minutes;

    public static function group(): string
    {
        return 'ops_supervisor';
    }

    public static function rules(): array
    {
        return [
            'mode' => ['required', 'in:off,shadow,live'],
            'interval_minutes' => ['required', 'integer', 'between:1,60'],
            'infrastructure_interval_minutes' => ['required', 'integer', 'between:1,60'],
            'confirm_samples' => ['required', 'integer', 'between:1,5'],
            'recover_samples' => ['required', 'integer', 'between:1,5'],
            'disk_clear_pct' => ['required', 'integer', 'min:1', 'lt:disk_warn_pct'],
            'disk_warn_pct' => ['required', 'integer', 'lt:disk_critical_pct'],
            'disk_critical_pct' => ['required', 'integer', 'max:100'],
            'extraction_min_ready' => ['required', 'integer', 'between:1,10000'],
            'output_window_minutes' => ['required', 'integer', 'between:5,1440'],
        ];
    }
}
