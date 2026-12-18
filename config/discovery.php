<?php

declare(strict_types=1);

return [
    'enabled' => in_array(env('DISCOVERY_ENABLED', false), [true, '1'], true),
    'actor_id' => env('DOCUMENT_DISCOVERY_ACTOR_ID'),
    'agenthub_target' => env('DISCOVERY_AGENTHUB_TARGET'),
    'storage_bytes' => (int) env('DISCOVERY_STORAGE_BYTES', 536870912),
    'bindings' => ['tech_spec' => 'tech_spec', 'estimate' => 'estimate'],
];
