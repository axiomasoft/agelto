<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Settings;

use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use Override;

/**
 * Bridges Agelto's Spatie-backed SafeLlmSettings into ControLlm's neutral RoutingSettingsProvider contract.
 */
final readonly class SpatieLlmRoutingSettingsAdapter implements RoutingSettingsProvider
{
    public function __construct(
        private SafeLlmSettings $settings,
    ) {}

    /**
     * BudgetGuardPolicy reads this optional method on every budget decision.
     *
     * @return array<string, bool|float|string>
     */
    public function budget(): array
    {
        return $this->settings->budget();
    }

    #[Override]
    public function routing(): array
    {
        $raw = $this->settings->routing();

        return [
            'triage_model_key' => $raw['triage_model_key'],
            'triage_effort' => $raw['triage_effort'],
            'prefer_subscription_quota_over_api' => $raw['prefer_subscription_quota_over_api'],
            'allow_paid_api_fallback' => $raw['allow_paid_api_fallback'],
            'max_failover_hops' => $raw['max_failover_hops'],
            'min_quota_5h_headroom' => $raw['min_quota_5h_headroom'],
            'min_quota_7d_headroom' => $raw['min_quota_7d_headroom'],
            'account_cooldown_default_seconds' => $raw['account_cooldown_default_seconds'],
            'external_gateway_enabled' => $raw['agenthub_enabled'],
            'async_webhooks_enabled' => $raw['agenthub_webhooks_enabled'],
            'async_poll_interval_seconds' => $raw['agenthub_poll_interval_seconds'],
            'async_max_wait_seconds' => $raw['agenthub_max_wait_seconds'],
            'async_recovery_max_hours' => $raw['agenthub_recovery_max_hours'],
            'enable_openai_prompt_caching' => $raw['enable_openai_prompt_caching'],
            'openai_prompt_cache_ttl' => $raw['openai_prompt_cache_ttl'],
            'openai_background_mode_tier' => $raw['openai_background_mode_tier'],
            'openai_max_prompt_tokens' => $raw['openai_max_prompt_tokens'],
            'gemini_whole_pdf_min_pages' => $raw['gemini_whole_pdf_min_pages'],
            'enable_gemini_legacy_explicit_cache' => $raw['enable_gemini_legacy_explicit_cache'],
        ];
    }
}
