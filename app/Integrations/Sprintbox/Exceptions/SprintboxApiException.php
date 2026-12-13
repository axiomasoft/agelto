<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Exceptions;

use App\Integrations\Sprintbox\Enums\SprintboxErrorReason;
use Throwable;

class SprintboxApiException extends SprintboxException
{
    public readonly ?string $apiErrorDescription;

    /** @var array<string, mixed>|null */
    public readonly ?array $responseBody;

    /**
     * @param  array<string, mixed>|null  $responseBody
     * @param  list<string>  $secrets
     */
    public function __construct(
        public readonly string $endpoint,
        public readonly int $httpStatus,
        public readonly ?string $apiErrorCode = null,
        ?string $apiErrorDescription = null,
        ?array $responseBody = null,
        ?Throwable $previous = null,
        array $secrets = [],
        ?SprintboxErrorReason $reason = null,
    ) {
        $this->apiErrorDescription = $apiErrorDescription !== null
            ? self::maskSecrets($apiErrorDescription, $secrets)
            : null;
        $this->responseBody = $responseBody !== null
            ? self::maskArray($responseBody, $secrets)
            : null;

        $details = $this->apiErrorDescription ?? 'Unknown API error';
        $codePart = $apiErrorCode !== null && $apiErrorCode !== '' ? " [{$apiErrorCode}]" : '';
        $message = sprintf(
            'Sprintbox API error on %s (HTTP %d)%s: %s',
            $endpoint,
            $httpStatus,
            $codePart,
            $details,
        );

        $resolvedReason = $reason ?? match (true) {
            in_array($httpStatus, [401, 403], true) => SprintboxErrorReason::Auth,
            $httpStatus === 429 => SprintboxErrorReason::RateLimit,
            $apiErrorCode !== null && str_contains(strtoupper($apiErrorCode), 'AUTH') => SprintboxErrorReason::Auth,
            default => SprintboxErrorReason::ApiError,
        };

        parent::__construct($message, $httpStatus, $previous, $secrets, $resolvedReason);
    }
}
