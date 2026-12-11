<?php

declare(strict_types=1);

$agentHubBaseUrl = env('AGENTHUB_BASE_URL');
$billingExportDir = env('CONTROLLM_BILLING_EXPORT_DIR');
$receiptsDisk = env('LLM_RECEIPTS_DISK');

return [
    'connection' => env('DB_CONNECTION', 'pgsql'),
    'table_prefix' => env('CONTROLLM_TABLE_PREFIX', 'llm_'),

    'logging' => [
        'channel' => env('CONTROLLM_LOG_CHANNEL', 'process'),
    ],

    'receipts' => [
        'disk' => is_string($receiptsDisk) && trim($receiptsDisk) !== '' ? trim($receiptsDisk) : 'local',
        'prefix' => env('LLM_RECEIPTS_PREFIX', 'llm-receipts/v2'),
    ],

    'wire' => [
        'boundary_prefix' => 'agelto-',
        'connect_timeout_seconds' => 10,
        'total_timeout_seconds' => 120,
        'job_timeout_seconds' => 300,
        'allowed_private_hosts' => [],
    ],

    'agenthub' => [
        'enabled' => (bool) env('AGENTHUB_ENABLED', false),
        'webhook_route_enabled' => (bool) env('CONTROLLM_AGENTHUB_WEBHOOK_ROUTE_ENABLED', false),
        'webhook_secret' => (string) env('AGENTHUB_WEBHOOK_SECRET', ''),
        'default_preset' => 'structured-document-extractor',
        'default_client_id' => 'agelto',
        'base_url' => is_string($agentHubBaseUrl) && trim($agentHubBaseUrl) !== '' ? trim($agentHubBaseUrl) : null,
        'token' => (string) env('AGENTHUB_CLIENT_TOKEN', ''),
    ],

    'routing' => [
        'paid_fallback_exempt_purposes' => ['screening'],
        'max_failover_attempts' => 3,
        'alias_conflict' => 'throw',
    ],

    'billing' => [
        'currency' => 'USD',
        'export_directory' => is_string($billingExportDir) && trim($billingExportDir) !== '' ? trim($billingExportDir) : null,
    ],

    'locks' => [
        'prefix' => 'llm_routing',
    ],
];
