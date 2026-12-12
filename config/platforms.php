<?php

declare(strict_types=1);

use App\Services\Platforms\Eis\Documents\EisRedirectHostsResolver;
use App\Services\Platforms\Eis\Documents\PlatformChallengeProfileProvider;
use App\Services\Platforms\Eis\EisDefinition;

return [
    // Nested config/platforms/<code>.php is loaded under platforms.<code>.
    'browsehub' => [
        'profiles' => PlatformChallengeProfileProvider::class,
        'redirects' => EisRedirectHostsResolver::class,
        'redirect_slot' => 'agelto.eis-redirect-hosts',
    ],
    'definitions' => [
        'eis' => EisDefinition::class,
    ],
];
