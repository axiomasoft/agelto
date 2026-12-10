<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

use App\Enums\Llm\ProviderErrorCode;
use App\Enums\Llm\ProviderErrorKind;

/**
 * Structured HTTP error classification for FinOps / routing / failover orchestration (P2.4).
 */
final readonly class ProviderErrorClassification
{
    public function __construct(
        public ProviderErrorKind $kind,
        public ?string $providerCode = null,
        public ?int $retryAfterSeconds = null,
        public bool $pauseBillingGroup = false,
        public bool $shouldFailFast = false,
        public ?ProviderErrorCode $errorCode = null,
    ) {
        if ($retryAfterSeconds !== null && $retryAfterSeconds < 0) {
            throw new \InvalidArgumentException('Retry-After seconds must be non-negative.');
        }
    }

    public function resolvedErrorCode(): ?ProviderErrorCode
    {
        return $this->errorCode ?? ProviderErrorCode::tryFromSignal($this->providerCode);
    }

    /**
     * Parses RFC 9110 Retry-After (delta-seconds or HTTP-date) from HTTP response headers.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public static function parseRetryAfterSeconds(array $headers, ?int $nowTimestamp = null): ?int
    {
        $raw = null;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'retry-after') {
                $raw = is_array($value) ? ($value[0] ?? null) : $value;
                break;
            }
        }
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{1,7}$/D', $trimmed) === 1) {
            return (int) $trimmed;
        }

        $parsed = strtotime($trimmed);
        if ($parsed === false) {
            return null;
        }
        $now = $nowTimestamp ?? time();

        return max(0, $parsed - $now);
    }
}
