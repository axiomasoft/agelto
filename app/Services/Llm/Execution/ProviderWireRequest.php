<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Dto\Llm\Cache\ContextCacheKey;
use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderCapabilities;
use App\Enums\Llm\AuthHeaderScheme;
use App\Enums\Llm\OperationPurpose;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Support\Str;

/** Pure immutable wire, without credentials or any authority to send it. */
final readonly class ProviderWireRequest
{
    private const int MAX_JSON_BODY_BYTES = 8_650_752;

    /** Covers 50 MiB PDF uploads plus multipart headers/boundaries. */
    private const int MAX_FILE_UPLOAD_BODY_BYTES = 53_477_376;

    /** Covers up to 50 MiB inline base64-encoded PDF payloads plus JSON envelope. */
    private const int MAX_INLINE_PDF_JSON_BODY_BYTES = 73_400_320;

    private const array ALLOWED_JSON_HEADERS = [
        'OpenAI-Organization',
        'OpenAI-Project',
        'anthropic-version',
        'HTTP-Referer',
        'X-Title',
    ];

    public string $bodyHash;

    public string $fingerprint;

    public string $body;

    /**
     * @param  string|array<string, mixed>  $body  Raw wire bytes or a JSON object to encode and seal.
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public ProviderOperationPlan $operation,
        public string $method,
        public string $endpoint,
        public string $allowedOrigin,
        string|array $body,
        public string $contentType = 'application/json',
        public array $headers = [],
        public FileAssetKey|ContextCacheKey|null $assetKey = null,
        public ?ProviderCapabilities $capabilities = null,
        public AuthHeaderScheme $authScheme = AuthHeaderScheme::XGoogApiKey,
    ) {
        if (is_array($body) && $contentType !== 'application/json') {
            throw new \InvalidArgumentException('A structured wire body requires JSON content type.');
        }
        $this->body = is_array($body) ? CanonicalJson::encode($body) : $body;
        $url = parse_url($endpoint);
        $origin = parse_url($allowedOrigin);
        $maxBodyBytes = $this->maxBodyBytes($operation);
        $queryAllowed = ! isset($url['query'])
            || $url['query'] === 'updateMask=ttl'
            || preg_match('/^api-version=[a-zA-Z0-9._-]+$/D', $url['query']) === 1;

        if (! in_array($method, ['POST', 'GET', 'PATCH', 'DELETE'], true) || ! is_array($url) || ! is_array($origin)
            || ! isset($url['scheme'], $url['host']) || isset($url['user']) || isset($url['pass'])
            || ! $queryAllowed || isset($url['fragment'])
            || array_diff_key($origin, array_flip(['scheme', 'host', 'port'])) !== []
            || $url['scheme'] !== ($origin['scheme'] ?? null) || $url['host'] !== ($origin['host'] ?? null)
            || ($url['port'] ?? null) !== ($origin['port'] ?? null)
            || ! in_array($url['scheme'], ['http', 'https'], true) || strlen($this->body) > $maxBodyBytes) {
            throw new \InvalidArgumentException('Invalid sealed wire origin/method/body.');
        }
        if ($contentType === 'application/json') {
            if (is_string($body) && $body !== '') {
                json_decode($body, flags: JSON_THROW_ON_ERROR);
            } elseif ($this->body === '' && ! in_array($method, ['GET', 'DELETE'], true)) {
                throw new \InvalidArgumentException('Missing sealed JSON body.');
            }
            $this->assertAllowedHeaders($headers);
        } elseif ($operation->identity->purpose === OperationPurpose::FileUpload && $method === 'POST'
            && preg_match('/^multipart\/related; boundary=agelto-[a-f0-9]{64}$/D', $contentType) === 1
            && $headers === ['X-Goog-Upload-Protocol' => 'multipart']) {
            // Valid Gemini Files API multipart/related upload.
        } elseif ($operation->identity->purpose === OperationPurpose::FileUpload && $method === 'POST'
            && preg_match('/^multipart\/form-data; boundary=agelto-[a-f0-9]{64}$/D', $contentType) === 1) {
            $this->assertAllowedHeaders($headers);
        } else {
            throw new \InvalidArgumentException('Unsupported sealed media wire.');
        }
        $this->bodyHash = hash('sha256', $this->body);
        $this->fingerprint = hash('sha256', CanonicalJson::encode([
            'logical_key' => $operation->identity->logicalKey, 'context' => $operation->context->json,
            'purpose' => $operation->identity->purpose->value, 'task_purpose' => $operation->generation?->purpose->value, 'input' => $operation->identity->inputHash,
            'method' => $method, 'endpoint' => $endpoint, 'origin' => $allowedOrigin, 'body' => $this->bodyHash,
            'content_type' => $contentType, 'headers' => $headers, 'auth_scheme' => $authScheme->value,
            'asset_key' => $assetKey?->hash,
            'capabilities' => $capabilities === null ? null : [$capabilities->version, $capabilities->validUntil,
                $capabilities->files, $capabilities->explicitCache, $capabilities->implicitCache,
                $capabilities->minimumCacheTokens, $capabilities->maximumFileBytes, $capabilities->maximumTtlSeconds,
                $capabilities->apiSurface, $capabilities->evidence],
        ]));
    }

    public function assertOperation(ProviderOperationPlan $plan): void
    {
        if ($plan != $this->operation) {
            throw new \InvalidArgumentException('Wire does not belong to the pinned operation.');
        }
    }

    /** @return array<string, string> */
    public function preparedHeaders(#[\SensitiveParameter] string $apiKey, ?string $physicalCallId = null): array
    {
        if ($apiKey === '' || preg_match('/[\r\n\x00]/', $apiKey) === 1) {
            throw new \InvalidArgumentException('Invalid provider credential.');
        }

        $authHeader = match ($this->authScheme) {
            AuthHeaderScheme::XGoogApiKey => ['x-goog-api-key' => $apiKey],
            AuthHeaderScheme::Bearer => ['Authorization' => 'Bearer '.$apiKey],
            AuthHeaderScheme::XApiKey => ['x-api-key' => $apiKey],
        };

        $idempotency = [];
        if ($this->operation->context->provider === 'agenthub' && $this->endpoint === $this->allowedOrigin.'/v1/jobs') {
            if ($physicalCallId === null || ! Str::isUuid($physicalCallId)) {
                throw new \InvalidArgumentException('AgentHub submit requires a physical call ID.');
            }
            $idempotency['Idempotency-Key'] = $physicalCallId;
        }

        return [...$this->headers, ...$idempotency, 'Content-Type' => $this->contentType, ...$authHeader];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint];
    }

    private function maxBodyBytes(ProviderOperationPlan $operation): int
    {
        if ($operation->identity->purpose === OperationPurpose::FileUpload) {
            return self::MAX_FILE_UPLOAD_BODY_BYTES;
        }
        if ($operation->generation !== null && $operation->generation->inlineFiles !== []) {
            return self::MAX_INLINE_PDF_JSON_BODY_BYTES;
        }

        return self::MAX_JSON_BODY_BYTES;
    }

    /** @param array<string, string> $headers */
    private function assertAllowedHeaders(array $headers): void
    {
        foreach ($headers as $headerName => $headerValue) {
            if (! in_array($headerName, self::ALLOWED_JSON_HEADERS, true)
                || $headerValue === ''
                || preg_match('/[\r\n\x00]/', $headerValue) === 1) {
                throw new \InvalidArgumentException('Unsupported JSON wire headers.');
            }
        }
    }
}
