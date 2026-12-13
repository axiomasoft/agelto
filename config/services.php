<?php

declare(strict_types=1);

use App\Support\SecretValue;

$secret = [SecretValue::class, 'resolve'];

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => $secret('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Telegram-транспорт PipelineAlert; без настройки алерт записывается в лог.
    'telegram' => [
        'bot_token' => $secret('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'desktop_centrifugo' => [
        'proxy_token' => $secret('DESKTOP_CENTRIFUGO_PROXY_TOKEN'),
        'push_enabled' => env('DESKTOP_CENTRIFUGO_PUSH', false),
    ],

    'desktop_s3' => [
        'upload_endpoint' => env('DESKTOP_S3_UPLOAD_ENDPOINT'),
    ],

    'sprintbox' => [
        'base_url' => env('SPRINTBOX_API_BASE_URL', 'https://api.from.sh/sprintbox'),
        'login' => $secret('SPRINTBOX_API_LOGIN'),
        'api_key' => $secret('SPRINTBOX_API_KEY'),
        'timeout' => (int) env('SPRINTBOX_API_TIMEOUT', 30),
        'retry_times' => (int) env('SPRINTBOX_API_RETRY_TIMES', 3),
        'retry_sleep_ms' => (int) env('SPRINTBOX_API_RETRY_SLEEP_MS', 500),
    ],

];
