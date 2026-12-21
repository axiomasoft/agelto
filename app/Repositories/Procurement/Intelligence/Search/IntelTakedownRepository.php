<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyEntityKindCode;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий неотвратимого 152-ФЗ отзыва (`intel_archive_takedowns`) и зачистки
 * поисковых витрин и синтезов во внешней БД `agelto_intel` (04.3, S04, S11 §3).
 *
 * Гарантии:
 * - только `DB::connection('intel')`, строгий предикат `tenant_id IS NULL`;
 * - использует каноническую таблицу `intel_archive_takedowns(procurement_id, epoch_month, redacted_at, rewritten_at)` из `I0.1`;
 * - транзакционная эксклюзивная advisory-блокировка `intel-takedown:proc:<id>` сериализует отзыв
 *   с конкурирующими проекторами (`IntelFactIndexRepository`, `IntelTaxonomyRepository`),
 *   исключая воскрешение отозванных фактов, тегов и фраз обзора.
 */
final readonly class IntelTakedownRepository
{
    public const string LOCK_KEY_PREFIX = 'intel-takedown:proc:';

    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно фиксирует запись отзыва по 152-ФЗ в `intel_archive_takedowns`.
     *
     * @return array{procurement_id: int, epoch_month: string, redacted_at: string, already_recorded: bool}
     */
    public function recordTakedown(
        int $procurementId,
        string $epochMonth,
        ?string $reason = null,
    ): array {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }
        self::assertValidEpochMonth($epochMonth);
        unset($reason);

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use ($connection, $procurementId, $epochMonth): array {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [self::LOCK_KEY_PREFIX.$procurementId],
            );

            $existing = $connection->selectOne(<<<'SQL'
                SELECT procurement_id, epoch_month::text AS epoch_month, redacted_at::text AS redacted_at
                FROM intel_archive_takedowns
                WHERE procurement_id = ?
                FOR UPDATE
                SQL, [$procurementId]);

            $alreadyRecorded = $existing !== null;

            $row = $connection->selectOne(<<<'SQL'
                INSERT INTO intel_archive_takedowns (procurement_id, epoch_month, redacted_at, rewritten_at)
                VALUES (?, ?::date, clock_timestamp(), NULL)
                ON CONFLICT (procurement_id) DO UPDATE SET
                    redacted_at = LEAST(intel_archive_takedowns.redacted_at, EXCLUDED.redacted_at),
                    rewritten_at = NULL
                RETURNING procurement_id, epoch_month::text AS epoch_month, redacted_at::text AS redacted_at
                SQL, [$procurementId, $epochMonth]);

            if ($row === null) {
                throw new RuntimeException("Failed to record 152-FZ takedown for procurement {$procurementId}.");
            }

            $attrs = self::rowArray($row);

            return [
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'epoch_month' => self::reqString($attrs, 'epoch_month'),
                'redacted_at' => self::reqString($attrs, 'redacted_at'),
                'already_recorded' => $alreadyRecorded,
            ];
        });
    }

    /**
     * Проверяет, действует ли неотвратимый 152-ФЗ отзыв для закупки (`intel_archive_takedowns`)
     * и/или конкретной версии документа (`intel_document_syntheses.redacted_at IS NOT NULL / state = 4`).
     */
    public function isTakedownActive(?int $procurementId = null, ?int $documentVersionId = null): bool
    {
        $connection = DB::connection($this->connection);

        if ($procurementId !== null && $procurementId > 0) {
            $procRow = $connection->selectOne(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM intel_archive_takedowns
                    WHERE procurement_id = ?
                      AND redacted_at IS NOT NULL
                ) AS active
                SQL, [$procurementId]);

            if ($procRow !== null && self::reqBool(self::rowArray($procRow), 'active')) {
                return true;
            }
        }

        if ($documentVersionId !== null && $documentVersionId > 0) {
            $versionRow = $connection->selectOne(<<<'SQL'
                SELECT (
                    EXISTS (
                        SELECT 1
                        FROM intel_document_syntheses s
                        WHERE s.document_version_id = ?
                          AND s.tenant_id IS NULL
                          AND (s.redacted_at IS NOT NULL OR s.state = ?)
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM intel_document_syntheses s
                        JOIN intel_archive_takedowns t ON t.procurement_id = s.procurement_id
                        WHERE s.document_version_id = ?
                          AND s.tenant_id IS NULL
                          AND t.redacted_at IS NOT NULL
                    )
                ) AS active
                SQL, [$documentVersionId, SynthesisStateCode::Redacted->value, $documentVersionId]);

            if ($versionRow !== null && self::reqBool(self::rowArray($versionRow), 'active')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Возвращает подмножество `$procurementIds`, находящихся под активным отзывом `intel_archive_takedowns`.
     *
     * @param  list<int>  $procurementIds
     * @return list<int>
     */
    public function filterActiveTakedownProcurementIds(array $procurementIds): array
    {
        $cleanIds = self::normalizePositiveInts($procurementIds);
        if ($cleanIds === []) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT procurement_id
            FROM intel_archive_takedowns
            WHERE procurement_id = ANY(?::bigint[])
              AND redacted_at IS NOT NULL
            ORDER BY procurement_id ASC
            SQL, [self::encodePgIntArray($cleanIds)]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::reqInt(self::rowArray($row), 'procurement_id');
        }

        return $out;
    }

    /**
     * Собирает внешние S3-ссылки `AnalysisPayloadStore` для удаления строго ВНЕ транзакции БД.
     *
     * @return list<StoredPayloadRef>
     */
    public function collectExternalPayloadRefs(int $procurementId, ?int $documentVersionId = null): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $bindings = [$procurementId, PayloadStorageCode::S3->value];
        $versionClause = '';
        if ($documentVersionId !== null) {
            if ($documentVersionId <= 0) {
                return [];
            }
            $versionClause = 'AND document_version_id = ?';
            $bindings[] = $documentVersionId;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT
                payload_storage,
                payload_disk,
                payload_ref,
                payload_byte_offset,
                payload_byte_length,
                payload_sha256,
                payload_bytes
            FROM intel_document_syntheses
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND payload_storage = ?
              AND payload_ref IS NOT NULL
              {$versionClause}
            ORDER BY epoch_month ASC, id ASC
            SQL, $bindings);

        $refs = [];
        $seen = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $disk = self::nullableString($attrs, 'payload_disk');
            $ref = self::nullableString($attrs, 'payload_ref');
            if ($disk === null || $disk === '' || $ref === null || $ref === '') {
                continue;
            }

            $dedupeKey = $disk."\0".$ref;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $refs[] = new StoredPayloadRef(
                storage: PayloadStorageCode::from(self::reqInt($attrs, 'payload_storage')),
                inlinePayload: null,
                disk: $disk,
                ref: $ref,
                byteOffset: self::nullableInt($attrs, 'payload_byte_offset'),
                byteLength: self::nullableInt($attrs, 'payload_byte_length'),
                sha256: strtolower(trim(self::reqString($attrs, 'payload_sha256'))),
                bytes: self::reqInt($attrs, 'payload_bytes'),
            );
        }

        return $refs;
    }

    /**
     * Определяет `epoch_month` закупки по существующим записям `agelto_intel` (fallback при отсутствии
     * снимка в `agelto` или явного аргумента).
     */
    public function resolveEpochMonthForProcurement(int $procurementId): ?string
    {
        if ($procurementId <= 0) {
            return null;
        }

        $connection = DB::connection($this->connection);
        $queries = [
            'SELECT epoch_month::text AS epoch_month FROM intel_archive_takedowns WHERE procurement_id = ? LIMIT 1',
            'SELECT epoch_month::text AS epoch_month FROM intel_document_syntheses WHERE procurement_id = ? AND tenant_id IS NULL ORDER BY epoch_month DESC LIMIT 1',
            'SELECT epoch_month::text AS epoch_month FROM intel_searchable_facts WHERE procurement_id = ? AND tenant_id IS NULL ORDER BY epoch_month DESC LIMIT 1',
            'SELECT epoch_month::text AS epoch_month FROM intel_entity_tags WHERE procurement_id = ? AND tenant_id IS NULL ORDER BY epoch_month DESC LIMIT 1',
            'SELECT epoch_month::text AS epoch_month FROM intel_review_sentences WHERE procurement_id = ? AND tenant_id IS NULL ORDER BY epoch_month DESC LIMIT 1',
        ];

        foreach ($queries as $sql) {
            $row = $connection->selectOne($sql, [$procurementId]);
            if ($row !== null) {
                $epoch = self::nullableString(self::rowArray($row), 'epoch_month');
                if ($epoch !== null && preg_match('/^\d{4}-\d{2}-01$/D', $epoch) === 1) {
                    return $epoch;
                }
            }
        }

        return null;
    }

    /**
     * Атомарно зачищает факты, теги, фразы обзора, секции и обезличивает/отзывает синтезы
     * закупки (или конкретной версии документа) под эксклюзивной блокировкой `intel-takedown:proc:<id>`.
     *
     * @return array{
     *     facts_deleted: int,
     *     tags_deleted: int,
     *     review_sentences_deleted: int,
     *     sections_deleted: int,
     *     syntheses_redacted: int,
     *     takedown_recorded: bool
     * }
     */
    public function purgeEntityFromSearchAndSynthesis(
        int $procurementId,
        ?int $documentVersionId = null,
        ?string $epochMonthForTakedown = null,
        bool $recordArchiveTakedown = true,
    ): array {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }
        if ($documentVersionId !== null && $documentVersionId <= 0) {
            throw new InvalidArgumentException('documentVersionId must be positive or null.');
        }
        if ($epochMonthForTakedown !== null) {
            self::assertValidEpochMonth($epochMonthForTakedown);
        }

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $procurementId,
            $documentVersionId,
            $epochMonthForTakedown,
            $recordArchiveTakedown,
        ): array {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [self::LOCK_KEY_PREFIX.$procurementId],
            );

            $takedownRecorded = false;
            if ($recordArchiveTakedown && $epochMonthForTakedown !== null) {
                $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_archive_takedowns (procurement_id, epoch_month, redacted_at, rewritten_at)
                    VALUES (?, ?::date, clock_timestamp(), NULL)
                    ON CONFLICT (procurement_id) DO UPDATE SET
                        redacted_at = LEAST(intel_archive_takedowns.redacted_at, EXCLUDED.redacted_at),
                        rewritten_at = NULL
                    SQL, [$procurementId, $epochMonthForTakedown]);
                $takedownRecorded = true;
            }

            if ($documentVersionId === null) {
                $factsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_searchable_facts
                    WHERE procurement_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId]);

                $tagsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_entity_tags
                    WHERE procurement_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId]);

                $sentencesDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_review_sentences
                    WHERE procurement_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId]);

                $sectionsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_document_sections s
                    USING intel_document_syntheses syn
                    WHERE s.epoch_month = syn.epoch_month
                      AND s.synthesis_id = syn.id
                      AND syn.procurement_id = ?
                      AND syn.tenant_id IS NULL
                    SQL, [$procurementId]);

                $synthesesRedacted = $connection->update(<<<'SQL'
                    UPDATE intel_document_syntheses
                    SET state = ?,
                        is_active = false,
                        redacted_at = COALESCE(redacted_at, clock_timestamp()),
                        payload_inline = NULL,
                        payload_disk = NULL,
                        payload_ref = NULL,
                        payload_byte_offset = NULL,
                        payload_byte_length = NULL,
                        sections_summary = '[]'::jsonb,
                        coverage = '{}'::jsonb
                    WHERE procurement_id = ?
                      AND tenant_id IS NULL
                      AND (
                          redacted_at IS NULL
                          OR is_active = true
                          OR state <> ?
                          OR payload_inline IS NOT NULL
                          OR payload_ref IS NOT NULL
                      )
                    SQL, [
                    SynthesisStateCode::Redacted->value,
                    $procurementId,
                    SynthesisStateCode::Redacted->value,
                ]);
            } else {
                $factsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_searchable_facts
                    WHERE procurement_id = ?
                      AND document_version_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId, $documentVersionId]);

                $tagsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_entity_tags
                    WHERE procurement_id = ?
                      AND entity_kind_id = ?
                      AND entity_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId, TaxonomyEntityKindCode::DocumentVersion->value, (string) $documentVersionId]);

                $sentencesDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_review_sentences
                    WHERE procurement_id = ?
                      AND level_id = 1
                      AND subject_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId, $documentVersionId]);

                $sectionsDeleted = $connection->delete(<<<'SQL'
                    DELETE FROM intel_document_sections s
                    USING intel_document_syntheses syn
                    WHERE s.epoch_month = syn.epoch_month
                      AND s.synthesis_id = syn.id
                      AND syn.procurement_id = ?
                      AND syn.document_version_id = ?
                      AND syn.tenant_id IS NULL
                    SQL, [$procurementId, $documentVersionId]);

                $synthesesRedacted = $connection->update(<<<'SQL'
                    UPDATE intel_document_syntheses
                    SET state = ?,
                        is_active = false,
                        redacted_at = COALESCE(redacted_at, clock_timestamp()),
                        payload_inline = NULL,
                        payload_disk = NULL,
                        payload_ref = NULL,
                        payload_byte_offset = NULL,
                        payload_byte_length = NULL,
                        sections_summary = '[]'::jsonb,
                        coverage = '{}'::jsonb
                    WHERE procurement_id = ?
                      AND document_version_id = ?
                      AND tenant_id IS NULL
                      AND (
                          redacted_at IS NULL
                          OR is_active = true
                          OR state <> ?
                          OR payload_inline IS NOT NULL
                          OR payload_ref IS NOT NULL
                      )
                    SQL, [
                    SynthesisStateCode::Redacted->value,
                    $procurementId,
                    $documentVersionId,
                    SynthesisStateCode::Redacted->value,
                ]);
            }

            return [
                'facts_deleted' => $factsDeleted,
                'tags_deleted' => $tagsDeleted,
                'review_sentences_deleted' => $sentencesDeleted,
                'sections_deleted' => $sectionsDeleted,
                'syntheses_redacted' => $synthesesRedacted,
                'takedown_recorded' => $takedownRecorded,
            ];
        });
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function normalizePositiveInts(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $unique[$id] = true;
            }
        }

        $result = array_keys($unique);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @param  list<int>  $values
     */
    private static function encodePgIntArray(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }

    private static function assertValidEpochMonth(string $epochMonth): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-01$/D', $epochMonth, $matches) !== 1
            || ! checkdate((int) $matches[2], 1, (int) $matches[1])) {
            throw new InvalidArgumentException("epoch_month must be YYYY-MM-01, got '{$epochMonth}'.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function rowArray(mixed $row): array
    {
        if (! is_object($row)) {
            throw new RuntimeException('Expected database row object.');
        }

        $out = [];
        foreach (get_object_vars($row) as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function reqInt(array $attrs, string $key): int
    {
        $value = $attrs[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new RuntimeException("Expected integer column '{$key}'.");
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function nullableInt(array $attrs, string $key): ?int
    {
        $value = $attrs[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function reqString(array $attrs, string $key): string
    {
        $value = $attrs[$key] ?? null;
        if (! is_string($value)) {
            throw new RuntimeException("Expected string column '{$key}'.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function nullableString(array $attrs, string $key): ?string
    {
        $value = $attrs[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function reqBool(array $attrs, string $key): bool
    {
        $value = $attrs[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 't' || $value === 'true' || $value === 1 || $value === '1') {
            return true;
        }
        if ($value === 'f' || $value === 'false' || $value === 0 || $value === '0') {
            return false;
        }

        throw new RuntimeException("Expected boolean column '{$key}'.");
    }
}
