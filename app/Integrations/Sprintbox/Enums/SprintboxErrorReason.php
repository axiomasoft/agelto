<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Enums;

enum SprintboxErrorReason: string
{
    case Network = 'network';
    case Timeout = 'timeout';
    case Auth = 'auth';
    case RateLimit = 'rate_limit';
    case ApiError = 'api_error';
    case InvalidResponse = 'invalid_response';
    case AmbiguousMutation = 'ambiguous_mutation';
}
