<?php

declare(strict_types=1);

use App\Services\Platforms\Eis\Documents\PlatformChallengeProfileProvider;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Platforms\Eis\Validators\EisChallengeDetector;
use App\Services\Procurement\BrowseHub\PlatformRedirectHosts;

return [
    // Nested config/platforms/<code>.php is loaded under platforms.<code>.
    'legacy_document_platform' => EisDefinition::CODE,
    'browsehub' => [
        'profiles' => PlatformChallengeProfileProvider::class,
        'redirects' => PlatformRedirectHosts::class,
        'redirect_slot' => 'agelto.platform-redirect-hosts',
    ],
    'fallback_challenge_detectors' => [
        EisChallengeDetector::class,
    ],
    'budget_presets' => [
        'eis-listing-safe' => [
            'emission_interval_us' => 3_000_000, // 20 req/min
            'burst' => 1,
            'max_inflight' => 1,
            'description' => 'ЕИС listing: консервативный сбор списка закупок',
        ],
        'eis-detail-safe' => [
            'emission_interval_us' => 2_000_000, // 30 req/min
            'burst' => 2,
            'max_inflight' => 2,
            'description' => 'ЕИС detail: умеренный сбор карточек (~10 документов на 1 карточку)',
        ],
        'eis-download-balanced' => [
            'emission_interval_us' => 1_000_000, // 60 req/min
            'burst' => 4,
            'max_inflight' => 6,
            'description' => 'ЕИС download: повышенная пропускная способность под ~10x поток документов',
        ],
    ],
    'definitions' => [
        EisDefinition::CODE => EisDefinition::class,
    ],
];
