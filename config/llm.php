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
                'webhook_url' => env('AGENTHUB_WEBHOOK_URL', ''),
                'budget_account' => env('AGENTHUB_BUDGET_ACCOUNT', 'agenthub-default'),
                'request_timeout_seconds' => (int) env('AGENTHUB_REQUEST_TIMEOUT', 60),
                'poll_interval_seconds' => (int) env('AGENTHUB_POLL_INTERVAL', 5),
                'max_wait_seconds' => (int) env('AGENTHUB_MAX_WAIT_SECONDS', 540),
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
];
