<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class BudgetAndLimitsSettings extends Settings
{
    public string $global_daily_spend_cap_usd;

    public string $max_cost_per_document_usd;

    public string $unknown_exposure_cap_usd;

    public string $low_balance_warn_usd;

    public string $low_balance_critical_usd;

    public bool $gemini_prepay_auto_pause_on_402;

    public string $openai_data_residency_multiplier;

    public float $usd_to_rub_rate;

    public float $billing_reconcile_drift_warn_pct;

    public int $receipt_retention_days;

    public static function group(): string
    {
        return 'budget_limits';
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'global_daily_spend_cap_usd' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'max_cost_per_document_usd' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'unknown_exposure_cap_usd' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'low_balance_warn_usd' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'low_balance_critical_usd' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'gemini_prepay_auto_pause_on_402' => ['required', 'boolean'],
            'openai_data_residency_multiplier' => ['required', 'string', 'in:1.0,1.1'],
            'usd_to_rub_rate' => ['required', 'numeric', 'min:1', 'max:1000'],
            'billing_reconcile_drift_warn_pct' => ['required', 'numeric', 'min:0.5', 'max:50.0'],
            'receipt_retention_days' => ['required', 'integer', 'min:14', 'max:365'],
        ];
    }
}
