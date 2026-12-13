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

        return false;
    }

    public function isChallengeResponse(string $body, ?string $setCookie = null, ?PlatformCode $platform = null): bool
    {
        foreach ($this->detectors($platform) as $detector) {
            if ($detector->isChallengeResponse($body, $setCookie)) {
                return true;
            }
        }

        return false;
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

        $matchedDefinition = false;
        $resolved = [];
        foreach ($this->registry->all() as $definition) {
            if ($definition->code->value !== $platform->value) {
                continue;
            }
            $matchedDefinition = true;
            if ($definition->challengeDetector === null) {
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

        if ($matchedDefinition) {
            return $resolved;
        }

        return $this->fallbackDetectors();
    }

    /** @return list<PlatformChallengeDetector> */
    private function fallbackDetectors(): array
    {
        if (! $this->container->bound('config')) {
            return [];
        }

        $config = $this->container->make('config');
        $classes = $config->get('platforms.fallback_challenge_detectors', []);
        if (! is_array($classes)) {
            return [];
        }

        $resolved = [];
        foreach ($classes as $index => $detectorClass) {
            if (! is_string($detectorClass) || $detectorClass === '') {
                continue;
            }
            $detector = $this->container->make($detectorClass);
            if (! $detector instanceof PlatformChallengeDetector) {
                throw new InvalidPlatformDefinition(
                    'platforms.fallback_challenge_detectors.'.$index.': incompatible container binding.',
                );
            }
            $resolved[] = $detector;
        }

        return $resolved;
    }
}
