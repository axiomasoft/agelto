<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Exceptions;

use RuntimeException;
use Throwable;

class SprintboxException extends RuntimeException
{
    /**
     * @param  list<string>  $secrets
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        array $secrets = [],
    ) {
        parent::__construct(self::maskSecrets($message, $secrets), $code, $previous);
    }

    /**
     * @param  list<string>  $secrets
     */
    public static function maskSecrets(string $text, array $secrets): string
    {
        $masked = $text;

        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $masked = str_replace($secret, '***', $masked);
            }
        }

        return $masked;
    }
}
