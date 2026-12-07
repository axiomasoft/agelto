<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class AlertingAndDiagnosticsSettings extends Settings
{
    public bool $telegram_alerts_enabled;

    public int $alert_antispam_minutes;

    public int $analysis_stuck_minutes;

    public int $checkpoint_stuck_minutes;

    public int $document_stuck_minutes;

    public int $backlog_threshold;

    public int $failure_rate_window_hours;

    public float $failure_rate_threshold_percent;

    public int $no_completions_minutes;

    public int $model_eol_warn_days;

    public int $ca_cert_expiry_warn_days;

    public int $ca_cert_expiry_critical_days;

    public int $quota_exhaustion_warn_percent;

    public int $unknown_spike_threshold;

    public int $unprocessable_spike_threshold;

    public int $estimate_mismatch_threshold;

    public static function group(): string
    {
        return 'alerting_diagnostics';
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'telegram_alerts_enabled' => ['required', 'boolean'],
            'alert_antispam_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'analysis_stuck_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'checkpoint_stuck_minutes' => ['required', 'integer', 'min:10', 'max:360'],
            'document_stuck_minutes' => ['required', 'integer', 'min:10', 'max:720'],
            'backlog_threshold' => ['required', 'integer', 'min:10', 'max:10000'],
            'failure_rate_window_hours' => ['required', 'integer', 'min:1', 'max:24'],
            'failure_rate_threshold_percent' => ['required', 'numeric', 'min:5', 'max:100'],
            'no_completions_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
            'model_eol_warn_days' => ['required', 'integer', 'min:7', 'max:180'],
            'ca_cert_expiry_warn_days' => ['required', 'integer', 'min:14', 'max:180'],
            'ca_cert_expiry_critical_days' => ['required', 'integer', 'min:1', 'lt:ca_cert_expiry_warn_days'],
            'quota_exhaustion_warn_percent' => ['required', 'integer', 'min:50', 'max:99'],
            'unknown_spike_threshold' => ['required', 'integer', 'min:5', 'max:500'],
            'unprocessable_spike_threshold' => ['required', 'integer', 'min:1', 'max:500'],
            'estimate_mismatch_threshold' => ['required', 'integer', 'min:1', 'max:500'],
        ];
    }
}
