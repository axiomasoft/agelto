<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

/** Platform-owned detection of anti-bot challenge and transient error HTML/cookie payloads. */
interface PlatformChallengeDetector
{
    public function isChallengeHtml(string $body): bool;

    public function isChallengeResponse(string $body, ?string $setCookie = null): bool;

    public function isTransientErrorHtml(string $body): bool;
}
