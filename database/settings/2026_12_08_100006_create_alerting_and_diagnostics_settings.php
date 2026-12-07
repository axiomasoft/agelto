<?php

declare(strict_types=1);

use App\Settings\AlertingAndDiagnosticsSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'telegram_alerts_enabled' => true,
        'alert_antispam_minutes' => 60,
        'analysis_stuck_minutes' => 30,
        'checkpoint_stuck_minutes' => 60,
        'document_stuck_minutes' => 60,
        'backlog_threshold' => 200,
        'failure_rate_window_hours' => 1,
        'failure_rate_threshold_percent' => 50.0,
        'no_completions_minutes' => 120,
        'model_eol_warn_days' => 30,
        'ca_cert_expiry_warn_days' => 60,
        'ca_cert_expiry_critical_days' => 14,
        'quota_exhaustion_warn_percent' => 85,
        'unknown_spike_threshold' => 20,
        'unprocessable_spike_threshold' => 5,
        'estimate_mismatch_threshold' => 5,
    ];

    public function up(): void
    {
        $group = AlertingAndDiagnosticsSettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = AlertingAndDiagnosticsSettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};
