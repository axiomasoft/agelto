<?php

declare(strict_types=1);

return [
    'supervisor' => ['lease_seconds' => 60, 'commit_budget_seconds' => 10, 'skew_margin_seconds' => 3],
    'delivery' => [
        'lease_seconds' => 120,
        'commit_budget_seconds' => 10,
        'skew_margin_seconds' => 5,
        // Total budget for one mail send, including retries internal to the selected transport.
        'mail_transport_seconds' => 105,
    ],
    'dead_man_url' => env('OPS_DEAD_MAN_URL'),
    'delivery_heartbeat_url' => env('OPS_DELIVERY_HEARTBEAT_URL'),
];
