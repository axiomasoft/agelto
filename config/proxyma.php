<?php

declare(strict_types=1);

use App\Services\Procurement\Proxyma\Panel\AgeltoExtensionPlugin;
use App\Support\SecretValue;

return [
    'connection' => env('DB_CONNECTION', 'pgsql'),
    'wire' => ['digest_key' => SecretValue::resolve(name: 'PROXYMA_WIRE_DIGEST_KEY', default: env('PROXYMA_WIRE_DIGEST_KEY'))],
    'scheduler' => ['enabled' => false],
    // Pinned Proxyma rejects ticketTtlMs above 60000 at boot, so the default stays at its ceiling.
    'queue' => ['ticketTtlMs' => (int) env('PROXYMA_QUEUE_TICKET_TTL_MS', 60_000)],
    'extensions' => [
        'approved_providers' => ['agelto' => AgeltoExtensionPlugin::class],
        'providers' => ['agelto'],
        'policy_definitions' => [],
        'route_strategies' => [],
        'outcome_policies' => [],
        'route_filters' => [],
        'budget_contributors' => [],
        'locked_admission_guards' => ['agelto.adapter'],
        'observers' => [],
    ],
];
