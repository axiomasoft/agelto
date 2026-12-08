<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Enums\Llm\ProviderTransportFailure;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\TransportFailure;

/** Raw bounded receipt is financial evidence, never safe telemetry or publication authority. */
final readonly class ProviderTransportOutcome
{
    /**
     * @param  array<string, list<string>>  $headers
     * @param  array<string, int|float>|null  $stats
     */
    public function __construct(
        public string $physicalCallId,
        public ?int $status,
        private ?string $body,
        public ?ProviderTransportFailure $failure,
        public array $headers = [],
        public int $wireBytes = 0,
        public int $entityBytes = 0,
        public bool $wireMeasured = false,
        public int $curlCode = 0,
        public ?array $stats = null,
        public ?AttemptResult $networkResult = null,
    ) {
        if (($status === null) !== ($body === null)
            || ($status === null) === ($failure === null)
            || min($wireBytes, $entityBytes) < 0
            || $curlCode < 0) {
            throw new \InvalidArgumentException('Transport has exactly one typed outcome.');
        }
    }

    public function body(): ?string
    {
        return $this->body;
    }

    /** @var list<int> */
    private const array PRE_SEND_CONNECT_CURL_CODES = [
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
        CURLE_SSL_CONNECT_ERROR,
    ];

    /** @var list<int> */
    private const array PRE_SEND_TLS_CURL_CODES = [
        CURLE_SSL_CONNECT_ERROR,
        51, // CURLE_PEER_FAILED_VERIFICATION
        CURLE_SSL_CERTPROBLEM,
        CURLE_SSL_CIPHER,
        CURLE_SSL_CACERT,
        CURLE_SSL_CACERT_BADFILE,
        83, // CURLE_SSL_ISSUER_ERROR
        CURLE_SSL_PINNEDPUBKEYNOTMATCH,
        91, // CURLE_SSL_INVALIDCERTSTATUS
    ];

    /** @var list<int> */
    private const array PRE_SEND_PROXY_CURL_CODES = [
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
        CURLE_SSL_CONNECT_ERROR,
        51,
        CURLE_SSL_CERTPROBLEM,
        CURLE_SSL_CIPHER,
        CURLE_SSL_CACERT,
        CURLE_SSL_CACERT_BADFILE,
        67, // CURLE_LOGIN_DENIED
        83,
        CURLE_SSL_PINNEDPUBKEYNOTMATCH,
        91,
    ];

    public function isPreSendFailure(): bool
    {
        if ($this->status !== null || $this->failure === null || $this->wireBytes > 0 || $this->networkResult?->head !== null) {
            return false;
        }

        if (($this->networkResult?->metrics->firstByteMs ?? 0) > 0
            || (float) ($this->stats['starttransfer_time'] ?? 0) > 0.0) {
            return false;
        }

        if ($this->failure === ProviderTransportFailure::ProxyConnect) {
            if ($this->networkResult?->failure === TransportFailure::ProxyAuth
                && ($this->networkResult->metrics->tlsHandshakeMs ?? 0) === 0) {
                return true;
            }
            if ($this->curlCode !== 0 && ! in_array($this->curlCode, self::PRE_SEND_PROXY_CURL_CODES, true)) {
                return false;
            }
            if (($this->networkResult?->metrics->tlsHandshakeMs ?? 0) > 0
                && ! in_array($this->curlCode, self::PRE_SEND_TLS_CURL_CODES, true)) {
                return false;
            }

            return true;
        }

        if ($this->failure === ProviderTransportFailure::Deadline
            || $this->failure === ProviderTransportFailure::Tls) {
            return true;
        }

        return $this->failure === ProviderTransportFailure::Connection
            && in_array($this->curlCode, self::PRE_SEND_CONNECT_CURL_CODES, true);
    }

    /**
     * Requires positive evidence that request dispatch never occurred before releasing
     * a financial reservation as `not_sent` (fail-closed on ambiguous proxy disconnects).
     */
    public function hasPositivePreSendProof(): bool
    {
        if (! $this->isPreSendFailure()) {
            return false;
        }

        return match ($this->failure) {
            ProviderTransportFailure::Deadline => $this->curlCode === 0
                && $this->stats === null
                && $this->networkResult?->failure === TransportFailure::Cancelled
                && $this->networkResult->metrics === null,
            ProviderTransportFailure::Connection => in_array($this->curlCode, self::PRE_SEND_CONNECT_CURL_CODES, true),
            ProviderTransportFailure::Tls => in_array($this->curlCode, self::PRE_SEND_TLS_CURL_CODES, true),
            ProviderTransportFailure::ProxyConnect => ($this->networkResult?->failure === TransportFailure::ProxyAuth
                && ($this->networkResult->metrics->tlsHandshakeMs ?? 0) === 0)
                || in_array($this->curlCode, self::PRE_SEND_PROXY_CURL_CODES, true),
            default => false,
        };
    }

    /** @return array<string, bool|int|string|null> */
    public function __debugInfo(): array
    {
        return [
            'physical_call_id' => $this->physicalCallId,
            'status' => $this->status,
            'failure' => $this->failure?->value,
            'wire_bytes' => $this->wireBytes,
            'entity_bytes' => $this->entityBytes,
            'wire_measured' => $this->wireMeasured,
            'pre_send_failure' => $this->isPreSendFailure(),
        ];
    }
}
