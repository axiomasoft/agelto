<?php

declare(strict_types=1);

use App\Settings\BudgetAndLimitsSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'global_daily_spend_cap_usd' => '50.00',
        'max_cost_per_document_usd' => '2.50',
        'unknown_exposure_cap_usd' => '5.00',
        'low_balance_warn_usd' => '20.00',
        'low_balance_critical_usd' => '5.00',
        'gemini_prepay_auto_pause_on_402' => true,
        'openai_data_residency_multiplier' => '1.0',
        'usd_to_rub_rate' => 90.0,
        'billing_reconcile_drift_warn_pct' => 5.0,
        'receipt_retention_days' => 90,
    ];

    public function up(): void
    {
        $group = BudgetAndLimitsSettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = BudgetAndLimitsSettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};
