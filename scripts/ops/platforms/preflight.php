<?php

declare(strict_types=1);

// Explicit allowlist. No application or CLI value is interpolated into a path.
return [
    'legacy' => 'eis-2025',
    'presets' => [
        'eis-2025' => [
            'platform' => 'eis', 'profile' => '1', 'kind' => 'archive',
            'from' => '2025-01-01', 'to' => '2025-12-31', 'expect-profile-version' => '1',
            'browsehub-acks' => '7',
        ],
    ],
    'checks' => [
        'eis' => __DIR__.'/eis.php',
    ],
];
