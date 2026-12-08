<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Services\Procurement\Platform\Contracts\PlatformChallengeDetector;
use Illuminate\Contracts\Container\Container;

/** Resolves and evaluates registered platform challenge / transient HTML detectors without coupling core to adapters. */
final readonly class PlatformChallengeResolver
{
    public function __construct(
        private PlatformRegistry $registry,
        private Container $container,
    ) {}

    public function isChallengeHtml(string $body, ?PlatformCode $platform = null): bool
    {
        foreach ($this->detectors($platform) as $detector) {
            if ($detector->isChallengeHtml($body)) {
                return true;
            }
        }

        return self::matchesGenericAnubisHtml($body);
    }

    public function isChallengeResponse(string $body, ?string $setCookie = null, ?PlatformCode $platform = null): bool
    {
        foreach ($this->detectors($platform) as $detector) {
            if ($detector->isChallengeResponse($body, $setCookie)) {
                return true;
            }
        }

        return self::matchesGenericAnubisHtml($body)
            || ($setCookie !== null && preg_match('/techaro\.lol-anubis-/i', $setCookie) === 1);
    }

    public function isTransientErrorHtml(string $body, ?PlatformCode $platform = null): bool
    {
        foreach ($this->detectors($platform) as $detector) {
            if ($detector->isTransientErrorHtml($body)) {
                return true;
            }
        }

        if ($body === '') {
            return false;
        }
        if (stripos($body, '<html') === false && stripos($body, '<!doctype') === false && stripos($body, '<body') === false) {
            return false;
        }

        return stripos($body, '503 Service Temporarily Unavailable') !== false;
    }

    /** @return list<PlatformChallengeDetector> */
    private function detectors(?PlatformCode $platform): array
    {
        if ($platform === null) {
            return [];
        }

        $resolved = [];
        foreach ($this->registry->all() as $definition) {
            if ($definition->code->value !== $platform->value || $definition->challengeDetector === null) {
                continue;
            }
            $detector = $this->container->make($definition->challengeDetector);
            if (! $detector instanceof PlatformChallengeDetector) {
                throw new InvalidPlatformDefinition(
                    'platforms.definitions.'.$definition->code->value.'.challengeDetector: incompatible container binding.',
                );
            }
            $resolved[] = $detector;
        }

        return $resolved;
    }

    private static function matchesGenericAnubisHtml(string $body): bool
    {
        if ($body === '') {
            return false;
        }

        return str_contains($body, 'id="anubis_challenge"')
            || str_contains($body, "id='anubis_challenge'")
            || str_contains($body, '/.within.website/x/');
    }
}
