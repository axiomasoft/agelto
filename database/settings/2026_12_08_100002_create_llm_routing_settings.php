<?php

declare(strict_types=1);

use App\Settings\LlmRoutingSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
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
    ];

    public function up(): void
    {
        $group = LlmRoutingSettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = LlmRoutingSettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};
