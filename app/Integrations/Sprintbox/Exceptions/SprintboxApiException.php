<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Exceptions;

use Throwable;

class SprintboxApiException extends SprintboxException
{
    /**
     * @param  array<string, mixed>|null  $responseBody
     * @param  list<string>  $secrets
     */
    public function __construct(
        public readonly string $endpoint,
        public readonly int $httpStatus,
        public readonly ?string $apiErrorCode = null,
        public readonly ?string $apiErrorDescription = null,
        public readonly ?array $responseBody = null,
        ?Throwable $previous = null,
        array $secrets = [],
    ) {
        $details = $apiErrorDescription ?? 'Unknown API error';
        $codePart = $apiErrorCode !== null && $apiErrorCode !== '' ? " [{$apiErrorCode}]" : '';
        $message = sprintf(
            'Sprintbox API error on %s (HTTP %d)%s: %s',
            $endpoint,
            $httpStatus,
            $codePart,
            $details,
        );

        parent::__construct($message, $httpStatus, $previous, $secrets);
    }
}
