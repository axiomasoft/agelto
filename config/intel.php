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

    'ir' => [
        'region_target' => env('INTEL_IR_REGION_TARGET'),
        'region_calls_per_version' => (int) env('INTEL_IR_REGION_CALLS_PER_VERSION', 0),
        'enabled' => (bool) env('INTEL_IR_ENABLED', false),
        'storage' => env('INTEL_IR_STORAGE', 'inline_zstd'),
        'disk' => env('INTEL_IR_DISK', 'intel_s3'),
        'region_dispatch' => false, // До приёмки P0-A запускать только в изолированных тестах.
        'schedule_replay' => (bool) env('INTEL_IR_SCHEDULE_REPLAY', false),
        'private_workbooks' => (bool) env('INTEL_IR_PRIVATE_WORKBOOKS', false),
        'private_preparations' => (bool) env('INTEL_IR_PRIVATE_PREPARATIONS', false),
        'group_frames' => (bool) env('INTEL_IR_GROUP_FRAMES', false),
        'zstd_level' => (int) env('INTEL_IR_ZSTD_LEVEL', 9),
    ],
];
