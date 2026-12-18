<?php

declare(strict_types=1);

return [
    'enabled' => in_array(env('DISCOVERY_ENABLED', false), [true, '1'], true),
    'actor_id' => env('DOCUMENT_DISCOVERY_ACTOR_ID'),
    'agenthub_target' => env('DISCOVERY_AGENTHUB_TARGET'),
    'lease_seconds' => 1200,
    'commit_budget_seconds' => 20,
    'skew_margin_seconds' => 10,
    // Set only to a guaranteed result retention period for the selected AgentHub.
    'result_retention_seconds' => (int) env('DISCOVERY_RESULT_RETENTION_SECONDS', 0),
    'storage_bytes' => (int) env('DISCOVERY_STORAGE_BYTES', 536870912),
    'bindings' => ['tech_spec' => 'tech_spec', 'estimate' => 'estimate'],
];
