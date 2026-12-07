<?php

declare(strict_types=1);

namespace App\Dto\Llm\Requests;

/**
 * Immutable inline base64 file attachment for wire codecs supporting input_file (e.g. OpenAI Responses PDF Vision).
 * Detail 'low' is prohibited for estimate documents; raw bytes are bounded to 50 MiB.
 */
final readonly class InlineFileAttachment
{
    public const int MAX_DECODED_BYTES = 52_428_800;

    public int $decodedBytes;

    public function __construct(
        public string $filename,
        public string $mimeType,
        public string $base64Data,
        public string $detail = 'high',
    ) {
        if ($filename === '' || strlen($filename) > 255 || preg_match('/[\r\n\x00\/\\\\"]/', $filename) === 1) {
            throw new \InvalidArgumentException('Invalid inline attachment filename.');
        }
        if (preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~D', $mimeType) !== 1) {
            throw new \InvalidArgumentException('Invalid inline attachment MIME type.');
        }
        if ($detail !== 'high') {
            throw new \InvalidArgumentException("Unsupported inline attachment detail '{$detail}': only 'high' is permitted.");
        }
        if ($base64Data === '' || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $base64Data) !== 1 || strlen($base64Data) % 4 !== 0) {
            throw new \InvalidArgumentException('Invalid inline attachment base64 payload.');
        }

        $decoded = base64_decode($base64Data, true);
        if (! is_string($decoded) || $decoded === '' || strlen($decoded) > self::MAX_DECODED_BYTES) {
            throw new \InvalidArgumentException('Inline attachment exceeds maximum allowed 50 MiB payload size.');
        }

        $this->decodedBytes = strlen($decoded);
    }

    public static function fromBytes(
        string $filename,
        string $bytes,
        string $mimeType = 'application/pdf',
        string $detail = 'high',
    ): self {
        if ($bytes === '' || strlen($bytes) > self::MAX_DECODED_BYTES) {
            throw new \InvalidArgumentException('Inline attachment bytes must be between 1 byte and 50 MiB.');
        }

        return new self(
            filename: $filename,
            mimeType: $mimeType,
            base64Data: base64_encode($bytes),
            detail: $detail,
        );
    }

    public function dataUri(): string
    {
        return 'data:'.$this->mimeType.';base64,'.$this->base64Data;
    }
}
