<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Storage;

use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;

/**
 * Ссылка на сохранённый синтезированный payload (соответствует колонкам `intel_document_syntheses`).
 */
final readonly class StoredPayloadRef
{
    /**
     * @param  array<string, mixed>|null  $inlinePayload
     */
    public function __construct(
        public PayloadStorageCode $storage,
        public ?array $inlinePayload,
        public ?string $disk,
        public ?string $ref,
        public ?int $byteOffset,
        public ?int $byteLength,
        public string $sha256,
        public int $bytes,
    ) {}

    public function isInline(): bool
    {
        return $this->storage === PayloadStorageCode::Inline;
    }

    public function isExternal(): bool
    {
        return $this->storage === PayloadStorageCode::S3;
    }

    /**
     * @return array{
     *     payload_storage: int,
     *     payload_inline: array<string, mixed>|null,
     *     payload_disk: string|null,
     *     payload_ref: string|null,
     *     payload_byte_offset: int|null,
     *     payload_byte_length: int|null,
     *     payload_sha256: string,
     *     payload_bytes: int
     * }
     */
    public function toDatabaseColumns(): array
    {
        return [
            'payload_storage' => $this->storage->value,
            'payload_inline' => $this->inlinePayload,
            'payload_disk' => $this->disk,
            'payload_ref' => $this->ref,
            'payload_byte_offset' => $this->byteOffset,
            'payload_byte_length' => $this->byteLength,
            'payload_sha256' => $this->sha256,
            'payload_bytes' => $this->bytes,
        ];
    }
}
