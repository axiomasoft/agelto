<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Репозиторий таблицы `agelto_intel.intel_document_ir` (подключение `intel`, IR0.1, S12 §3).
 *
 * Гарантии:
 * - вся работа с `BYTEA` выполняется безопасно через `decode(?, 'hex')` на записи
 *   и `stream_get_contents()` / hex-разбор на чтении;
 * - `upsertIdempotent()` через `ON CONFLICT (content_sha256) DO UPDATE` обновляет только
 *   `last_seen_month` и `updated_at` и строго при `redacted_at IS NULL` (152-ФЗ: отозванная
 *   запись никогда не воскрешается);
 * - `redactBySha256()` атомарно зануляет тело, проставляет `redacted_at` и возвращает
 *   прежнюю внешнюю ссылку для идемпотентного удаления объекта из S3.
 */
final readonly class DocumentIrRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /** Probe the writer connection. A SELECT on a replica cannot confirm admission. */
    public function acceptsWrites(): bool
    {
        try {
            return DB::connection($this->connection)->scalar(<<<'SQL'
                SELECT NOT pg_is_in_recovery() AND current_setting('transaction_read_only')='off'
                    AND has_table_privilege('intel_document_ir', 'SELECT')
                    AND has_table_privilege('intel_document_ir', 'INSERT')
                    AND has_table_privilege('intel_document_ir', 'UPDATE')
                SQL, [], false) === true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @param  array{
     *     content_sha256: string,
     *     structural_fingerprint: ?string,
     *     ir_schema: string,
     *     builder_version: string,
     *     source_ext: ?string,
     *     kind_flags: int,
     *     ocr_quality: int,
     *     pii_state: int,
     *     redactor_version: int,
     *     outline_json: string,
     *     ir_storage: int,
     *     ir_codec: int,
     *     ir_bytes_raw: int,
     *     ir_bytes_compressed: int,
     *     ir_zstd_inline: ?string,
     *     ir_disk: ?string,
     *     ir_ref: ?string,
     *     ir_byte_offset: ?int,
     *     ir_byte_length: ?int,
     *     ir_sha256: string,
     *     first_seen_month: string,
     *     last_seen_month: string
     * }  $row
     * @return bool false при отзыве или если другой объект уже занял ключ внешнего слепка.
     */
    public function upsertIdempotent(array $row): bool
    {
        $contentSha256 = self::normalizeSha256($row['content_sha256'], 'content_sha256');
        $irSha256 = self::normalizeSha256($row['ir_sha256'], 'ir_sha256');
        $fingerprint = $row['structural_fingerprint'] !== null
            ? self::normalizeSha256($row['structural_fingerprint'], 'structural_fingerprint')
            : null;

        if (! in_array($row['pii_state'], [1, 2], true)) {
            throw new InvalidArgumentException("Недопустимый pii_state для intel_document_ir: {$row['pii_state']}. Допустимы только 1 или 2.");
        }

        if (! in_array($row['ir_storage'], [1, 2], true)) {
            throw new InvalidArgumentException("Недопустимый ir_storage для intel_document_ir: {$row['ir_storage']}. Допустимы только 1 или 2.");
        }

        $inlineHex = $row['ir_zstd_inline'] !== null ? bin2hex($row['ir_zstd_inline']) : null;

        $affected = DB::connection($this->connection)->affectingStatement(
            <<<'SQL'
                INSERT INTO intel_document_ir (
                    content_sha256,
                    structural_fingerprint,
                    ir_schema,
                    builder_version,
                    source_ext,
                    kind_flags,
                    ocr_quality,
                    pii_state,
                    redactor_version,
                    outline,
                    ir_storage,
                    ir_codec,
                    ir_bytes_raw,
                    ir_bytes_compressed,
                    ir_zstd_inline,
                    ir_disk,
                    ir_ref,
                    ir_byte_offset,
                    ir_byte_length,
                    ir_sha256,
                    first_seen_month,
                    last_seen_month,
                    redacted_at,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?::jsonb,
                    ?, ?, ?, ?, CASE WHEN ?::text IS NULL THEN NULL ELSE decode(?::text, 'hex') END,
                    ?, ?, ?, ?, ?,
                    ?::date, ?::date, NULL, now(), now()
                )
                ON CONFLICT (content_sha256) DO UPDATE SET
                    last_seen_month = GREATEST(intel_document_ir.last_seen_month, EXCLUDED.last_seen_month),
                    updated_at = now()
                WHERE intel_document_ir.redacted_at IS NULL
                  AND (EXCLUDED.ir_ref IS NULL OR
                       (intel_document_ir.ir_ref = EXCLUDED.ir_ref AND intel_document_ir.ir_disk = EXCLUDED.ir_disk))
                SQL,
            [
                $contentSha256,
                $fingerprint,
                $row['ir_schema'],
                $row['builder_version'],
                $row['source_ext'],
                $row['kind_flags'],
                $row['ocr_quality'],
                $row['pii_state'],
                $row['redactor_version'],
                $row['outline_json'],
                $row['ir_storage'],
                $row['ir_codec'],
                $row['ir_bytes_raw'],
                $row['ir_bytes_compressed'],
                $inlineHex,
                $inlineHex,
                $row['ir_disk'],
                $row['ir_ref'],
                $row['ir_byte_offset'],
                $row['ir_byte_length'],
                $irSha256,
                $row['first_seen_month'],
                $row['last_seen_month'],
            ],
        );

        return $affected > 0;
    }

    /**
     * @return null|array{
     *     content_sha256: string,
     *     structural_fingerprint: ?string,
     *     ir_schema: string,
     *     builder_version: string,
     *     source_ext: ?string,
     *     kind_flags: int,
     *     ocr_quality: int,
     *     pii_state: int,
     *     redactor_version: int,
     *     outline: string,
     *     ir_storage: int,
     *     ir_codec: int,
     *     ir_bytes_raw: int,
     *     ir_bytes_compressed: int,
     *     ir_zstd_inline: ?string,
     *     ir_disk: ?string,
     *     ir_ref: ?string,
     *     ir_byte_offset: ?int,
     *     ir_byte_length: ?int,
     *     ir_sha256: string,
     *     first_seen_month: string,
     *     last_seen_month: string,
     *     redacted_at: ?string
     * }
     */
    public function findBySha256(string $contentSha256): ?array
    {
        $normalized = self::normalizeSha256($contentSha256, 'content_sha256');

        $record = DB::connection($this->connection)->selectOne(
            <<<'SQL'
                SELECT
                    content_sha256,
                    structural_fingerprint,
                    ir_schema,
                    builder_version,
                    source_ext,
                    kind_flags,
                    ocr_quality,
                    pii_state,
                    redactor_version,
                    outline,
                    ir_storage,
                    ir_codec,
                    ir_bytes_raw,
                    ir_bytes_compressed,
                    ir_zstd_inline,
                    ir_disk,
                    ir_ref,
                    ir_byte_offset,
                    ir_byte_length,
                    ir_sha256,
                    first_seen_month,
                    last_seen_month,
                    redacted_at
                FROM intel_document_ir
                WHERE content_sha256 = ?
                SQL,
            [$normalized],
        );

        if (! is_object($record)) {
            return null;
        }

        $vars = get_object_vars($record);

        return [
            'content_sha256' => trim(self::asString($vars['content_sha256'] ?? null)),
            'structural_fingerprint' => is_string($vars['structural_fingerprint'] ?? null) ? trim($vars['structural_fingerprint']) : null,
            'ir_schema' => self::asString($vars['ir_schema'] ?? null),
            'builder_version' => self::asString($vars['builder_version'] ?? null),
            'source_ext' => is_string($vars['source_ext'] ?? null) ? $vars['source_ext'] : null,
            'kind_flags' => self::asInt($vars['kind_flags'] ?? null),
            'ocr_quality' => self::asInt($vars['ocr_quality'] ?? null, 1),
            'pii_state' => self::asInt($vars['pii_state'] ?? null),
            'redactor_version' => self::asInt($vars['redactor_version'] ?? null),
            'outline' => self::asString($vars['outline'] ?? null, '[]'),
            'ir_storage' => self::asInt($vars['ir_storage'] ?? null, 1),
            'ir_codec' => self::asInt($vars['ir_codec'] ?? null, 1),
            'ir_bytes_raw' => self::asInt($vars['ir_bytes_raw'] ?? null),
            'ir_bytes_compressed' => self::asInt($vars['ir_bytes_compressed'] ?? null),
            'ir_zstd_inline' => self::decodeBytea($vars['ir_zstd_inline'] ?? null),
            'ir_disk' => is_string($vars['ir_disk'] ?? null) ? $vars['ir_disk'] : null,
            'ir_ref' => is_string($vars['ir_ref'] ?? null) ? $vars['ir_ref'] : null,
            'ir_byte_offset' => isset($vars['ir_byte_offset']) ? self::asInt($vars['ir_byte_offset']) : null,
            'ir_byte_length' => isset($vars['ir_byte_length']) ? self::asInt($vars['ir_byte_length']) : null,
            'ir_sha256' => trim(self::asString($vars['ir_sha256'] ?? null)),
            'first_seen_month' => self::asString($vars['first_seen_month'] ?? null),
            'last_seen_month' => self::asString($vars['last_seen_month'] ?? null),
            'redacted_at' => is_string($vars['redacted_at'] ?? null) ? $vars['redacted_at'] : null,
        ];
    }

    /**
     * Лёгкая проверка существования без загрузки `ir_zstd_inline` и `outline`.
     *
     * @return null|array{redacted: bool, ir_sha256: string, ir_storage: int, ir_disk: ?string, ir_ref: ?string, last_seen_month: string}
     */
    public function findMetaBySha256(string $contentSha256): ?array
    {
        $normalized = self::normalizeSha256($contentSha256, 'content_sha256');

        $record = DB::connection($this->connection)->selectOne(
            <<<'SQL'
                SELECT ir_sha256, ir_storage, ir_disk, ir_ref, (redacted_at IS NOT NULL) AS is_redacted,
                       to_char(last_seen_month, 'YYYY-MM-DD') AS last_seen_month
                FROM intel_document_ir
                WHERE content_sha256 = ?
                SQL,
            [$normalized],
        );

        if (! is_object($record)) {
            return null;
        }

        $vars = get_object_vars($record);

        return [
            'ir_sha256' => trim(self::asString($vars['ir_sha256'] ?? null)),
            'redacted' => (bool) ($vars['is_redacted'] ?? false),
            'last_seen_month' => self::asString($vars['last_seen_month'] ?? null),
            'ir_storage' => self::asInt($vars['ir_storage'] ?? null, 1),
            'ir_disk' => is_string($vars['ir_disk'] ?? null) ? $vars['ir_disk'] : null,
            'ir_ref' => is_string($vars['ir_ref'] ?? null) ? $vars['ir_ref'] : null,
        ];
    }

    /** @return array{codec:int,length:int,digest:string,data:string}|null */
    public function slice(string $sha, int $offset, int $length): ?array
    {
        $record = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT ir_codec, ir_bytes_compressed, ir_sha256,
                   substring(ir_zstd_inline FROM ?::integer FOR ?::integer) AS fragment
            FROM intel_document_ir
            WHERE content_sha256=? AND redacted_at IS NULL AND pii_state IN (1,2)
                AND ir_storage=1 AND octet_length(ir_zstd_inline)=ir_bytes_compressed
            SQL, [$offset + 1, $length, self::normalizeSha256($sha, 'content_sha256')], false);
        if (! is_object($record)) {
            return null;
        }
        $fields = get_object_vars($record);

        return [
            'codec' => self::asInt($fields['ir_codec']),
            'length' => self::asInt($fields['ir_bytes_compressed']),
            'digest' => self::asString($fields['ir_sha256']),
            'data' => self::decodeBytea($fields['fragment']) ?? '',
        ];
    }

    public function touchLastSeen(string $contentSha256, string $monthDate): bool
    {
        $normalized = self::normalizeSha256($contentSha256, 'content_sha256');

        $affected = DB::connection($this->connection)->affectingStatement(
            <<<'SQL'
                UPDATE intel_document_ir
                SET last_seen_month = GREATEST(last_seen_month, ?::date),
                    updated_at = now()
                WHERE content_sha256 = ?
                  AND redacted_at IS NULL
                SQL,
            [$monthDate, $normalized],
        );

        return $affected > 0;
    }

    /**
     * Закрываем чтение до обращения к S3. До подтверждения удаления координаты
     * нужны для повтора, в том числе при потере ответа или падении процесса.
     *
     * @return null|array{ir_storage: int, ir_disk: ?string, ir_ref: ?string, was_redacted: bool}
     */
    public function redactBySha256(string $contentSha256): ?array
    {
        $normalized = self::normalizeSha256($contentSha256, 'content_sha256');

        $record = DB::connection($this->connection)->selectOne(
            <<<'SQL'
                WITH prev AS (
                    SELECT content_sha256, ir_storage, ir_disk, ir_ref, redacted_at
                    FROM intel_document_ir
                    WHERE content_sha256 = ?
                    FOR UPDATE
                ), upd AS (
                    UPDATE intel_document_ir t
                    SET redacted_at = COALESCE(t.redacted_at, now()),
                        ir_zstd_inline = NULL,
                        ir_byte_offset = NULL,
                        ir_byte_length = NULL,
                        updated_at = now()
                    FROM prev
                    WHERE t.content_sha256 = prev.content_sha256
                    RETURNING t.content_sha256
                )
                SELECT
                    prev.ir_storage,
                    prev.ir_disk,
                    prev.ir_ref,
                    (prev.redacted_at IS NOT NULL) AS was_redacted
                FROM prev
                JOIN upd ON upd.content_sha256 = prev.content_sha256
                SQL,
            [$normalized],
        );

        if (! is_object($record)) {
            return null;
        }

        $vars = get_object_vars($record);

        return [
            'ir_storage' => self::asInt($vars['ir_storage'] ?? null, 1),
            'ir_disk' => is_string($vars['ir_disk'] ?? null) ? $vars['ir_disk'] : null,
            'ir_ref' => is_string($vars['ir_ref'] ?? null) ? $vars['ir_ref'] : null,
            'was_redacted' => (bool) ($vars['was_redacted'] ?? false),
        ];
    }

    public function confirmObjectDeletion(string $sha, string $disk, string $ref): void
    {
        DB::connection($this->connection)->update(
            'UPDATE intel_document_ir SET ir_disk=NULL, ir_ref=NULL, updated_at=now()
             WHERE content_sha256=? AND redacted_at IS NOT NULL AND ir_disk=? AND ir_ref=?',
            [self::normalizeSha256($sha, 'content_sha256'), $disk, $ref],
        );
    }

    private static function normalizeSha256(string $value, string $field): string
    {
        $normalized = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{64}$/D', $normalized) !== 1) {
            throw new InvalidArgumentException("Поле {$field} должно быть 64-символьным SHA-256 hex.");
        }

        return $normalized;
    }

    private static function decodeBytea(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_resource($value)) {
            $meta = stream_get_meta_data($value);
            if ($meta['seekable']) {
                rewind($value);
            }
            $data = stream_get_contents($value);

            return is_string($data) ? $data : null;
        }

        if (! is_string($value)) {
            return null;
        }

        if (str_starts_with($value, '\\x')) {
            $decoded = hex2bin(substr($value, 2));

            return $decoded === false ? null : $decoded;
        }

        return $value;
    }

    private static function asString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return $default;
    }

    private static function asInt(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return $default;
    }
}
