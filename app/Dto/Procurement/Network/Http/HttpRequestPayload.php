<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Network\Http;

/** Runtime-only payload; secrets are never persisted in request DTO/hash/evidence as plaintext. */
final readonly class HttpRequestPayload
{
    public const int MAX_STREAM_WIRE_BYTES = 53_477_376;

    /** @var array<string, string> */
    public array $headers;

    /**
     * @param  array<string, string>  $headers
     * @param  resource|null  $bodyStream
     */
    public function __construct(
        array $headers = [],
        public ?string $body = null,
        public mixed $bodyStream = null,
        public ?string $bodySha256 = null,
        public ?int $bodyLength = null,
    ) {
        if ($body !== null && $bodyStream !== null) {
            throw new \InvalidArgumentException('Payload cannot carry both a buffered body string and a body stream.');
        }
        if ($body !== null) {
            $actualBytes = strlen($body);
            if ($actualBytes > self::MAX_STREAM_WIRE_BYTES) {
                throw new \InvalidArgumentException('Payload body exceeds 51 MiB wire limit.');
            }
            if ($bodyLength !== null && ($bodyLength < 0 || $bodyLength > self::MAX_STREAM_WIRE_BYTES || $bodyLength !== $actualBytes)) {
                throw new \InvalidArgumentException('Payload body length is invalid or exceeds 51 MiB wire limit.');
            }
        }
        if ($bodyStream !== null) {
            if (! is_resource($bodyStream)) {
                throw new \InvalidArgumentException('Payload bodyStream must be a readable stream resource.');
            }
            $meta = stream_get_meta_data($bodyStream);
            if (! $meta['seekable']) {
                throw new \InvalidArgumentException('Payload bodyStream must be a seekable stream resource.');
            }
            if ($bodyLength !== null && ($bodyLength < 0 || $bodyLength > self::MAX_STREAM_WIRE_BYTES)) {
                throw new \InvalidArgumentException('Payload stream length exceeds 51 MiB wire limit.');
            }
            $stat = fstat($bodyStream);
            if (is_array($stat) && $stat['size'] > self::MAX_STREAM_WIRE_BYTES) {
                throw new \InvalidArgumentException('Payload stream exceeds 51 MiB wire limit.');
            }
        }
        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower($name);
            if (preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/D', $name) !== 1 || preg_match('/[\r\n\x00]/', $value)
                || in_array($name, ['host', 'connection', 'content-length', 'transfer-encoding', 'proxy-authorization', 'accept-encoding'], true)) {
                throw new \InvalidArgumentException('Invalid or transport-owned request header.');
            }
            $normalized[$name] = $value;
        }
        $this->headers = $normalized;
    }

    public function acrossOrigin(): self
    {
        return new self(array_intersect_key($this->headers, array_flip(['accept', 'user-agent'])));
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('Runtime outbound bindings cannot be serialized.');
    }
}
