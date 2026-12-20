<?php

declare(strict_types=1);

use App\Support\SecretValue;

$secret = [SecretValue::class, 'resolve'];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'http' => ['connect_timeout' => 5, 'timeout' => (int) env('AWS_HTTP_TIMEOUT', 60)],
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => $secret('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'stream_reads' => true,
            'throw' => true,
            'report' => false,
        ],

        // Эталонный корпус смет: курируемые файлы живут на СВОЁМ диске/бакете,
        // отдельно от рабочих документов закупок (`documents.disk`), чтобы retention/ILM
        // и чистки прод-документов не задевали корпус. Локально — обычная папка, на проде — свой
        // бакет MinIO (те же креды, что у `s3`).
        'estimates' => [
            'driver' => 'local',
            'root' => storage_path('app/private/estimates'),
            'throw' => false,
            'report' => false,
        ],

        'estimates_s3' => [
            'driver' => 's3',
            'http' => ['connect_timeout' => 5, 'timeout' => (int) env('AWS_HTTP_TIMEOUT', 60)],
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => $secret('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_ESTIMATES_BUCKET', 'agelto-estimates'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'stream_reads' => true,
            'throw' => true,
            'report' => false,
        ],

        'intel_s3' => [
            'driver' => 's3',
            'http' => ['connect_timeout' => 5, 'timeout' => (int) env('AWS_HTTP_TIMEOUT', 60)],
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => $secret('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_INTEL_BUCKET', 'agelto-intel'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'stream_reads' => true,
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
