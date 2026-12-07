<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class LlmRoutingSettings extends Settings
{
    public string $triage_model_key;

    public string $triage_effort;

    public bool $prefer_subscription_quota_over_api;

    public bool $allow_paid_api_fallback;

    public int $max_failover_hops;

    public float $min_quota_5h_headroom;

    public float $min_quota_7d_headroom;

    public int $account_cooldown_default_seconds;

    public bool $agenthub_enabled;

    public bool $agenthub_webhooks_enabled;

    public int $agenthub_poll_interval_seconds;

    public int $agenthub_max_wait_seconds;

    public int $agenthub_recovery_max_hours;

    public bool $openai_use_responses_api;

    public bool $enable_openai_prompt_caching;

    public string $openai_prompt_cache_ttl;

    public string $openai_background_mode_tier;

    public string $openai_pdf_vision_detail;

    public int $openai_max_prompt_tokens;

    public string $gemini_pdf_media_resolution;

    public int $gemini_whole_pdf_min_pages;

    public bool $enable_gemini_legacy_explicit_cache;

    public static function group(): string
    {
        return 'llm_routing';
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'triage_model_key' => ['required', 'string', 'exists:llm_models,model_key'],
            'triage_effort' => ['required', 'string', 'in:none,low,medium'],
            'prefer_subscription_quota_over_api' => ['required', 'boolean'],
            'allow_paid_api_fallback' => ['required', 'boolean'],
            'max_failover_hops' => ['required', 'integer', 'min:0', 'max:8'],
            'min_quota_5h_headroom' => ['required', 'numeric', 'min:0.01', 'max:0.50'],
            'min_quota_7d_headroom' => ['required', 'numeric', 'min:0.01', 'max:0.50'],
            'account_cooldown_default_seconds' => ['required', 'integer', 'min:15', 'max:3600'],
            'agenthub_enabled' => ['required', 'boolean'],
            'agenthub_webhooks_enabled' => ['required', 'boolean'],
            'agenthub_poll_interval_seconds' => ['required', 'integer', 'min:2', 'max:120'],
            'agenthub_max_wait_seconds' => ['required', 'integer', 'min:60', 'max:3600'],
            'agenthub_recovery_max_hours' => ['required', 'integer', 'min:1', 'max:72'],
            'openai_use_responses_api' => ['required', 'boolean'],
            'enable_openai_prompt_caching' => ['required', 'boolean'],
            'openai_prompt_cache_ttl' => ['required', 'string', 'in:none,30m,12h'],
            'openai_background_mode_tier' => ['required', 'string', 'in:standard,bg_2h,bg_8h,batch'],
            'openai_pdf_vision_detail' => ['required', 'string', 'in:low,high,auto'],
            'openai_max_prompt_tokens' => ['required', 'integer', 'min:32000', 'max:1000000'],
            'gemini_pdf_media_resolution' => [
                'required',
                'string',
                'in:MEDIA_RESOLUTION_LOW,MEDIA_RESOLUTION_MEDIUM,MEDIA_RESOLUTION_HIGH',
            ],
            'gemini_whole_pdf_min_pages' => ['required', 'integer', 'min:10', 'max:300'],
            'enable_gemini_legacy_explicit_cache' => ['required', 'boolean'],
        ];
    }
}
