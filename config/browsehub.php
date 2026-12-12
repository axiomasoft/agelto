<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceJsonDepthMiddleware;
use App\Http\Middleware\ObserveDesktopTraffic;
use App\Support\SecretValue;

$s3Endpoint = env('BROWSEHUB_S3_UPLOAD_ENDPOINT', env('DESKTOP_S3_UPLOAD_ENDPOINT'));
$multipartDefault = is_string($s3Endpoint) && trim($s3Endpoint) !== '';
$expectedPartitions = env('BROWSEHUB_CENTRIFUGO_NUM_PARTITIONS');
$documentsDisk = env('DOCUMENTS_DISK', env('BROWSEHUB_STORAGE_DISK', 's3'));

return [
    // Null keeps the host's default database connection so observer locks share one transaction.
    'connection' => null,
    'schema' => env('BROWSEHUB_DB_SCHEMA'),
    'table_prefix' => 'bh_',

    'routes' => [
        'prefix' => 'api/browsehub/v1',
        'middleware' => [ObserveDesktopTraffic::class, EnforceJsonDepthMiddleware::class],
        'rate_limit_per_minute' => 240,
        'upload_rate_limit_per_minute' => 120,
        'centrifugo_rate_limit_per_minute' => 2400,
    ],

    'tasks' => [
        'default_lease_seconds' => 180,
        'max_lease_seconds' => 600,
        'lease_grace_seconds' => 30,
        'max_attempts' => 3,
        'claim_retries' => 3,
        'default_max_bytes' => 268435456,
        'allow_private_targets' => filter_var(env('BROWSEHUB_ALLOW_PRIVATE_TARGETS', false), FILTER_VALIDATE_BOOL),
        'allowed_hosts' => [
            'zakupki.gov.ru',
            'filestore.zakupki.gov.ru',
            'epz.zakupki.gov.ru',
            'storage.zakupki.gov.ru',
        ],
    ],

    'storage' => [
        'disk' => is_string($documentsDisk) && trim($documentsDisk) !== '' ? trim($documentsDisk) : 's3',
        'prefix' => 'browsehub-artifacts',
    ],

    's3_multipart' => [
        'enabled' => filter_var(env('BROWSEHUB_S3_MULTIPART_ENABLED', $multipartDefault), FILTER_VALIDATE_BOOL),
        'upload_endpoint' => is_string($s3Endpoint) && trim($s3Endpoint) !== '' ? trim($s3Endpoint) : null,
        'disk' => env('BROWSEHUB_S3_DISK', is_string($documentsDisk) && trim($documentsDisk) !== '' ? trim($documentsDisk) : 's3'),
        'part_size_bytes' => 8388608,
        'max_bytes' => 268435456,
        'upload_ttl_seconds' => 600,
        'staging_prefix' => 'staging',
    ],

    'centrifugo' => [
        'push_enabled' => filter_var(env('BROWSEHUB_CENTRIFUGO_PUSH', env('DESKTOP_CENTRIFUGO_PUSH', false)), FILTER_VALIDATE_BOOL),
        'proxy_token' => (string) (SecretValue::resolve('BROWSEHUB_CENTRIFUGO_PROXY_TOKEN') ?? SecretValue::resolve('DESKTOP_CENTRIFUGO_PROXY_TOKEN', '')),
        // Transitional namespaces until PR 5.1 retires legacy desktop:# stations.
        'channel_namespaces' => ['browsehub', 'desktop'],
        'outbox_channel' => 'browsehub_control_outbox',
        'partitions' => 1,
        'expected_partitions' => is_string($expectedPartitions) && trim($expectedPartitions) !== '' ? (int) trim($expectedPartitions) : null,
        'rpc_rate_limit_per_minute' => 240,
    ],

    'proxy_mode' => 'provider',

    'static_proxy' => [
        'enforce_unique_route_per_workstation' => true,
        'pools' => [],
        'routes' => [],
    ],

    'challenge_profiles' => [],

    'locks' => [
        'lock_timeout' => '2s',
        'statement_timeout' => '10s',
        'upload_prefix' => 'browsehub.task_upload:',
    ],
];
