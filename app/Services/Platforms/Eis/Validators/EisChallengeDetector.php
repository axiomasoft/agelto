<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Validators;

use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Procurement\Platform\Contracts\PlatformChallengeDetector;

final readonly class EisChallengeDetector implements PlatformChallengeDetector
{
    public function isChallengeHtml(string $body): bool
    {
        return EisDefaultParsingRules::isAnubisHtml($body);
    }

    public function isChallengeResponse(string $body, ?string $setCookie = null): bool
    {
        return EisDefaultParsingRules::isAnubisResponse($body, $setCookie);
    }

    public function isTransientErrorHtml(string $body): bool
    {
        return EisDefaultParsingRules::isTransientErrorHtml($body);
    }
}
