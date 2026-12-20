<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Storage;

use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use RuntimeException;

/**
 * Хранилище очищенных синтезированных JSON-полезных нагрузок `agelto_intel` (S11 §1, §4).
 *
 * Инварианты:
 * - По умолчанию (`INTEL_PAYLOAD_STORAGE=inline_only`, Год 1) всегда хранит payload inline
 *   без единого обращения к S3 даже при размере > 8 КБ.
 * - В режиме `hybrid_s3` при превышении `inline_max_bytes` (или `$forceExternal = true`)
 *   сжимает канонический JSON кодеком `zstd` (с тестируемым fallback на `gzip`) и пишет
 *   прямым `put()` в объектное хранилище.
 * - Строго запрещает `files()` / `allFiles()` / `directories()` / `ListObjectsV2`.
 * - На чтении (`get()`) всегда сверяет `payload_sha256` и выбрасывает `PayloadIntegrityException`
 *   при подмене даже 1 байта.
 * - `delete()` идемпотентен при повторном удалении уже отсутствующего S3-ключа (152-ФЗ retry).
 */
final readonly class AnalysisPayloadStore
{
    public const string MODE_INLINE_ONLY = 'inline_only';

    public const string MODE_HYBRID_S3 = 'hybrid_s3';

    private const string ZSTD_MAGIC = "\x28\xB5\x2F\xFD";

    private const string GZIP_MAGIC = "\x1F\x8B";

    private const int ZSTD_COMPRESSION_LEVEL = 3;

    private const int GZIP_COMPRESSION_LEVEL = 6;

    /**
     * @param  null|Closure(string): Filesystem  $diskResolver
     */
    public function __construct(
        private ?string $storageMode = null,
        private ?string $diskName = null,
        private ?int $inlineMaxBytes = null,
        private ?bool $zstdEnabled = null,
        private ?Closure $diskResolver = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function put(array $payload, string $keyPrefix, bool $forceExternal = false): StoredPayloadRef
    {
        $canonical = $this->canonicalizeObject($payload);
        $canonicalJson = $this->encodeCanonicalJson($canonical);
        $payloadBytes = strlen($canonicalJson);
        $payloadSha256 = hash('sha256', $canonicalJson);

        $mode = $this->resolveStorageMode();
        $inlineMaxBytes = $this->resolveInlineMaxBytes();

        $storeExternal = $mode === self::MODE_HYBRID_S3
            && ($forceExternal || $payloadBytes > $inlineMaxBytes);

        if (! $storeExternal) {
            return new StoredPayloadRef(
                storage: PayloadStorageCode::Inline,
                inlinePayload: $canonical,
                disk: null,
                ref: null,
                byteOffset: null,
                byteLength: null,
                sha256: $payloadSha256,
                bytes: $payloadBytes,
            );
        }

        $prefix = $this->normalizeKeyPrefix($keyPrefix);
        [$compressed, $extension] = $this->compress($canonicalJson);
        $ref = sprintf('%s/%s.json.%s', $prefix, $payloadSha256, $extension);
        $diskName = $this->resolveDiskName();
        $disk = $this->resolveDisk($diskName);

        $written = $disk->put($ref, $compressed);
        if (! $written) {
            throw new RuntimeException(
                sprintf('Не удалось записать payload %s на диск %s.', $ref, $diskName),
            );
        }

        return new StoredPayloadRef(
            storage: PayloadStorageCode::S3,
            inlinePayload: null,
            disk: $diskName,
            ref: $ref,
            byteOffset: 0,
            byteLength: strlen($compressed),
            sha256: $payloadSha256,
            bytes: $payloadBytes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function get(StoredPayloadRef $ref): array
    {
        if ($ref->storage === PayloadStorageCode::Inline) {
            if ($ref->inlinePayload === null) {
                throw PayloadIntegrityException::missingInlinePayload();
            }

            $canonical = $this->canonicalizeObject($ref->inlinePayload);
            $canonicalJson = $this->encodeCanonicalJson($canonical);
            $actualBytes = strlen($canonicalJson);
            $actualSha256 = hash('sha256', $canonicalJson);

            if (! hash_equals(strtolower($ref->sha256), $actualSha256)) {
                throw PayloadIntegrityException::hashMismatch(strtolower($ref->sha256), $actualSha256, 'inline');
            }

            if ($actualBytes !== $ref->bytes) {
                throw PayloadIntegrityException::lengthMismatch($ref->bytes, $actualBytes, 'inline');
            }

            return $canonical;
        }

        if ($ref->disk === null || $ref->disk === '' || $ref->ref === null || $ref->ref === '') {
            throw PayloadIntegrityException::missingExternalReference();
        }

        $disk = $this->resolveDisk($ref->disk);

        try {
            $raw = $disk->get($ref->ref);
        } catch (UnableToReadFile) {
            throw PayloadIntegrityException::missingObject($ref->disk, $ref->ref);
        }

        if ($raw === null) {
            throw PayloadIntegrityException::missingObject($ref->disk, $ref->ref);
        }

        $compressed = $this->sliceExternalBytes($raw, $ref);
        $decompressed = $this->decompress($compressed, $ref->ref);

        $actualSha256 = hash('sha256', $decompressed);
        if (! hash_equals(strtolower($ref->sha256), $actualSha256)) {
            throw PayloadIntegrityException::hashMismatch(strtolower($ref->sha256), $actualSha256, $ref->ref);
        }

        if (strlen($decompressed) !== $ref->bytes) {
            throw PayloadIntegrityException::lengthMismatch($ref->bytes, strlen($decompressed), $ref->ref);
        }

        try {
            $decoded = json_decode($decompressed, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw PayloadIntegrityException::invalidJson($ref->ref, $exception->getMessage());
        }

        if (! is_array($decoded)) {
            throw PayloadIntegrityException::invalidJson($ref->ref, 'корневой JSON должен быть массивом/объектом');
        }

        /** @var array<string, mixed> $result */
        $result = $decoded;

        return $result;
    }

    public function delete(StoredPayloadRef $ref): void
    {
        if ($ref->storage === PayloadStorageCode::Inline) {
            return;
        }

        if ($ref->disk === null || $ref->disk === '' || $ref->ref === null || $ref->ref === '') {
            return;
        }

        $disk = $this->resolveDisk($ref->disk);

        try {
            $disk->delete($ref->ref);
        } catch (UnableToDeleteFile $exception) {
            if (! $disk->missing($ref->ref)) {
                throw $exception;
            }
        }
    }

    private function resolveStorageMode(): string
    {
        $raw = $this->storageMode ?? config('intel.payload.storage', self::MODE_INLINE_ONLY);
        if (! is_string($raw) || ! in_array($raw, [self::MODE_INLINE_ONLY, self::MODE_HYBRID_S3], true)) {
            throw new InvalidArgumentException('Некорректный режим хранения INTEL_PAYLOAD_STORAGE.');
        }

        return $raw;
    }

    private function resolveDiskName(): string
    {
        $raw = $this->diskName ?? config('intel.payload.disk', 'intel_s3');
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException('Некорректное имя диска INTEL_PAYLOAD_DISK.');
        }

        return $raw;
    }

    private function resolveInlineMaxBytes(): int
    {
        $raw = $this->inlineMaxBytes ?? config('intel.payload.inline_max_bytes', 8192);
        if (! is_int($raw) || $raw < 0) {
            throw new InvalidArgumentException('INTEL_PAYLOAD_INLINE_MAX_BYTES должен быть неотрицательным целым числом.');
        }

        return $raw;
    }

    private function resolveDisk(string $diskName): Filesystem
    {
        if ($this->diskResolver !== null) {
            return ($this->diskResolver)($diskName);
        }

        return Storage::disk($diskName);
    }

    private function shouldUseZstd(): bool
    {
        $enabled = $this->zstdEnabled ?? true;

        return $enabled && function_exists('zstd_compress') && function_exists('zstd_uncompress');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function compress(string $json): array
    {
        if ($this->shouldUseZstd()) {
            $compressed = zstd_compress($json, self::ZSTD_COMPRESSION_LEVEL);
            if (is_string($compressed)) {
                return [$compressed, 'zst'];
            }
        }

        $gzipped = gzencode($json, self::GZIP_COMPRESSION_LEVEL);
        if (! is_string($gzipped)) {
            throw new RuntimeException('Не удалось сжать payload кодеком gzip.');
        }

        return [$gzipped, 'gz'];
    }

    private function decompress(string $compressed, string $context): string
    {
        if (str_starts_with($compressed, self::ZSTD_MAGIC)) {
            if (! function_exists('zstd_uncompress')) {
                throw PayloadIntegrityException::corruptedCompressedPayload('zstd', $context);
            }

            $decompressed = @zstd_uncompress($compressed);
            if (! is_string($decompressed)) {
                throw PayloadIntegrityException::corruptedCompressedPayload('zstd', $context);
            }

            return $decompressed;
        }

        if (str_starts_with($compressed, self::GZIP_MAGIC)) {
            $decompressed = @gzdecode($compressed);
            if (! is_string($decompressed)) {
                throw PayloadIntegrityException::corruptedCompressedPayload('gzip', $context);
            }

            return $decompressed;
        }

        throw PayloadIntegrityException::corruptedCompressedPayload('unknown', $context);
    }

    private function sliceExternalBytes(string $raw, StoredPayloadRef $ref): string
    {
        if ($ref->byteOffset === null && $ref->byteLength === null) {
            return $raw;
        }

        $offset = $ref->byteOffset ?? 0;
        $length = $ref->byteLength ?? (strlen($raw) - $offset);

        if ($offset < 0 || $length <= 0 || ($offset + $length) > strlen($raw)) {
            throw PayloadIntegrityException::lengthMismatch($offset + $length, strlen($raw), $ref->ref ?? 's3');
        }

        if ($offset === 0 && $ref->byteLength !== null && strlen($raw) !== $ref->byteLength) {
            throw PayloadIntegrityException::lengthMismatch($ref->byteLength, strlen($raw), $ref->ref ?? 's3');
        }

        return substr($raw, $offset, $length);
    }

    private function normalizeKeyPrefix(string $keyPrefix): string
    {
        $normalized = trim($keyPrefix, "/ \t\n\r\0\x0B");
        if ($normalized === ''
            || str_contains($normalized, '..')
            || preg_match('/^[A-Za-z0-9_.\-\/]+$/D', $normalized) !== 1) {
            throw new InvalidArgumentException("Некорректный keyPrefix для AnalysisPayloadStore: '{$keyPrefix}'.");
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function canonicalizeObject(array $payload): array
    {
        /** @var array<string, mixed> $canonical */
        $canonical = $this->canonicalizeValue($payload);

        return $canonical;
    }

    private function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalizeValue($item), $value);
        }

        ksort($value, SORT_STRING);
        $sorted = [];
        foreach ($value as $key => $item) {
            $sorted[(string) $key] = $this->canonicalizeValue($item);
        }

        return $sorted;
    }

    /**
     * @param  array<string, mixed>  $canonical
     */
    private function encodeCanonicalJson(array $canonical): string
    {
        return json_encode(
            $canonical,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
