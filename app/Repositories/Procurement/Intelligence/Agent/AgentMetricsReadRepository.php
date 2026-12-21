<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

/**
 * Read-only SQL-репозиторий данных для детерминированных метрик `coverage/1`,
 * `requirement_share/1` и `confirmed_supply_qty/1` (06.1b, S06, S11).
 *
 * Гарантии:
 * - все SQL-запросы изолированы в `app/Repositories/**` (`scripts/check-domain-boundaries.php`);
 * - 0 cross-DB JOIN;
 * - каждый запрос к `agelto_intel` строго фильтрует `tenant_id IS NULL` и `redacted_at IS NULL`.
 */
final readonly class AgentMetricsReadRepository
{
    public function __construct(
        private string $coreConnection = 'pgsql',
        private string $intelConnection = 'intel',
    ) {}

    /**
     * Загружает `content_hash` (SHA-256) версий документов из `agelto.prc_document_versions`
     * для расчёта уникальных документов по `content_sha256` в `coverage/1`.
     *
     * @param  list<int>  $versionIds
     * @return array<int, string>
     */
    public function loadContentHashesByVersionIds(array $versionIds): array
    {
        $clean = self::normalizePositiveInts($versionIds);
        if ($clean === []) {
            return [];
        }

        $rows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT id, encode(content_hash, 'hex') AS content_hash
            FROM prc_document_versions
            WHERE id = ANY(?::bigint[])
              AND content_hash IS NOT NULL
            SQL, [self::encodePgIntArray($clean)]);

        $hashes = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $id = self::reqInt($attrs, 'id');
            $hash = strtolower(trim(self::reqString($attrs, 'content_hash')));
            if ($hash !== '') {
                $hashes[$id] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * Загружает множество `estimate_id` закупок, у которых `duplicate_of_estimate_id IS NOT NULL` в `agelto`.
     *
     * @param  list<int>  $procurementIds
     * @return array<int, int> map<estimate_id, duplicate_of_estimate_id>
     */
    public function loadDuplicateEstimateMap(array $procurementIds): array
    {
        $clean = self::normalizePositiveInts($procurementIds);
        if ($clean === []) {
            return [];
        }

        $rows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT id, duplicate_of_estimate_id
            FROM prc_estimates
            WHERE procurement_id = ANY(?::bigint[])
              AND duplicate_of_estimate_id IS NOT NULL
            SQL, [self::encodePgIntArray($clean)]);

        $map = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $map[self::reqInt($attrs, 'id')] = self::reqInt($attrs, 'duplicate_of_estimate_id');
        }

        return $map;
    }

    /**
     * Загружает проверенные (accepted/partial) активные секции документов в `agelto_intel`
     * для заданных закупок (строго `tenant_id IS NULL`, `is_active = true`, `redacted_at IS NULL`).
     *
     * Исключает `kac` и `marketplace_offer`, если не передан явный список ролей.
     *
     * @param  list<int>  $procurementIds
     * @param  list<int>|null  $sectionRoleIds
     * @return array<int, list<array{synthesis_id: string, document_version_id: int, section_role_id: int, status_id: int, content_sha256: string}>>
     */
    public function loadVerifiedSectionsByProcurement(
        array $procurementIds,
        ?array $sectionRoleIds = null,
    ): array {
        $clean = self::normalizePositiveInts($procurementIds);
        if ($clean === []) {
            return [];
        }

        $roles = $sectionRoleIds !== null
            ? self::normalizePositiveInts($sectionRoleIds)
            : [
                SectionRoleCode::TechSpec->value,
                SectionRoleCode::Specification->value,
                SectionRoleCode::Vor->value,
                SectionRoleCode::ContractDraft->value,
                SectionRoleCode::Schedule->value,
            ];

        if ($roles === []) {
            return [];
        }

        try {
            $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
                SELECT
                    s.procurement_id,
                    s.id::text AS synthesis_id,
                    s.document_version_id,
                    s.content_sha256,
                    sec.section_role_id,
                    sec.status_id
                FROM intel_document_syntheses s
                JOIN intel_document_sections sec
                    ON sec.epoch_month = s.epoch_month
                   AND sec.synthesis_id = s.id
                WHERE s.procurement_id = ANY(?::bigint[])
                  AND s.tenant_id IS NULL
                  AND s.is_active = true
                  AND s.state = ?
                  AND s.redacted_at IS NULL
                  AND sec.section_role_id = ANY(?::smallint[])
                  AND sec.status_id = ANY(?::smallint[])
                ORDER BY s.procurement_id ASC, s.document_version_id ASC, sec.section_role_id ASC
                SQL, [
                self::encodePgIntArray($clean),
                SynthesisStateCode::Active->value,
                self::encodePgIntArray($roles),
                self::encodePgIntArray([SectionStatusCode::Accepted->value, SectionStatusCode::Partial->value]),
            ]);
        } catch (QueryException|PDOException) {
            return [];
        }

        $grouped = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $procId = self::reqInt($attrs, 'procurement_id');
            $grouped[$procId][] = [
                'synthesis_id' => self::reqString($attrs, 'synthesis_id'),
                'document_version_id' => self::reqInt($attrs, 'document_version_id'),
                'section_role_id' => self::reqInt($attrs, 'section_role_id'),
                'status_id' => self::reqInt($attrs, 'status_id'),
                'content_sha256' => strtolower(trim(self::reqString($attrs, 'content_sha256'))),
            ];
        }

        return $grouped;
    }

    /**
     * Загружает факты из `intel_searchable_facts` для заданных видимых закупок и разрешённых семейств
     * источников (строго `tenant_id IS NULL`, `redacted_at IS NULL`, `pii_state IN (1, 2)`).
     *
     * @param  list<int>  $procurementIds
     * @param  list<int>  $allowedSourceFamilyIds
     * @return list<array{
     *     id: int,
     *     procurement_id: int,
     *     document_version_id: ?int,
     *     synthesis_id: ?string,
     *     source_family_id: int,
     *     source_result_id: string,
     *     item_ref: string,
     *     object_ref: ?string,
     *     value_kind_id: int,
     *     role_id: int,
     *     actor_id: int,
     *     polarity_id: int,
     *     parameter_code: ?string,
     *     num_min_si: ?string,
     *     num_max_si: ?string,
     *     unit_id: int,
     *     unit_raw: ?string,
     *     effective_term_ids: list<int>,
     *     search_text: string
     * }>
     */
    public function loadFactsForProcurements(
        array $procurementIds,
        array $allowedSourceFamilyIds,
    ): array {
        $cleanProcIds = self::normalizePositiveInts($procurementIds);
        $cleanFamilyIds = self::normalizePositiveInts($allowedSourceFamilyIds);
        if ($cleanProcIds === [] || $cleanFamilyIds === []) {
            return [];
        }

        try {
            $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
                SELECT
                    id,
                    procurement_id,
                    document_version_id,
                    synthesis_id::text AS synthesis_id,
                    source_family_id,
                    source_result_id,
                    item_ref,
                    object_ref,
                    value_kind_id,
                    role_id,
                    actor_id,
                    polarity_id,
                    parameter_code,
                    num_min_si::text AS num_min_si,
                    num_max_si::text AS num_max_si,
                    unit_id,
                    unit_raw,
                    effective_term_ids::text AS effective_term_ids,
                    search_text
                FROM intel_searchable_facts
                WHERE procurement_id = ANY(?::bigint[])
                  AND source_family_id = ANY(?::smallint[])
                  AND tenant_id IS NULL
                  AND redacted_at IS NULL
                  AND pii_state IN (1, 2)
                ORDER BY procurement_id ASC, id ASC
                SQL, [
                self::encodePgIntArray($cleanProcIds),
                self::encodePgIntArray($cleanFamilyIds),
            ]);
        } catch (QueryException|PDOException) {
            return [];
        }

        $facts = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $facts[] = [
                'id' => self::reqInt($attrs, 'id'),
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'document_version_id' => self::nullableInt($attrs, 'document_version_id'),
                'synthesis_id' => self::nullableString($attrs, 'synthesis_id'),
                'source_family_id' => self::reqInt($attrs, 'source_family_id'),
                'source_result_id' => self::reqString($attrs, 'source_result_id'),
                'item_ref' => self::reqString($attrs, 'item_ref'),
                'object_ref' => self::nullableString($attrs, 'object_ref'),
                'value_kind_id' => self::reqInt($attrs, 'value_kind_id'),
                'role_id' => self::reqInt($attrs, 'role_id'),
                'actor_id' => self::reqInt($attrs, 'actor_id'),
                'polarity_id' => self::reqInt($attrs, 'polarity_id'),
                'parameter_code' => self::nullableString($attrs, 'parameter_code'),
                'num_min_si' => self::nullableString($attrs, 'num_min_si'),
                'num_max_si' => self::nullableString($attrs, 'num_max_si'),
                'unit_id' => self::reqInt($attrs, 'unit_id'),
                'unit_raw' => self::nullableString($attrs, 'unit_raw'),
                'effective_term_ids' => self::parsePgIntArray(self::nullableString($attrs, 'effective_term_ids')),
                'search_text' => self::reqString($attrs, 'search_text'),
            ];
        }

        return $facts;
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

    /**
     * @return list<int>
     */
    private static function parsePgIntArray(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $trimmed = trim($raw, "{} \t\n\r\0\x0B");
        if ($trimmed === '') {
            return [];
        }

        $out = [];
        foreach (explode(',', $trimmed) as $part) {
            $clean = trim($part);
            if ($clean !== '' && preg_match('/^-?\d+$/D', $clean) === 1) {
                $out[] = (int) $clean;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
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

    /** @param array<string, mixed> $attrs */
    private static function reqString(array $attrs, string $key): string
    {
        $val = $attrs[$key] ?? null;
        if (! is_string($val)) {
            throw new RuntimeException("Expected string column '{$key}'.");
        }

        return $val;
    }

    /** @param array<string, mixed> $attrs */
    private static function nullableString(array $attrs, string $key): ?string
    {
        $val = $attrs[$key] ?? null;

        return is_string($val) ? $val : null;
    }

    /** @param array<string, mixed> $attrs */
    private static function reqInt(array $attrs, string $key): int
    {
        $val = $attrs[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val) && preg_match('/^-?\d+$/D', $val) === 1) {
            return (int) $val;
        }

        throw new RuntimeException("Expected integer column '{$key}'.");
    }

    /** @param array<string, mixed> $attrs */
    private static function nullableInt(array $attrs, string $key): ?int
    {
        $val = $attrs[$key] ?? null;
        if ($val === null) {
            return null;
        }

        return self::reqInt($attrs, $key);
    }
}
