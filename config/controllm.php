<?php

declare(strict_types=1);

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
