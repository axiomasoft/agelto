<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\ControLlm\Settings\SpatieLlmRoutingSettingsAdapter;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Errors\OperationDenied;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

test('недоступная политика исключает платный резерв и сохраняет подписку', function (string $broken, string $failure): void {
    LlmRoutingSettings::fake([
        'triage_model_key' => 'gpt-6-luna',
        'triage_effort' => 'none',
        'prefer_subscription_quota_over_api' => true,
        'allow_paid_api_fallback' => true,
        'max_failover_hops' => 3,
        'min_quota_5h_headroom' => 0.06,
        'min_quota_7d_headroom' => 0.04,
        'account_cooldown_default_seconds' => 180,
        'agenthub_enabled' => true,
        'agenthub_webhooks_enabled' => true,
        'agenthub_poll_interval_seconds' => 45,
        'agenthub_max_wait_seconds' => 900,
        'agenthub_recovery_max_hours' => 24,
        'openai_use_responses_api' => true,
        'enable_openai_prompt_caching' => true,
        'openai_prompt_cache_ttl' => '30m',
        'openai_background_mode_tier' => 'standard',
        'openai_pdf_vision_detail' => 'high',
        'openai_max_prompt_tokens' => 240000,
        'gemini_pdf_media_resolution' => 'MEDIA_RESOLUTION_HIGH',
        'gemini_whole_pdf_min_pages' => 75,
        'enable_gemini_legacy_explicit_cache' => false,
    ], loadMissingValues: false);
    BudgetAndLimitsSettings::fake([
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
    ], loadMissingValues: false);
    $adapter = new SpatieLlmRoutingSettingsAdapter(new SafeLlmSettings);
    expect($adapter->routing()['allow_paid_api_fallback'])->toBeTrue()
        ->and($adapter->budget()['global_daily_spend_cap_usd'])->toBe('50.00');

    $this->app->offsetUnset($broken);
    $this->app->bind($broken, static function () use ($failure): never {
        throw new $failure('unavailable');
    });

    $reader = new SafeLlmSettings;
    $reader->assertSpendEnabled('0.00000000');
    expect(fn () => $reader->assertSpendEnabled('0.00000001'))->toThrow(OperationDenied::class, 'provider_budget')
        ->and($adapter->routing()['allow_paid_api_fallback'])->toBeFalse()
        ->and($adapter->routing()['prefer_subscription_quota_over_api'])->toBeTrue()
        ->and(app(BudgetGuardPolicy::class)->resolve($adapter))->toMatchArray([
            'global_daily_spend_cap_usd' => '0.00',
            'max_cost_per_scope_usd' => '0.00',
            'unknown_exposure_cap_usd' => '0.00',
        ]);
})->with([LlmRoutingSettings::class, BudgetAndLimitsSettings::class])->with([PDOException::class, MissingSettings::class]);

test('сбой чтения настроек повторов закрывает разрешение перед отправкой', function (): void {
    $this->app->offsetUnset(EstimateParsingSettings::class);
    $this->app->bind(EstimateParsingSettings::class, static fn () => throw new PDOException('unavailable'));

    expect((new SafeLlmSettings)->repairLimits())->toBe(['attempts' => 0, 'fraction' => '0']);
});
