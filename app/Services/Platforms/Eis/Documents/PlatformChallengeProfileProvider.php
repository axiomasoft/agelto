<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Documents;

use App\Services\Platforms\Eis\EisDefinition;
use BrowseHub\Configuration\ChallengeProfilesOptions;
use BrowseHub\Contracts\Challenges\ChallengeProfileProvider;
use BrowseHub\Domain\Dto\ChallengeMarker;
use BrowseHub\Domain\Dto\ChallengeProfile;
use BrowseHub\Infrastructure\Challenges\ChallengeProfileValidator;
use Override;

/**
 * Provides validated {@see ChallengeProfile} v1 definitions for Agelto platforms (e.g. `eis`).
 */
final readonly class PlatformChallengeProfileProvider implements ChallengeProfileProvider
{
    /** @var array<string, ChallengeProfile> */
    private array $profiles;

    public function __construct(ChallengeProfilesOptions $options)
    {
        $validator = new ChallengeProfileValidator;
        $profiles = $options->profiles;

        if (! array_key_exists(EisDefinition::CODE, $profiles)) {
            $profiles[EisDefinition::CODE] = $validator->validate(
                new ChallengeProfile(
                    schemaVersion: 1,
                    profileKey: EisDefinition::CODE,
                    bodyPrefixBytes: 8192,
                    cookieSyncDomains: ['zakupki.gov.ru'],
                    sessionCookiePrefixes: ['techaro.lol-anubis-'],
                    acceptLanguage: 'ru-RU,ru;q=0.9',
                    challengeMarkers: [
                        new ChallengeMarker(type: 'substring_ci', value: 'id="anubis_challenge"'),
                        new ChallengeMarker(type: 'substring_ci', value: "id='anubis_challenge'"),
                        new ChallengeMarker(type: 'substring_ci', value: '/.within.website/x/'),
                    ],
                    errorPageMarkers: [
                        new ChallengeMarker(type: 'substring_ci', value: '503 service temporarily unavailable'),
                    ],
                    allowHtmlMarker: null,
                    disallowHtmlWhenBinary: true,
                    maxEmptyBodyRetries: 2,
                ),
                $options->forbiddenCookieSuffixes,
            );
        }

        $this->profiles = $profiles;
    }

    #[Override]
    public function find(string $profileKey): ?ChallengeProfile
    {
        return $this->profiles[$profileKey] ?? null;
    }

    /** @return array<string, ChallengeProfile> */
    #[Override]
    public function all(): array
    {
        return $this->profiles;
    }
}
