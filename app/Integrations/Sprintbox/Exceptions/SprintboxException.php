<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Exceptions;

use App\Integrations\Sprintbox\Enums\SprintboxErrorReason;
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
        public readonly SprintboxErrorReason $reason = SprintboxErrorReason::ApiError,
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

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @param  list<string>  $secrets
     * @return array<TKey, mixed>
     */
    public static function maskArray(array $data, array $secrets): array
    {
        $masked = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/pass(word)?|secret|token|private_?key|auth[_-]?key|api[_-]?key/i', $key) === 1) {
                $masked[$key] = '***';

                continue;
            }

            if (is_array($value)) {
                $masked[$key] = self::maskArray($value, $secrets);
            } elseif (is_string($value)) {
                $masked[$key] = self::maskSecrets($value, $secrets);
            } else {
                $masked[$key] = $value;
            }
        }

        return $masked;
    }
}
