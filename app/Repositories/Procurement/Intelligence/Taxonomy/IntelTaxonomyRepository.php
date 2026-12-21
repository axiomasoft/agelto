<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Taxonomy;

use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий иерархической таксономии (`intel_taxonomy_terms`), полиморфных тегов
 * (`intel_entity_tags`) и привязки категорий лотов (`intel_lot_profiles`) во внешней БД
 * `agelto_intel` (04.2, S04 §6, S11 §3).
 *
 * Все операции выполняются строго на `DB::connection('intel')` с соблюдением инварианта v1
 * `tenant_id IS NULL`.
 */
final readonly class IntelTaxonomyRepository
{
    private const int MAX_HIERARCHY_DEPTH = 20;

    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно создаёт или обновляет термин таксономии по `slug`.
     *
     * @param  list<string>  $aliases
     * @param  array<string, mixed>  $externalCodes
     * @param  array<string, mixed>  $attributes
     */
    public function upsertTerm(
        string $slug,
        TaxonomyAxisCode|string $kind,
        string $label,
        ?int $parentId = null,
        array $aliases = [],
        ?string $code = null,
        int $statusId = 2,
        ?int $mergedIntoId = null,
        int $originId = 1,
        array $externalCodes = [],
        array $attributes = [],
    ): TaxonomyTermRecord {
        $normalizedSlug = self::normalizeSlug($slug);
        $axis = $kind instanceof TaxonomyAxisCode ? $kind : TaxonomyAxisCode::fromKey($kind);
        $normalizedCode = $code !== null && trim($code) !== ''
            ? self::normalizeSlug($code)
            : $normalizedSlug;
        $normalizedLabel = trim($label);

        if ($normalizedLabel === '') {
            throw new InvalidArgumentException('Taxonomy term label must be non-empty.');
        }

        if ($parentId !== null && $parentId <= 0) {
            throw new InvalidArgumentException('Taxonomy term parent_id must be positive or null.');
        }

        if ($mergedIntoId !== null && $mergedIntoId <= 0) {
            throw new InvalidArgumentException('Taxonomy term merged_into_id must be positive or null.');
        }

        if (! in_array($statusId, [1, 2, 3, 4], true)) {
            throw new InvalidArgumentException("Invalid taxonomy term status_id: {$statusId}.");
        }

        if (! in_array($originId, [1, 2, 3], true)) {
            throw new InvalidArgumentException("Invalid taxonomy term origin_id: {$originId}.");
        }

        $normalizedAliases = self::normalizeAliases($aliases);
        $aliasesLiteral = self::encodePgTextArray($normalizedAliases);
        $externalCodesJson = json_encode($externalCodes === [] ? (object) [] : $externalCodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $attributesJson = json_encode($attributes === [] ? (object) [] : $attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $connection = DB::connection($this->connection);

        $row = $connection->selectOne(<<<'SQL'
            INSERT INTO intel_taxonomy_terms (
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                aliases,
                external_codes,
                status_id,
                merged_into_id,
                origin_id,
                attributes,
                created_at,
                updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?::text[], ?::jsonb, ?, ?, ?, ?::jsonb, clock_timestamp(), clock_timestamp()
            )
            ON CONFLICT (slug) DO UPDATE SET
                axis_id = EXCLUDED.axis_id,
                kind = EXCLUDED.kind,
                code = EXCLUDED.code,
                parent_id = EXCLUDED.parent_id,
                label = EXCLUDED.label,
                aliases = EXCLUDED.aliases,
                external_codes = EXCLUDED.external_codes,
                status_id = EXCLUDED.status_id,
                merged_into_id = EXCLUDED.merged_into_id,
                origin_id = EXCLUDED.origin_id,
                attributes = EXCLUDED.attributes,
                updated_at = clock_timestamp()
            RETURNING
                id,
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                array_to_json(aliases)::text AS aliases_json,
                external_codes::text AS external_codes_json,
                status_id,
                merged_into_id,
                origin_id,
                attributes::text AS attributes_json
            SQL, [
            $normalizedSlug,
            $axis->value,
            $axis->key(),
            $normalizedCode,
            $parentId,
            $normalizedLabel,
            $aliasesLiteral,
            $externalCodesJson,
            $statusId,
            $mergedIntoId,
            $originId,
            $attributesJson,
        ]);

        if ($row === null) {
            throw new RuntimeException("Failed to upsert taxonomy term '{$normalizedSlug}'.");
        }

        return self::hydrateTerm($row);
    }

    public function findBySlug(string $slug): ?TaxonomyTermRecord
    {
        $normalized = self::normalizeSlug($slug);
        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id,
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                array_to_json(aliases)::text AS aliases_json,
                external_codes::text AS external_codes_json,
                status_id,
                merged_into_id,
                origin_id,
                attributes::text AS attributes_json
            FROM intel_taxonomy_terms
            WHERE slug = ?
            LIMIT 1
            SQL, [$normalized]);

        return $row === null ? null : self::hydrateTerm($row);
    }

    public function findById(int $id): ?TaxonomyTermRecord
    {
        if ($id <= 0) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id,
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                array_to_json(aliases)::text AS aliases_json,
                external_codes::text AS external_codes_json,
                status_id,
                merged_into_id,
                origin_id,
                attributes::text AS attributes_json
            FROM intel_taxonomy_terms
            WHERE id = ?
            LIMIT 1
            SQL, [$id]);

        return $row === null ? null : self::hydrateTerm($row);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, TaxonomyTermRecord>
     */
    public function findByIds(array $ids): array
    {
        $cleanIds = self::normalizePositiveInts($ids);
        if ($cleanIds === []) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                id,
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                array_to_json(aliases)::text AS aliases_json,
                external_codes::text AS external_codes_json,
                status_id,
                merged_into_id,
                origin_id,
                attributes::text AS attributes_json
            FROM intel_taxonomy_terms
            WHERE id = ANY(?::integer[])
            ORDER BY id ASC
            SQL, [self::encodePgIntArray($cleanIds)]);

        $result = [];
        foreach ($rows as $row) {
            $term = self::hydrateTerm($row);
            $result[$term->id] = $term;
        }

        return $result;
    }

    /**
     * Разворачивает переданные `termIds` вниз по иерархии `parent_id` (сама вершина + все потомки
     * + канонические цели `merged_into_id` и объединённые в них синонимы) для фасетного отбора
     * `WHERE effective_term_ids && ?::integer[]`.
     *
     * @param  list<int>  $termIds
     * @return list<int>
     */
    public function expandHierarchy(array $termIds): array
    {
        $cleanIds = self::normalizePositiveInts($termIds);
        if ($cleanIds === []) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            WITH RECURSIVE seed AS (
                SELECT id, merged_into_id
                FROM intel_taxonomy_terms
                WHERE id = ANY(?::integer[])
            ),
            canonical_roots AS (
                SELECT id FROM seed
                UNION
                SELECT merged_into_id AS id FROM seed WHERE merged_into_id IS NOT NULL
            ),
            descendants AS (
                SELECT t.id, 0 AS depth, ARRAY[t.id] AS path
                FROM intel_taxonomy_terms t
                JOIN canonical_roots r ON r.id = t.id
                UNION ALL
                SELECT child.id, d.depth + 1 AS depth, d.path || child.id
                FROM intel_taxonomy_terms child
                JOIN descendants d ON (child.parent_id = d.id OR child.merged_into_id = d.id)
                WHERE d.depth < ?
                  AND NOT (child.id = ANY(d.path))
            )
            SELECT DISTINCT id
            FROM descendants
            ORDER BY id ASC
            SQL, [self::encodePgIntArray($cleanIds), self::MAX_HIERARCHY_DEPTH]);

        $expanded = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $expanded[] = self::reqInt($attrs, 'id');
        }

        return $expanded;
    }

    /**
     * Вычисляет денормализованный `effective_term_ids` для записи в `intel_searchable_facts`:
     * все прямые `term_id` + вся их цепочка предков вверх по `parent_id` + цели `merged_into_id`.
     *
     * @param  list<int>  $directTermIds
     * @return list<int>
     */
    public function computeEffectiveTermIds(array $directTermIds): array
    {
        $cleanIds = self::normalizePositiveInts($directTermIds);
        if ($cleanIds === []) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            WITH RECURSIVE ancestors AS (
                SELECT t.id, t.parent_id, t.merged_into_id, 0 AS depth, ARRAY[t.id] AS path
                FROM intel_taxonomy_terms t
                WHERE t.id = ANY(?::integer[])
                UNION ALL
                SELECT parent.id, parent.parent_id, parent.merged_into_id, a.depth + 1 AS depth, a.path || parent.id
                FROM intel_taxonomy_terms parent
                JOIN ancestors a ON (parent.id = a.parent_id OR parent.id = a.merged_into_id)
                WHERE a.depth < ?
                  AND NOT (parent.id = ANY(a.path))
            )
            SELECT DISTINCT id
            FROM ancestors
            ORDER BY id ASC
            SQL, [self::encodePgIntArray($cleanIds), self::MAX_HIERARCHY_DEPTH]);

        $effective = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $effective[] = self::reqInt($attrs, 'id');
        }

        return $effective;
    }

    /**
     * Разрешает строку (slug, code, label или синоним из `aliases TEXT[]`) в термины таксономии.
     *
     * @return list<TaxonomyTermRecord>
     */
    public function resolveAliases(string $queryOrAlias, TaxonomyAxisCode|string|null $kind = null): array
    {
        $normalized = self::normalizeAliasToken($queryOrAlias);
        if ($normalized === '') {
            return [];
        }

        $axisId = null;
        if ($kind !== null) {
            $axis = $kind instanceof TaxonomyAxisCode ? $kind : TaxonomyAxisCode::fromKey($kind);
            $axisId = $axis->value;
        }

        $bindings = [$normalized, $normalized, $normalized, self::encodePgTextArray([$normalized])];
        $axisClause = '';
        if ($axisId !== null) {
            $axisClause = 'AND axis_id = ?';
            $bindings[] = $axisId;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT
                id,
                slug,
                axis_id,
                kind,
                code,
                parent_id,
                label,
                array_to_json(aliases)::text AS aliases_json,
                external_codes::text AS external_codes_json,
                status_id,
                merged_into_id,
                origin_id,
                attributes::text AS attributes_json
            FROM intel_taxonomy_terms
            WHERE (
                lower(slug) = ?
                OR lower(code) = ?
                OR lower(label) = ?
                OR aliases @> ?::text[]
            )
              {$axisClause}
            ORDER BY id ASC
            SQL, $bindings);

        $resolved = [];
        $mergedTargetIds = [];
        foreach ($rows as $row) {
            $term = self::hydrateTerm($row);
            if ($term->mergedIntoId !== null) {
                $mergedTargetIds[] = $term->mergedIntoId;
            }
            $resolved[$term->id] = $term;
        }

        if ($mergedTargetIds !== []) {
            foreach ($this->findByIds($mergedTargetIds) as $canonical) {
                $resolved[$canonical->id] = $canonical;
            }
        }

        ksort($resolved, SORT_NUMERIC);

        return array_values($resolved);
    }

    /**
     * Идемпотентно синхронизирует теги сущности в `intel_entity_tags` по ключу
     * `(epoch_month, entity_kind_id, entity_id, term_id)` с жёстким `tenant_id = NULL`.
     *
     * @param  list<EntityTagInput>  $tags
     * @return int число активных тегов сущности после синхронизации
     */
    public function syncEntityTags(
        string $epochMonth,
        TaxonomyEntityKindCode $entityKind,
        string $entityId,
        int $procurementId,
        array $tags,
        ?int $lotId = null,
        bool $pruneStale = true,
    ): int {
        self::assertValidEpochMonth($epochMonth);
        $normalizedEntityId = trim($entityId);
        if ($normalizedEntityId === '' || $procurementId <= 0) {
            throw new InvalidArgumentException('entityId must be non-empty and procurementId must be positive.');
        }

        $deduped = [];
        foreach ($tags as $tag) {
            if ($tag->termId <= 0) {
                throw new InvalidArgumentException('Entity tag termId must be positive.');
            }
            $deduped[$tag->termId] = $tag;
        }

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $entityKind,
            $normalizedEntityId,
            $procurementId,
            $lotId,
            $deduped,
            $pruneStale,
        ): int {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                [IntelTakedownRepository::LOCK_KEY_PREFIX.$procurementId],
            );

            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('intel-entity-tags:%s:%d:%s', $epochMonth, $entityKind->value, $normalizedEntityId)],
            );

            $takedownRow = $connection->selectOne(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM intel_archive_takedowns
                    WHERE procurement_id = ?
                      AND redacted_at IS NOT NULL
                ) AS active
                SQL, [$procurementId]);

            if ($takedownRow !== null && self::isTruthy(self::rowArray($takedownRow)['active'] ?? false)) {
                return 0;
            }

            if ($entityKind === TaxonomyEntityKindCode::DocumentVersion && ctype_digit($normalizedEntityId)) {
                $docRedactedRow = $connection->selectOne(<<<'SQL'
                    SELECT EXISTS (
                        SELECT 1
                        FROM intel_document_syntheses
                        WHERE document_version_id = ?
                          AND tenant_id IS NULL
                          AND (redacted_at IS NOT NULL OR state = ?)
                    ) AS active
                    SQL, [(int) $normalizedEntityId, SynthesisStateCode::Redacted->value]);

                if ($docRedactedRow !== null && self::isTruthy(self::rowArray($docRedactedRow)['active'] ?? false)) {
                    return 0;
                }
            }

            $activeTermIds = [];
            foreach ($deduped as $tag) {
                $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_entity_tags (
                        epoch_month,
                        entity_kind_id,
                        entity_id,
                        procurement_id,
                        lot_id,
                        tenant_id,
                        term_id,
                        axis_id,
                        relation_role_id,
                        provenance_tier_id,
                        source_ref,
                        is_active
                    ) VALUES (
                        ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, true
                    )
                    ON CONFLICT (epoch_month, entity_kind_id, entity_id, term_id)
                    DO UPDATE SET
                        procurement_id = EXCLUDED.procurement_id,
                        lot_id = EXCLUDED.lot_id,
                        axis_id = EXCLUDED.axis_id,
                        relation_role_id = EXCLUDED.relation_role_id,
                        provenance_tier_id = EXCLUDED.provenance_tier_id,
                        source_ref = EXCLUDED.source_ref,
                        is_active = true
                    WHERE intel_entity_tags.tenant_id IS NULL
                    SQL, [
                    $epochMonth,
                    $entityKind->value,
                    $normalizedEntityId,
                    $procurementId,
                    $lotId,
                    $tag->termId,
                    $tag->axis->value,
                    $tag->relationRole->value,
                    $tag->provenanceTier->value,
                    $tag->sourceRef,
                ]);
                $activeTermIds[] = $tag->termId;
            }

            if ($pruneStale) {
                if ($activeTermIds === []) {
                    $connection->update(<<<'SQL'
                        UPDATE intel_entity_tags
                        SET is_active = false
                        WHERE epoch_month = ?
                          AND entity_kind_id = ?
                          AND entity_id = ?
                          AND tenant_id IS NULL
                          AND is_active = true
                        SQL, [$epochMonth, $entityKind->value, $normalizedEntityId]);
                } else {
                    $connection->update(<<<'SQL'
                        UPDATE intel_entity_tags
                        SET is_active = false
                        WHERE epoch_month = ?
                          AND entity_kind_id = ?
                          AND entity_id = ?
                          AND tenant_id IS NULL
                          AND is_active = true
                          AND NOT (term_id = ANY(?::integer[]))
                        SQL, [$epochMonth, $entityKind->value, $normalizedEntityId, self::encodePgIntArray($activeTermIds)]);
                }
            }

            return count($activeTermIds);
        });
    }

    /**
     * Возвращает активные `term_id` для закупки (и опционально конкретного лота) с `tenant_id IS NULL`.
     *
     * @return list<int>
     */
    public function listActiveTermIdsForProcurement(int $procurementId, ?int $lotId = null): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $bindings = [$procurementId];
        $lotClause = '';
        if ($lotId !== null) {
            $lotClause = 'AND (lot_id IS NULL OR lot_id = ?)';
            $bindings[] = $lotId;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT DISTINCT term_id
            FROM intel_entity_tags
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND is_active = true
              AND NOT EXISTS (
                  SELECT 1
                  FROM intel_archive_takedowns t
                  WHERE t.procurement_id = intel_entity_tags.procurement_id
                    AND t.redacted_at IS NOT NULL
              )
              {$lotClause}
            ORDER BY term_id ASC
            SQL, $bindings);

        $termIds = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $termIds[] = self::reqInt($attrs, 'term_id');
        }

        return $termIds;
    }

    /**
     * Удаляет теги конкретной версии документа при смене `current_version_id` / `removed_at` / отзыве.
     */
    public function deleteTagsForDocumentVersion(int $procurementId, int $documentVersionId): int
    {
        if ($procurementId <= 0 || $documentVersionId <= 0) {
            return 0;
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_entity_tags
            WHERE procurement_id = ?
              AND entity_kind_id = ?
              AND entity_id = ?
              AND tenant_id IS NULL
            SQL, [$procurementId, TaxonomyEntityKindCode::DocumentVersion->value, (string) $documentVersionId]);
    }

    /**
     * Устанавливает `primary_category_term_id` в `intel_lot_profiles` (валидируется FK на `intel_taxonomy_terms`).
     */
    public function setLotPrimaryCategory(int $procurementId, string $lotExternalKey, ?int $termId): int
    {
        if ($procurementId <= 0 || trim($lotExternalKey) === '') {
            throw new InvalidArgumentException('procurementId must be positive and lotExternalKey non-empty.');
        }

        return DB::connection($this->connection)->update(<<<'SQL'
            UPDATE intel_lot_profiles
            SET primary_category_term_id = ?,
                updated_at = clock_timestamp()
            WHERE procurement_id = ?
              AND lot_external_key = ?
              AND tenant_id IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM intel_archive_takedowns t
                  WHERE t.procurement_id = intel_lot_profiles.procurement_id
                    AND t.redacted_at IS NOT NULL
              )
            SQL, [$termId, $procurementId, trim($lotExternalKey)]);
    }

    private static function hydrateTerm(mixed $row): TaxonomyTermRecord
    {
        $attrs = self::rowArray($row);

        $aliasesDecoded = json_decode(self::reqString($attrs, 'aliases_json'), true, 512, JSON_THROW_ON_ERROR);
        $aliases = [];
        if (is_array($aliasesDecoded)) {
            foreach ($aliasesDecoded as $alias) {
                if (is_string($alias) && $alias !== '') {
                    $aliases[] = $alias;
                }
            }
        }

        $externalCodes = self::decodeAssocJson(self::reqString($attrs, 'external_codes_json'));
        $attributes = self::decodeAssocJson(self::reqString($attrs, 'attributes_json'));

        return new TaxonomyTermRecord(
            id: self::reqInt($attrs, 'id'),
            slug: self::reqString($attrs, 'slug'),
            axis: TaxonomyAxisCode::from(self::reqInt($attrs, 'axis_id')),
            kind: self::reqString($attrs, 'kind'),
            code: self::reqString($attrs, 'code'),
            parentId: self::nullableInt($attrs, 'parent_id'),
            label: self::reqString($attrs, 'label'),
            aliases: $aliases,
            statusId: self::reqInt($attrs, 'status_id'),
            mergedIntoId: self::nullableInt($attrs, 'merged_into_id'),
            originId: self::reqInt($attrs, 'origin_id'),
            externalCodes: $externalCodes,
            attributes: $attributes,
        );
    }

    private static function normalizeSlug(string $slug): string
    {
        $normalized = mb_strtolower(trim($slug), 'UTF-8');
        if ($normalized === '') {
            throw new InvalidArgumentException('Taxonomy slug must be non-empty.');
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $aliases
     * @return list<string>
     */
    private static function normalizeAliases(array $aliases): array
    {
        $unique = [];
        foreach ($aliases as $alias) {
            $token = self::normalizeAliasToken($alias);
            if ($token !== '') {
                $unique[$token] = true;
            }
        }

        return array_keys($unique);
    }

    private static function normalizeAliasToken(string $value): string
    {
        $trimmed = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_strtolower($trimmed, 'UTF-8');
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
     * @param  list<string>  $values
     */
    private static function encodePgTextArray(array $values): string
    {
        if ($values === []) {
            return '{}';
        }

        $escaped = array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            $values,
        );

        return '{'.implode(',', $escaped).'}';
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
        if (preg_match('/^\d{4}-\d{2}-01$/D', $epochMonth) !== 1) {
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
     * @return array<string, mixed>
     */
    private static function decodeAssocJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $key => $value) {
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

    private static function isTruthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 'true' || $value === 1 || $value === '1';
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
}
