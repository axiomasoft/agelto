<?php

declare(strict_types=1);

return [
    'payload' => [
        'storage' => env('INTEL_PAYLOAD_STORAGE', 'inline_only'),
        'disk' => env('INTEL_PAYLOAD_DISK', 'intel_s3'),
        'inline_max_bytes' => (int) env('INTEL_PAYLOAD_INLINE_MAX_BYTES', 8192),
    ],

    'partitions' => [
        'premake_months' => 3,
        'gin_freeze_after_months' => 2,
    ],
];
