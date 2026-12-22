<?php

declare(strict_types=1);

use App\Support\Config\LlmAccountManifest;

$configuredManifest = env('LLM_MANIFEST_PATH');
$defaultManifest = resource_path('llm/list.json');
$manifestPath = is_string($configuredManifest) && $configuredManifest !== ''
    ? (str_starts_with($configuredManifest, '/') ? $configuredManifest : base_path($configuredManifest))
    : (is_file($defaultManifest) ? $defaultManifest : resource_path('llm/list.example.json'));
$manifest = LlmAccountManifest::read($manifestPath);
$accountCredentials = [];
foreach ($manifest['accounts'] as $alias => $account) {
    $accountCredentials[$alias] = env($account['key_env'], '');
}

return [
    'estimate_accounts' => $manifest['accounts'],
    'estimate_models' => $manifest['estimate_models'],
    'route_seed_operator' => env('LLM_ROUTE_SEED_OPERATOR'),
    'local_route_timeout_ms' => max(1_000, (int) env('LLM_LOCAL_ROUTE_TIMEOUT_MS', 180_000)),
    'max_concurrent_candidates_per_document' => (int) env('LLM_MAX_CONCURRENT_CANDIDATES_PER_DOCUMENT', 5),

    'receipts' => [
        'disk' => env('LLM_RECEIPTS_DISK'),
        'prefix' => env('LLM_RECEIPTS_PREFIX', 'llm-receipts/v2'),
    ],

    'analysis_runtime' => [
        'dir' => env('ANALYSIS_RUNTIME_DIR', 'analysis-runtime'),
        'retention_days' => max(1, (int) env('ANALYSIS_RUNTIME_RETENTION_DAYS', 30)),
    ],

    // Explicit operator-provisioned identities/pricing. Empty configuration creates no paid work.
    'analysis_profile' => env('LLM_ANALYSIS_PROFILE'),
    'profiles_json' => env('LLM_ANALYSIS_PROFILES_JSON', '{}'),
    'agenthub' => [
        'enabled' => (bool) env('AGENTHUB_ENABLED', false),
        'webhook_callback_base_url' => env('AGENTHUB_WEBHOOK_CALLBACK_BASE_URL', 'http://app:8080'),
        'doc_kit_binary' => env('AGELTO_DOC_KIT_BINARY'),
        'attach_reference_bundle' => (bool) env('AGENTHUB_ATTACH_REFERENCE_BUNDLE', false),
        'connections' => [
            'default' => [
                'origin' => env('AGENTHUB_BASE_URL', ''),
                'estimate_validator_preset' => env('AGENTHUB_ESTIMATE_VALIDATOR_PRESET'),
                'credential_key' => 'agenthub_default',
                'webhook_secret_key' => 'agenthub_webhook_secret',
                'webhook_require_signed_connection' => filter_var(env('AGENTHUB_WEBHOOK_REQUIRE_SIGNED_CONNECTION', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
                'webhook_url' => env('AGENTHUB_WEBHOOK_URL', ''),
                'budget_account' => env('AGENTHUB_BUDGET_ACCOUNT', 'agenthub-default'),
                'request_timeout_seconds' => (int) env('AGENTHUB_REQUEST_TIMEOUT', 60),
                'poll_interval_seconds' => (int) env('AGENTHUB_POLL_INTERVAL', 5),
                'max_wait_seconds' => (int) env('AGENTHUB_MAX_WAIT_SECONDS', 1260),
                'max_upload_bytes' => (int) env('AGENTHUB_MAX_UPLOAD_BYTES', 52_428_800),
            ],
        ],
    ],

    'credentials' => [
        'agenthub_default' => env('AGENTHUB_CLIENT_TOKEN', ''),
        'agenthub_webhook_secret' => env('AGENTHUB_WEBHOOK_SECRET', ''),
        'primary' => env('GEMINI_API_KEY', ''),
        'gemini' => env('GEMINI_API_KEY', ''),
        'openai' => env('OPENAI_API_KEY', ''),
        'openai_admin' => env('OPENAI_ADMIN_KEY', ''),
        'openai_compatible' => env('OPENAI_COMPATIBLE_API_KEY', ''),
        ...$accountCredentials,
    ],

    'direct_batch' => [
        'enabled' => filter_var(env('LLM_DIRECT_BATCH_ENABLED', false), FILTER_VALIDATE_BOOL),
        'allowed_purposes' => ['screening', 'discovery', 'rows'],
        'max_items' => max(1, min(1000, (int) env('LLM_DIRECT_BATCH_MAX_ITEMS', 50))),
        'max_openai_bytes' => max(1024, min(48_000_000, (int) env('LLM_DIRECT_BATCH_MAX_OPENAI_BYTES', 8_000_000))),
        'max_gemini_bytes' => max(1024, min(7_500_000, (int) env('LLM_DIRECT_BATCH_MAX_GEMINI_BYTES', 4_000_000))),
        'max_active_batches_per_account' => max(1, (int) env('LLM_DIRECT_BATCH_MAX_ACTIVE_PER_ACCOUNT', 4)),
        'collect_window_seconds' => max(0, (int) env('LLM_DIRECT_BATCH_COLLECT_WINDOW_SECONDS', 15)),
        'poll_interval_seconds' => max(1, (int) env('LLM_DIRECT_BATCH_POLL_INTERVAL_SECONDS', 15)),
        'max_poll_interval_seconds' => max(5, (int) env('LLM_DIRECT_BATCH_MAX_POLL_INTERVAL_SECONDS', 300)),
        'openai_provider_deadline_seconds' => max(60, (int) env('LLM_DIRECT_BATCH_OPENAI_DEADLINE_SECONDS', 86400)),
        'gemini_provider_deadline_seconds' => max(60, (int) env('LLM_DIRECT_BATCH_GEMINI_DEADLINE_SECONDS', 172800)),
        'reconcile_clock_skew_seconds' => max(0, (int) env('LLM_DIRECT_BATCH_RECONCILE_CLOCK_SKEW_SECONDS', 300)),
        'reconcile_max_pages' => max(1, (int) env('LLM_DIRECT_BATCH_RECONCILE_MAX_PAGES', 20)),
        'reconcile_deadline_seconds' => max(60, (int) env('LLM_DIRECT_BATCH_RECONCILE_DEADLINE_SECONDS', 3600)),
        'financial_recovery_grace_seconds' => max(60, (int) env('LLM_DIRECT_BATCH_FINANCIAL_GRACE_SECONDS', 14400)),
        'processor_lease_seconds' => max(15, (int) env('LLM_DIRECT_BATCH_PROCESSOR_LEASE_SECONDS', 120)),
        'settlement_chunk_size' => max(1, min(100, (int) env('LLM_DIRECT_BATCH_SETTLEMENT_CHUNK_SIZE', 25))),
    ],
];
