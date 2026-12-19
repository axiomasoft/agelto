<?php

declare(strict_types=1);

namespace App\Settings;

final class AlertingAndDiagnosticsSettings extends AgeltoSettings
{
    public bool $telegram_alerts_enabled;

    public int $alert_antispam_minutes;

    public int $ca_cert_expiry_warn_days;

    public int $ca_cert_expiry_critical_days;

    public int $quota_exhaustion_warn_percent;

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
            'ca_cert_expiry_warn_days' => ['required', 'integer', 'min:14', 'max:180'],
            'ca_cert_expiry_critical_days' => ['required', 'integer', 'min:1', 'lt:ca_cert_expiry_warn_days'],
            'quota_exhaustion_warn_percent' => ['required', 'integer', 'min:50', 'max:99'],
        ];
    }
}
