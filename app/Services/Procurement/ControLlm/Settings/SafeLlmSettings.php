<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Settings;

use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Safe reader for LLM routing, budget/limits, and alerting settings.
 * An unavailable policy must never create a new paid allowance.
 */
final readonly class SafeLlmSettings
{
    /**
     * @return array{
     *     triage_model_key: string,
     *     triage_effort: string,
     *     prefer_subscription_quota_over_api: bool,
     *     allow_paid_api_fallback: bool,
     *     max_failover_hops: int,
     *     min_quota_5h_headroom: float,
     *     min_quota_7d_headroom: float,
     *     account_cooldown_default_seconds: int,
     *     agenthub_enabled: bool,
     *     agenthub_webhooks_enabled: bool,
     *     agenthub_poll_interval_seconds: int,
     *     agenthub_max_wait_seconds: int,
     *     agenthub_recovery_max_hours: int,
     *     enable_openai_prompt_caching: bool,
     *     openai_prompt_cache_ttl: string,
     *     openai_background_mode_tier: string,
     *     openai_max_prompt_tokens: int,
     *     gemini_whole_pdf_min_pages: int,
     *     enable_gemini_legacy_explicit_cache: bool
     * }
     */
    public function routing(): array
    {
        $defaults = [
            'triage_model_key' => 'gpt-6-luna',
            'triage_effort' => 'none',
            'prefer_subscription_quota_over_api' => true,
            'allow_paid_api_fallback' => false,
            'max_failover_hops' => 3,
            'min_quota_5h_headroom' => 0.06,
            'min_quota_7d_headroom' => 0.04,
            'account_cooldown_default_seconds' => 180,
            'agenthub_enabled' => true,
            'agenthub_webhooks_enabled' => true,
            'agenthub_poll_interval_seconds' => 5,
            'agenthub_max_wait_seconds' => 1260,
            'agenthub_recovery_max_hours' => 24,
            'enable_openai_prompt_caching' => true,
            'openai_prompt_cache_ttl' => '30m',
            'openai_background_mode_tier' => 'standard',
            'openai_max_prompt_tokens' => 240_000,
            'gemini_whole_pdf_min_pages' => 75,
            'enable_gemini_legacy_explicit_cache' => false,
        ];

        try {
            $settings = $this->resolveSettings(LlmRoutingSettings::class);
            if (! $settings instanceof LlmRoutingSettings) {
                return $defaults;
            }

            return [
                'triage_model_key' => $settings->triage_model_key,
                'triage_effort' => $settings->triage_effort,
                'prefer_subscription_quota_over_api' => $settings->prefer_subscription_quota_over_api,
                'allow_paid_api_fallback' => $settings->allow_paid_api_fallback && $this->availableBudget() !== null,
                'max_failover_hops' => $settings->max_failover_hops,
                'min_quota_5h_headroom' => $settings->min_quota_5h_headroom,
                'min_quota_7d_headroom' => $settings->min_quota_7d_headroom,
                'account_cooldown_default_seconds' => $settings->account_cooldown_default_seconds,
                'agenthub_enabled' => $settings->agenthub_enabled,
                'agenthub_webhooks_enabled' => $settings->agenthub_webhooks_enabled,
                'agenthub_poll_interval_seconds' => $settings->agenthub_poll_interval_seconds,
                'agenthub_max_wait_seconds' => $settings->agenthub_max_wait_seconds,
                'agenthub_recovery_max_hours' => $settings->agenthub_recovery_max_hours,
                'enable_openai_prompt_caching' => $settings->enable_openai_prompt_caching,
                'openai_prompt_cache_ttl' => $settings->openai_prompt_cache_ttl,
                'openai_background_mode_tier' => $settings->openai_background_mode_tier,
                'openai_max_prompt_tokens' => $settings->openai_max_prompt_tokens,
                'gemini_whole_pdf_min_pages' => $settings->gemini_whole_pdf_min_pages,
                'enable_gemini_legacy_explicit_cache' => $settings->enable_gemini_legacy_explicit_cache,
            ];
        } catch (\Throwable $exception) {
            if ($this->isMissingOrUnavailable($exception)) {
                return $defaults;
            }

            throw $exception;
        }
    }

    /**
     * @return array{
     *     global_daily_spend_cap_usd: string,
     *     max_cost_per_document_usd: string,
     *     unknown_exposure_cap_usd: string,
     *     low_balance_warn_usd: string,
     *     low_balance_critical_usd: string,
     *     gemini_prepay_auto_pause_on_402: bool,
     *     openai_data_residency_multiplier: string,
     *     usd_to_rub_rate: float,
     *     billing_reconcile_drift_warn_pct: float
     * }
     */
    public function budget(): array
    {
        $configuredRate = function_exists('config') ? config('ai.cost_report.rub_per_usd', 90.0) : 90.0;
        $defaultUsdToRub = is_int($configuredRate) || is_float($configuredRate) || is_numeric($configuredRate)
            ? (float) $configuredRate
            : 90.0;

        $defaults = [
            'global_daily_spend_cap_usd' => '0.00',
            'max_cost_per_document_usd' => '0.00',
            'unknown_exposure_cap_usd' => '0.00',
            'low_balance_warn_usd' => '20.00',
            'low_balance_critical_usd' => '5.00',
            'gemini_prepay_auto_pause_on_402' => true,
            'openai_data_residency_multiplier' => '1.0',
            'usd_to_rub_rate' => $defaultUsdToRub,
            'billing_reconcile_drift_warn_pct' => 5.0,
        ];

        try {
            // Direct metered targets do not necessarily use a fallback route.
            $routing = $this->resolveSettings(LlmRoutingSettings::class);
            if (! $routing instanceof LlmRoutingSettings || $routing->triage_model_key === '') {
                return $defaults;
            }
            $settings = $this->availableBudget();
            if (! $settings instanceof BudgetAndLimitsSettings) {
                return $defaults;
            }

            return [
                'global_daily_spend_cap_usd' => $settings->global_daily_spend_cap_usd,
                'max_cost_per_document_usd' => $settings->max_cost_per_document_usd,
                'unknown_exposure_cap_usd' => $settings->unknown_exposure_cap_usd,
                'low_balance_warn_usd' => $settings->low_balance_warn_usd,
                'low_balance_critical_usd' => $settings->low_balance_critical_usd,
                'gemini_prepay_auto_pause_on_402' => $settings->gemini_prepay_auto_pause_on_402,
                'openai_data_residency_multiplier' => $settings->openai_data_residency_multiplier,
                'usd_to_rub_rate' => $settings->usd_to_rub_rate,
                'billing_reconcile_drift_warn_pct' => $settings->billing_reconcile_drift_warn_pct,
            ];
        } catch (\Throwable $exception) {
            if ($this->isMissingOrUnavailable($exception)) {
                return $defaults;
            }

            throw $exception;
        }
    }

    /**
     * @return array{
     *     telegram_alerts_enabled: bool,
     *     alert_antispam_minutes: int,
     *     quota_exhaustion_warn_percent: int
     * }
     */
    public function alerting(): array
    {
        $defaults = [
            'telegram_alerts_enabled' => true,
            'alert_antispam_minutes' => 60,
            'quota_exhaustion_warn_percent' => 85,
        ];

        try {
            $settings = $this->resolveSettings(AlertingAndDiagnosticsSettings::class);
            if (! $settings instanceof AlertingAndDiagnosticsSettings) {
                return $defaults;
            }

            return [
                'telegram_alerts_enabled' => $settings->telegram_alerts_enabled,
                'alert_antispam_minutes' => $settings->alert_antispam_minutes,
                'quota_exhaustion_warn_percent' => $settings->quota_exhaustion_warn_percent,
            ];
        } catch (\Throwable $exception) {
            if ($this->isMissingOrUnavailable($exception)) {
                return $defaults;
            }

            throw $exception;
        }
    }

    /** @return array{attempts: int, fraction: numeric-string} */
    public function repairLimits(): array
    {
        $closed = ['attempts' => 0, 'fraction' => '0'];
        try {
            $settings = $this->resolveSettings(EstimateParsingSettings::class);
            if ($settings === null) {
                return $closed;
            }
            $fraction = EstimateBcMath::fromScalar($settings->reask_budget_cap_ratio);
            if ($fraction === null || bccomp($fraction, '0', 8) <= 0) {
                return $closed;
            }

            return [
                'attempts' => min(1, max(0, $settings->max_reasks_per_document)),
                'fraction' => EstimateBcMath::min($fraction, '0.35', 8),
            ];
        } catch (\Throwable $exception) {
            if ($this->isMissingOrUnavailable($exception)) {
                return $closed;
            }

            throw $exception;
        }
    }

    /** Also guard pinned calls which bypass catalog route selection. */
    public function assertSpendEnabled(string $upperBound): void
    {
        if (! is_numeric($upperBound) || preg_match('/^\d+(?:\.\d{1,8})?$/D', $upperBound) !== 1) {
            throw new OperationDenied('provider_budget');
        }
        if (bccomp($upperBound, '0', 8) === 0) {
            return;
        }

        $budget = $this->budget();
        $global = EstimateBcMath::fromScalar($budget['global_daily_spend_cap_usd']);
        $document = EstimateBcMath::fromScalar($budget['max_cost_per_document_usd']);
        if ($global === null || $document === null || bccomp($global, '0', 8) <= 0
            || bccomp($document, '0', 8) <= 0) {
            throw new OperationDenied('provider_budget');
        }
    }

    private function availableBudget(): ?BudgetAndLimitsSettings
    {
        $budget = $this->resolveSettings(BudgetAndLimitsSettings::class);
        // Reading the properties triggers Spatie's lazy load inside the caller's guard.
        if ($budget === null) {
            return null;
        }
        foreach ([$budget->global_daily_spend_cap_usd, $budget->max_cost_per_document_usd, $budget->unknown_exposure_cap_usd] as $limit) {
            if (preg_match('/^\d+(?:\.\d{1,4})?$/D', $limit) !== 1) {
                return null;
            }
        }

        return $budget;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $settingsClass
     * @return T|null
     */
    private function resolveSettings(string $settingsClass): ?object
    {
        $container = Container::getInstance();

        if ($container->bound($settingsClass)) {
            try {
                $bound = $container->make($settingsClass);

                return $bound instanceof $settingsClass ? $bound : null;
            } catch (\Throwable $exception) {
                if ($this->isMissingOrUnavailable($exception)) {
                    return null;
                }

                throw $exception;
            }
        }

        if (! $container->bound('db')) {
            return null;
        }

        try {
            $resolved = $container->make($settingsClass);

            return $resolved instanceof $settingsClass ? $resolved : null;
        } catch (\Throwable $exception) {
            if ($this->isMissingOrUnavailable($exception)) {
                return null;
            }

            throw $exception;
        }
    }

    private function isMissingOrUnavailable(\Throwable $exception): bool
    {
        return $exception instanceof MissingSettings
            || $exception instanceof QueryException
            || $exception instanceof \PDOException;
    }
}
