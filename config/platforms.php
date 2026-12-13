<?php

declare(strict_types=1);

use App\Services\Platforms\Eis\Documents\EisRedirectHostsResolver;
use App\Services\Platforms\Eis\Documents\PlatformChallengeProfileProvider;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Platforms\Eis\Validators\EisChallengeDetector;

return [
    // Nested config/platforms/<code>.php is loaded under platforms.<code>.
    'browsehub' => [
        'profiles' => PlatformChallengeProfileProvider::class,
        'redirects' => EisRedirectHostsResolver::class,
        'redirect_slot' => 'agelto.eis-redirect-hosts',
    ],
    'fallback_challenge_detectors' => [
        EisChallengeDetector::class,
    ],
    'definitions' => [
        'eis' => EisDefinition::class,
    ],
];
