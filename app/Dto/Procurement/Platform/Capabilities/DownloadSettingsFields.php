<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Platform\Capabilities;

/** A platform may opt in to its own four transport settings. */
final readonly class DownloadSettingsFields
{
    public function __construct(
        public string $mode,
        public string $route,
        public string $maxFailures,
        public string $immediateFallback,
    ) {}
}
