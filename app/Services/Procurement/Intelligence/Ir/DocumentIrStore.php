<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use RuntimeException;

/**
 * Хранилище сжатых слепков `document-ir/1` (IR0.1, S12 §3).
 *
 * Режимы хранения:
 * - `inline_zstd` (по умолчанию): сжатый буфер хранится в `intel_document_ir.ir_zstd_inline` (`BYTEA`), 0 обращений к S3;
 * - `s3_bundle`: сжатый буфер пишется прямым `put()` в `intel_s3` (0 вызовов `ListObjectsV2` / `files()`).
 *
 * Инварианты:
 * - кодек `zstd` с автоматическим/тестируемым fallback на `gzip`;
 * - жёсткий запрет `pii_state = unchecked (0)`;
 * - 100% дедупликация по `content_sha256` с обновлением только `last_seen_month`;
 * - отзыв по 152-ФЗ (`redact()`) физически зануляет тело/удаляет S3-объект и запрещает воскрешение повторным `put()`;
 * - чтение (`get()`) всегда проверяет `ir_sha256` и выбрасывает `PayloadIntegrityException` при подмене даже 1 байта.
 */
final readonly class DocumentIrStore
{
    public const string MODE_INLINE_ZSTD = 'inline_zstd';

    public const string MODE_S3_BUNDLE = 's3_bundle';

    private const string ZSTD_MAGIC = "\x28\xB5\x2F\xFD";

    private const string GZIP_MAGIC = "\x1F\x8B";

    /**
     * @param  null|Closure(string): Filesystem  $diskResolver
     */
    public function __construct(
        private DocumentIrRepository $repository,
        private ?string $storageMode = null,
        private ?string $diskName = null,
        private ?int $zstdLevel = null,
        private ?bool $zstdEnabled = null,
        private ?Closure $diskResolver = null,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('intel.ir.enabled', false);
    }

    /**
     * Сохраняет `document-ir/1` идемпотентно по `content_sha256`.
     *
     * @return bool true, если создана новая запись; false, если запись уже существовала (дедуп) либо отозвана по 152-ФЗ.
     */
    public function put(string $contentSha256, DocumentIrEnvelope $envelope, ?string $seenMonth = null): bool
    {
        $sha = self::normalizeSha256($contentSha256);

        if (isset($envelope->meta['cell_index'])) {
            $index = XlsxCellIndex::normalize($envelope->meta['cell_index']);
            if ($index === null || $index !== $envelope->meta['cell_index'] || $index['source'] !== $sha) {
                throw new InvalidArgumentException('Invalid workbook source binding.');
            }
        }
        if ($envelope->piiState === PiiState::Unchecked) {
            throw new InvalidArgumentException('Нельзя сохранить document-ir/1 со статусом pii_state=unchecked (0).');
        }

        $month = $this->normalizeMonth($seenMonth);

        // Быстрая проверка без повторного сжатия и без лишнего S3 PUT при дедупе / отзыве.
        $existing = $this->repository->findMetaBySha256($sha);
        if ($existing !== null) {
            if (! $existing['redacted'] && $existing['last_seen_month'] < $month) {
                $this->repository->touchLastSeen($sha, $month);
            }

            return false;
        }

        $rawJson = $envelope->toCanonicalJson();
        $irBytesRaw = strlen($rawJson);
        $irSha256 = hash('sha256', $rawJson);
        $mode = $this->resolveStorageMode();
        if ($mode === self::MODE_INLINE_ZSTD && count($envelope->parts) >= 2 && count($envelope->parts) < 100000) {
            $codec = $this->shouldUseZstd() ? DocumentIrEnvelope::CODEC_ZSTD : DocumentIrEnvelope::CODEC_GZIP;
            $compressed = IrFrames::pack($envelope, function (string $json) use ($codec): string {
                [$frame, $actual] = $this->compress($json);
                if ($actual !== $codec) {
                    throw new RuntimeException('Inconsistent IR codec.');
                }

                return $frame;
            }, $irBytesRaw <= 262144 && count($envelope->parts) >= 5 && config()->boolean('intel.ir.group_frames'));
            $extension = '';
        } else {
            [$compressed, $codec, $extension] = $this->compress($rawJson);
        }
        $irBytesCompressed = strlen($compressed);

        if ($mode === self::MODE_S3_BUNDLE) {
            $diskName = $this->resolveDiskName();
            // Две подготовки одного исходника могут дать разные слепки. До фиксации
            // в intel каждая попытка владеет только своим объектом.
            $ref = sprintf('ir/%s/%s.%s.ir.%s', substr($sha, 0, 2), $sha, bin2hex(random_bytes(16)), $extension);
            $disk = $this->resolveDisk($diskName);

            if (! $disk->put($ref, $compressed)) {
                throw new RuntimeException("Не удалось записать слепок document-ir/1 {$ref} на диск {$diskName}.");
            }

            $stored = $this->repository->upsertIdempotent([
                'content_sha256' => $sha,
                'structural_fingerprint' => $envelope->structuralFingerprint,
                'ir_schema' => $envelope->schema,
                'builder_version' => $envelope->builderVersion,
                'source_ext' => $envelope->sourceExt,
                'kind_flags' => $envelope->kindFlags,
                'ocr_quality' => $envelope->ocrQuality,
                'pii_state' => $envelope->piiState->storageCode(),
                'redactor_version' => $envelope->redactorVersion,
                'outline_json' => $envelope->toOutlineJson(),
                'ir_storage' => DocumentIrEnvelope::STORAGE_S3_BUNDLE,
                'ir_codec' => $codec,
                'ir_bytes_raw' => $irBytesRaw,
                'ir_bytes_compressed' => $irBytesCompressed,
                'ir_zstd_inline' => null,
                'ir_disk' => $diskName,
                'ir_ref' => $ref,
                'ir_byte_offset' => 0,
                'ir_byte_length' => $irBytesCompressed,
                'ir_sha256' => $irSha256,
                'first_seen_month' => $month,
                'last_seen_month' => $month,
            ]);

            if (! $stored) {
                // Конкурирующая запись или отзыв. При неизвестном исходе INSERT удалять нельзя.
                $this->deleteObjectIdempotently($diskName, $ref);
                $this->repository->touchLastSeen($sha, $month);
            }

            return $stored;
        }

        return $this->repository->upsertIdempotent([
            'content_sha256' => $sha,
            'structural_fingerprint' => $envelope->structuralFingerprint,
            'ir_schema' => $envelope->schema,
            'builder_version' => $envelope->builderVersion,
            'source_ext' => $envelope->sourceExt,
            'kind_flags' => $envelope->kindFlags,
            'ocr_quality' => $envelope->ocrQuality,
            'pii_state' => $envelope->piiState->storageCode(),
            'redactor_version' => $envelope->redactorVersion,
            'outline_json' => $envelope->toOutlineJson(),
            'ir_storage' => DocumentIrEnvelope::STORAGE_INLINE_ZSTD,
            'ir_codec' => $codec,
            'ir_bytes_raw' => $irBytesRaw,
            'ir_bytes_compressed' => $irBytesCompressed,
            'ir_zstd_inline' => $compressed,
            'ir_disk' => null,
            'ir_ref' => null,
            'ir_byte_offset' => null,
            'ir_byte_length' => null,
            'ir_sha256' => $irSha256,
            'first_seen_month' => $month,
            'last_seen_month' => $month,
        ]);
    }

    public function get(string $contentSha256): ?DocumentIrEnvelope
    {
        $sha = self::normalizeSha256($contentSha256);
        $row = $this->repository->findBySha256($sha);

        if ($row === null || $row['redacted_at'] !== null) {
            return null;
        }

        $piiState = PiiState::fromStorageCode($row['pii_state']);
        if ($piiState === PiiState::Unchecked) {
            throw new PayloadIntegrityException("Нарушена целостность IR ({$sha}): недопустимый pii_state=0.");
        }

        $compressed = $this->loadCompressedBytes($row, $sha);
        if (strlen($compressed) !== $row['ir_bytes_compressed']) {
            throw PayloadIntegrityException::lengthMismatch($row['ir_bytes_compressed'], strlen($compressed), "document-ir:{$sha}");
        }
        $rawJson = IrFrames::recognizes($compressed)
            ? (string) IrFrames::read(
                static fn (int $offset, int $length): string => substr($compressed, $offset, $length),
                fn (string $frame): string => $this->decompress($frame, $row['ir_codec'], $sha),
                strlen($compressed),
            )
            : $this->decompress($compressed, $row['ir_codec'], $sha);

        $actualSha256 = hash('sha256', $rawJson);
        if (! hash_equals(strtolower($row['ir_sha256']), $actualSha256)) {
            throw PayloadIntegrityException::hashMismatch(strtolower($row['ir_sha256']), $actualSha256, "document-ir:{$sha}");
        }

        if (strlen($rawJson) !== $row['ir_bytes_raw']) {
            throw PayloadIntegrityException::lengthMismatch($row['ir_bytes_raw'], strlen($rawJson), "document-ir:{$sha}");
        }

        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw PayloadIntegrityException::invalidJson("document-ir:{$sha}", $exception->getMessage());
        }

        if (! is_array($decoded)) {
            throw PayloadIntegrityException::invalidJson("document-ir:{$sha}", 'корневой JSON должен быть объектом');
        }

        return DocumentIrEnvelope::fromDecoded(
            decoded: $decoded,
            structuralFingerprint: $row['structural_fingerprint'] ?? str_repeat('0', 64),
            piiState: $piiState,
            redactorVersion: $row['redactor_version'],
            kindFlags: $row['kind_flags'],
            ocrQuality: $row['ocr_quality'],
            builderVersion: $row['builder_version'],
            sourceExt: $row['source_ext'],
        );
    }

    /**
     * Read one zero-based part. The caller must check source permissions before resolving its SHA.
     *
     * @return array<string,mixed>|null
     */
    public function part(string $contentSha256, int $index): ?array
    {
        if ($index < 0) {
            throw new InvalidArgumentException('Negative part index.');
        }
        $sha = self::normalizeSha256($contentSha256);
        $head = $this->repository->slice($sha, 0, IrFrames::HEADER);
        if ($head === null || ! IrFrames::recognizes($head['data'])) {
            return $this->get($sha)?->parts[$index] ?? null;
        }
        $raw = IrFrames::read(
            function (int $offset, int $length) use ($head, $sha): string {
                if ($offset === 0) {
                    return $head['data'];
                }
                $slice = $this->repository->slice($sha, $offset, $length);
                if ($slice === null || $slice['digest'] !== $head['digest']) {
                    throw new PayloadIntegrityException('IR changed during range read.');
                }

                return $slice['data'];
            },
            fn (string $frame): string => $this->decompress($frame, $head['codec'], $sha),
            $head['length'], $index,
        );
        if ($raw === null) {
            return null;
        }
        /** @var array<string,mixed> $part */
        $part = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return $part;
    }

    public function touchLastSeen(string $contentSha256, ?string $seenMonth = null): bool
    {
        return $this->repository->touchLastSeen(
            self::normalizeSha256($contentSha256),
            $this->normalizeMonth($seenMonth),
        );
    }

    /**
     * Идемпотентный отзыв по 152-ФЗ: проставляет `redacted_at`, зануляет inline-тело
     * и удаляет S3-объект при `ir_storage = 2`.
     */
    public function redact(string $contentSha256): void
    {
        $sha = self::normalizeSha256($contentSha256);
        $previous = $this->repository->redactBySha256($sha);

        if ($previous === null) {
            return;
        }

        if ($previous['ir_storage'] === DocumentIrEnvelope::STORAGE_S3_BUNDLE
            && is_string($previous['ir_disk']) && $previous['ir_disk'] !== ''
            && is_string($previous['ir_ref']) && $previous['ir_ref'] !== '') {
            $this->deleteObjectIdempotently($previous['ir_disk'], $previous['ir_ref']);
            $this->repository->confirmObjectDeletion($sha, $previous['ir_disk'], $previous['ir_ref']);
        }
    }

    /**
     * @param  array{
     *     ir_storage: int,
     *     ir_zstd_inline: ?string,
     *     ir_disk: ?string,
     *     ir_ref: ?string,
     *     ir_byte_offset: ?int,
     *     ir_byte_length: ?int
     * }  $row
     */
    private function loadCompressedBytes(array $row, string $sha): string
    {
        if ($row['ir_storage'] === DocumentIrEnvelope::STORAGE_INLINE_ZSTD) {
            if ($row['ir_zstd_inline'] === null || $row['ir_zstd_inline'] === '') {
                throw PayloadIntegrityException::missingInlinePayload();
            }

            return $row['ir_zstd_inline'];
        }

        if ($row['ir_disk'] === null || $row['ir_disk'] === '' || $row['ir_ref'] === null || $row['ir_ref'] === '') {
            throw PayloadIntegrityException::missingExternalReference();
        }

        $disk = $this->resolveDisk($row['ir_disk']);

        try {
            $raw = $disk->get($row['ir_ref']);
        } catch (UnableToReadFile) {
            throw PayloadIntegrityException::missingObject($row['ir_disk'], $row['ir_ref']);
        }

        if ($raw === null) {
            throw PayloadIntegrityException::missingObject($row['ir_disk'], $row['ir_ref']);
        }

        $offset = $row['ir_byte_offset'] ?? 0;
        $length = $row['ir_byte_length'];

        if ($length !== null) {
            if ($offset < 0 || $length <= 0 || ($offset + $length) > strlen($raw)) {
                throw PayloadIntegrityException::lengthMismatch($offset + $length, strlen($raw), "document-ir:{$sha}");
            }

            if ($offset === 0 && strlen($raw) !== $length) {
                throw PayloadIntegrityException::lengthMismatch($length, strlen($raw), "document-ir:{$sha}");
            }

            return substr($raw, $offset, $length);
        }

        return $raw;
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private function compress(string $json): array
    {
        $level = $this->resolveZstdLevel();

        if ($this->shouldUseZstd()) {
            $compressed = zstd_compress($json, $level);
            if (is_string($compressed)) {
                return [$compressed, DocumentIrEnvelope::CODEC_ZSTD, 'zst'];
            }
        }

        $gzipLevel = max(1, min(9, $level));
        $gzipped = gzencode($json, $gzipLevel);
        if (! is_string($gzipped)) {
            throw new RuntimeException('Не удалось сжать document-ir/1 кодеком gzip.');
        }

        return [$gzipped, DocumentIrEnvelope::CODEC_GZIP, 'gz'];
    }

    private function decompress(string $compressed, int $codec, string $sha): string
    {
        $context = "document-ir:{$sha}";

        if ($codec === DocumentIrEnvelope::CODEC_ZSTD || str_starts_with($compressed, self::ZSTD_MAGIC)) {
            if (! function_exists('zstd_uncompress')) {
                throw PayloadIntegrityException::corruptedCompressedPayload('zstd', $context);
            }

            $decompressed = @zstd_uncompress($compressed);
            if (! is_string($decompressed)) {
                throw PayloadIntegrityException::corruptedCompressedPayload('zstd', $context);
            }

            return $decompressed;
        }

        if ($codec === DocumentIrEnvelope::CODEC_GZIP || str_starts_with($compressed, self::GZIP_MAGIC)) {
            $decompressed = @gzdecode($compressed);
            if (! is_string($decompressed)) {
                throw PayloadIntegrityException::corruptedCompressedPayload('gzip', $context);
            }

            return $decompressed;
        }

        throw PayloadIntegrityException::corruptedCompressedPayload('unknown', $context);
    }

    private function deleteObjectIdempotently(string $diskName, string $ref): void
    {
        $disk = $this->resolveDisk($diskName);

        try {
            if (! $disk->delete($ref) && ! $disk->missing($ref)) {
                throw new RuntimeException('IR object deletion failed.');
            }
        } catch (UnableToDeleteFile $exception) {
            if (! $disk->missing($ref)) {
                throw $exception;
            }
        }
    }

    private function shouldUseZstd(): bool
    {
        $enabled = $this->zstdEnabled ?? true;

        return $enabled && function_exists('zstd_compress') && function_exists('zstd_uncompress');
    }

    private function resolveStorageMode(): string
    {
        $raw = $this->storageMode ?? config('intel.ir.storage', self::MODE_INLINE_ZSTD);
        if (! is_string($raw) || ! in_array($raw, [self::MODE_INLINE_ZSTD, self::MODE_S3_BUNDLE], true)) {
            throw new InvalidArgumentException('Некорректный режим хранения INTEL_IR_STORAGE.');
        }

        return $raw;
    }

    private function resolveDiskName(): string
    {
        $raw = $this->diskName ?? config('intel.ir.disk', 'intel_s3');
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException('Некорректное имя диска INTEL_IR_DISK.');
        }

        return $raw;
    }

    private function resolveZstdLevel(): int
    {
        $raw = $this->zstdLevel ?? config('intel.ir.zstd_level', 9);
        if (! is_int($raw) || $raw < 1 || $raw > 22) {
            throw new InvalidArgumentException('INTEL_IR_ZSTD_LEVEL должен быть целым числом от 1 до 22.');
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

    private function normalizeMonth(?string $seenMonth): string
    {
        if ($seenMonth === null || trim($seenMonth) === '') {
            return CarbonImmutable::now('UTC')->startOfMonth()->toDateString();
        }

        return CarbonImmutable::parse($seenMonth, 'UTC')->startOfMonth()->toDateString();
    }

    private static function normalizeSha256(string $value): string
    {
        $normalized = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{64}$/D', $normalized) !== 1) {
            throw new InvalidArgumentException('content_sha256 должен быть 64-символьным SHA-256 hex.');
        }

        return $normalized;
    }
}
