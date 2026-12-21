<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use Generator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Курсорное чтение кандидатов для replay из `prc_document_versions` (`pgsql`)
 * и лёгких заголовков `intel_document_ir` (`intel`) без загрузки сжатых байтов.
 *
 * Гарантии:
 * - читает `BYTEA content_hash` через `encode(v.content_hash, 'hex') AS content_sha256`;
 * - не обращается к `prc_document_blobs` и не ставит download-задачи;
 * - заголовок IR (`findIrHeader()`) не выбирает `ir_zstd_inline`, `ir_disk` или `ir_ref`,
 *   поэтому `redacted_at IS NOT NULL` и `ocr_quality = 3` отсекаются без чтения тела.
 */
final readonly class ReplayCandidateRepository
{
    public function __construct(
        private string $connection = 'pgsql',
        private string $intelConnection = 'intel',
    ) {}

    /**
     * @return Generator<int, IrReplayCandidate>
     */
    public function cursorCandidates(?int $procurementId = null, ?int $limit = null): Generator
    {
        if ($procurementId !== null && $procurementId <= 0) {
            throw new InvalidArgumentException('procurement_id должен быть положительным целым числом.');
        }

        if ($limit !== null && $limit <= 0) {
            throw new InvalidArgumentException('limit должен быть положительным целым числом.');
        }

        $sql = <<<'SQL'
            SELECT
                v.id AS version_id,
                v.document_id AS document_id,
                d.procurement_id AS procurement_id,
                encode(v.content_hash, 'hex') AS content_sha256,
                v.extension AS extension,
                v.filename AS filename,
                v.mime AS mime,
                d.kind AS document_kind
            FROM prc_document_versions v
            JOIN prc_documents d ON d.id = v.document_id
            WHERE d.current_version_id = v.id
              AND d.removed_at IS NULL
            SQL;

        $bindings = [];

        if ($procurementId !== null) {
            $sql .= "\n  AND d.procurement_id = ?";
            $bindings[] = $procurementId;
        }

        $sql .= "\nORDER BY v.id ASC";

        if ($limit !== null) {
            $sql .= "\nLIMIT ?";
            $bindings[] = $limit;
        }

        foreach (DB::connection($this->connection)->cursor($sql, $bindings) as $row) {
            $vars = get_object_vars($row);
            $sha = strtolower(trim(self::asString($vars['content_sha256'] ?? null)));
            if (preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) {
                continue;
            }

            yield new IrReplayCandidate(
                versionId: self::asInt($vars['version_id'] ?? null),
                documentId: self::asInt($vars['document_id'] ?? null),
                procurementId: isset($vars['procurement_id']) ? self::asInt($vars['procurement_id']) : null,
                contentSha256: $sha,
                extension: self::nullableString($vars['extension'] ?? null),
                filename: self::nullableString($vars['filename'] ?? null),
                mime: self::nullableString($vars['mime'] ?? null),
                documentKind: self::nullableString($vars['document_kind'] ?? null),
            );
        }
    }

    /**
     * Читает только метаданные `intel_document_ir` без `ir_zstd_inline`, `ir_disk` и `ir_ref`.
     *
     * @return null|array{
     *     content_sha256: string,
     *     builder_version: string,
     *     source_ext: ?string,
     *     kind_flags: int,
     *     ocr_quality: int,
     *     outline: list<array<string, mixed>>,
     *     redacted_at: ?string
     * }
     */
    public function findIrHeader(string $contentSha256): ?array
    {
        $normalized = strtolower(trim($contentSha256));
        if (preg_match('/^[0-9a-f]{64}$/D', $normalized) !== 1) {
            throw new InvalidArgumentException('content_sha256 должен быть 64-символьным SHA-256 hex.');
        }

        $record = DB::connection($this->intelConnection)->selectOne(
            <<<'SQL'
                SELECT
                    content_sha256,
                    builder_version,
                    source_ext,
                    kind_flags,
                    ocr_quality,
                    outline,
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
        $outlineRaw = self::asString($vars['outline'] ?? null, '[]');
        $decoded = json_decode($outlineRaw, true);

        /** @var list<array<string, mixed>> $outline */
        $outline = is_array($decoded) && array_is_list($decoded)
            ? array_values(array_filter($decoded, static fn (mixed $item): bool => is_array($item)))
            : [];

        return [
            'content_sha256' => trim(self::asString($vars['content_sha256'] ?? null)),
            'builder_version' => self::asString($vars['builder_version'] ?? null),
            'source_ext' => self::nullableString($vars['source_ext'] ?? null),
            'kind_flags' => self::asInt($vars['kind_flags'] ?? null),
            'ocr_quality' => self::asInt($vars['ocr_quality'] ?? null, 1),
            'outline' => $outline,
            'redacted_at' => self::nullableString($vars['redacted_at'] ?? null),
        ];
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

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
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
