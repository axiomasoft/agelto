<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Services\Procurement\Intelligence\Storage\IntelCapabilities;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий чтения витрины `intel_searchable_facts`, `intel_review_sentences` и активных
 * синтезов во внешней БД `agelto_intel` (04.2, S04, S11).
 *
 * Поддерживает обе ветки `IntelCapabilities`:
 * - `bm25` (`pg_textsearch` `USING bm25 (search_text) WITH (text_config = 'russian')`);
 * - `fallback` (`search_tsv` GIN + `pg_trgm` `search_text %> ?` + `word_similarity`).
 *
 * Жёсткие инварианты на каждый запрос: `tenant_id IS NULL`, `redacted_at IS NULL`, `pii_state IN (1, 2)`,
 * отсутствие кросс-БД JOIN (права AzGuard приходят как список `allowedProcurementIds`).
 */
final readonly class IntelSearchQueryRepository
{
    public const string BM25_INDEX_NAME = 'intel_searchable_facts_search_bm25_idx';

    /**
     * @param  (Closure(CompiledIntelSearchQuery, IntelSearchCriteria, list<int>, list<int>, list<list<int>>): array<int, mixed>)|null  $bm25Executor
     */
    public function __construct(
        private IntelCapabilities $capabilities = new IntelCapabilities,
        private string $connection = 'intel',
        private ?bool $bm25Override = null,
        private ?Closure $bm25Executor = null,
    ) {}

    public function usesBm25(): bool
    {
        if ($this->bm25Override !== null) {
            return $this->bm25Override;
        }

        return $this->capabilities->hasBm25();
    }

    /**
     * @return 'bm25'|'fallback'
     */
    public function activeEngine(): string
    {
        return $this->usesBm25() ? 'bm25' : 'fallback';
    }

    /**
     * Компилирует SQL и параметры для выбранной ветки (`bm25` или `fallback`) без побочных эффектов.
     *
     * @param  list<int>  $allowedProcurementIds
     * @param  list<int>  $allowedSourceFamilyIds
     * @param  list<list<int>>  $facetTermIdGroups  Каждая группа — развёрнутые `term_id` одного фасета (`effective_term_ids && ?::integer[]`).
     * @param  list<int>  $queryAliasTermIds  Развёрнутые `term_id`, разрешённые по синонимам поискового запроса.
     */
    public function compileFactSearchQuery(
        IntelSearchCriteria $criteria,
        array $allowedProcurementIds,
        array $allowedSourceFamilyIds,
        array $facetTermIdGroups = [],
        ?bool $forceBm25 = null,
        array $queryAliasTermIds = [],
    ): CompiledIntelSearchQuery {
        $useBm25 = $forceBm25 ?? $this->usesBm25();
        $engine = $useBm25 ? 'bm25' : 'fallback';

        $queryText = $criteria->normalizedQuery();
        $cleanAliasTermIds = self::normalizePositiveInts($queryAliasTermIds);
        $limit = max(1, min(500, $criteria->limit));

        $selectBindings = [];
        $whereClauses = [
            'f.tenant_id IS NULL',
            'f.redacted_at IS NULL',
            'f.pii_state IN (1, 2)',
            'NOT EXISTS (SELECT 1 FROM intel_archive_takedowns t WHERE t.procurement_id = f.procurement_id AND t.redacted_at IS NOT NULL)',
            '(f.synthesis_id IS NULL OR EXISTS (SELECT 1 FROM intel_document_syntheses s WHERE s.epoch_month = f.epoch_month AND s.id = f.synthesis_id AND s.tenant_id IS NULL AND s.is_active = true AND s.redacted_at IS NULL))',
            'f.procurement_id = ANY(?::bigint[])',
            'f.source_family_id = ANY(?::smallint[])',
        ];
        $whereBindings = [
            self::encodePgIntArray($allowedProcurementIds),
            self::encodePgIntArray($allowedSourceFamilyIds),
        ];

        // Детерминированный семантический приоритет: required > context > offer/example > uncertain,
        // а подтверждённые источники выше marketplace_offer.
        $roleBoostSql = <<<'SQL'
            (CASE f.role_id
                WHEN 1 THEN 1.50
                WHEN 4 THEN 0.40
                WHEN 3 THEN 0.20
                WHEN 2 THEN 0.10
                ELSE 0.00
            END
            + CASE f.source_family_id
                WHEN 9 THEN -0.35
                WHEN 3 THEN 0.30
                WHEN 4 THEN 0.25
                WHEN 2 THEN 0.20
                WHEN 1 THEN 0.15
                ELSE 0.10
            END
            + CASE f.provenance_tier_id
                WHEN 6 THEN 0.25
                WHEN 1 THEN 0.15
                WHEN 2 THEN 0.10
                ELSE 0.00
            END)
            SQL;

        if ($queryText !== '') {
            if ($useBm25) {
                $textScoreSql = sprintf(
                    'GREATEST(0.0, -(f.search_text <@> to_bm25query(?, \'%s\')))',
                    self::BM25_INDEX_NAME,
                );
                $selectBindings[] = $queryText;

                $bm25Match = sprintf(
                    '(f.search_text <@> to_bm25query(?, \'%s\')) < 0',
                    self::BM25_INDEX_NAME,
                );
                if ($cleanAliasTermIds !== []) {
                    $textScoreSql = "({$textScoreSql} + CASE WHEN f.effective_term_ids && ?::integer[] THEN 0.35 ELSE 0.0 END)";
                    $selectBindings[] = self::encodePgIntArray($cleanAliasTermIds);

                    $whereClauses[] = "({$bm25Match} OR f.effective_term_ids && ?::integer[])";
                    $whereBindings[] = $queryText;
                    $whereBindings[] = self::encodePgIntArray($cleanAliasTermIds);
                } else {
                    $whereClauses[] = $bm25Match;
                    $whereBindings[] = $queryText;
                }
            } else {
                $textScoreSql = "(ts_rank_cd(f.search_tsv, websearch_to_tsquery('russian', ?)) + (0.25 * word_similarity(?, f.search_text)))";
                $selectBindings[] = $queryText;
                $selectBindings[] = $queryText;

                if ($cleanAliasTermIds !== []) {
                    $textScoreSql = "({$textScoreSql} + CASE WHEN f.effective_term_ids && ?::integer[] THEN 0.35 ELSE 0.0 END)";
                    $selectBindings[] = self::encodePgIntArray($cleanAliasTermIds);

                    $whereClauses[] = "(f.search_tsv @@ websearch_to_tsquery('russian', ?) OR f.search_text %> ? OR f.effective_term_ids && ?::integer[])";
                    $whereBindings[] = $queryText;
                    $whereBindings[] = $queryText;
                    $whereBindings[] = self::encodePgIntArray($cleanAliasTermIds);
                } else {
                    $whereClauses[] = "(f.search_tsv @@ websearch_to_tsquery('russian', ?) OR f.search_text %> ?)";
                    $whereBindings[] = $queryText;
                    $whereBindings[] = $queryText;
                }
            }
        } else {
            $textScoreSql = '0.0';
        }

        if ($criteria->lotId !== null) {
            $whereClauses[] = 'f.lot_id = ?';
            $whereBindings[] = $criteria->lotId;
        }

        if ($criteria->regionId !== null) {
            $whereClauses[] = 'f.region_id = ?';
            $whereBindings[] = $criteria->regionId;
        }

        if ($criteria->epochMonthFrom !== null) {
            self::assertValidEpochMonth($criteria->epochMonthFrom);
            $whereClauses[] = 'f.epoch_month >= ?::date';
            $whereBindings[] = $criteria->epochMonthFrom;
        }

        if ($criteria->epochMonthTo !== null) {
            self::assertValidEpochMonth($criteria->epochMonthTo);
            $whereClauses[] = 'f.epoch_month <= ?::date';
            $whereBindings[] = $criteria->epochMonthTo;
        }

        if ($criteria->roles !== []) {
            $roleValues = array_values(array_unique(array_map(static fn (RoleCode $r): int => $r->value, $criteria->roles)));
            $whereClauses[] = 'f.role_id = ANY(?::smallint[])';
            $whereBindings[] = self::encodePgIntArray($roleValues);
        }

        if ($criteria->actors !== []) {
            $actorValues = array_values(array_unique(array_map(static fn (ActorCode $a): int => $a->value, $criteria->actors)));
            $whereClauses[] = 'f.actor_id = ANY(?::smallint[])';
            $whereBindings[] = self::encodePgIntArray($actorValues);
        }

        if ($criteria->polarities !== []) {
            $polarityValues = array_values(array_unique(array_map(static fn (PolarityCode $p): int => $p->value, $criteria->polarities)));
            $whereClauses[] = 'f.polarity_id = ANY(?::smallint[])';
            $whereBindings[] = self::encodePgIntArray($polarityValues);
        }

        if ($criteria->valueKinds !== []) {
            $valueKindValues = array_values(array_unique(array_map(static fn (ValueKindCode $v): int => $v->value, $criteria->valueKinds)));
            $whereClauses[] = 'f.value_kind_id = ANY(?::smallint[])';
            $whereBindings[] = self::encodePgIntArray($valueKindValues);
        }

        if ($criteria->parameterCode !== null && trim($criteria->parameterCode) !== '') {
            $whereClauses[] = 'lower(coalesce(f.parameter_code, \'\')) = lower(?)';
            $whereBindings[] = trim($criteria->parameterCode);
        }

        if ($criteria->unitId !== null) {
            $whereClauses[] = 'f.unit_id = ?';
            $whereBindings[] = $criteria->unitId;

            if ($criteria->unitId === 0 && $criteria->unitRaw !== null && trim($criteria->unitRaw) !== '') {
                $whereClauses[] = 'lower(coalesce(f.unit_raw, \'\')) = lower(?)';
                $whereBindings[] = trim($criteria->unitRaw);
            }
        }

        if ($criteria->minValueSi !== null && trim($criteria->minValueSi) !== '') {
            $whereClauses[] = 'COALESCE(f.num_max_si, f.num_min_si) >= ?::numeric(20,6)';
            $whereBindings[] = trim($criteria->minValueSi);
        }

        if ($criteria->maxValueSi !== null && trim($criteria->maxValueSi) !== '') {
            $whereClauses[] = 'COALESCE(f.num_min_si, f.num_max_si) <= ?::numeric(20,6)';
            $whereBindings[] = trim($criteria->maxValueSi);
        }

        foreach ($facetTermIdGroups as $termGroup) {
            $cleanGroup = self::normalizePositiveInts($termGroup);
            if ($cleanGroup === []) {
                continue;
            }
            $whereClauses[] = 'f.effective_term_ids && ?::integer[]';
            $whereBindings[] = self::encodePgIntArray($cleanGroup);
        }

        foreach ($criteria->excludeTerms as $excludeTerm) {
            $trimmed = trim($excludeTerm);
            if ($trimmed === '') {
                continue;
            }
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmed);
            $whereClauses[] = "NOT (f.search_text ILIKE ? ESCAPE '\\')";
            $whereBindings[] = '%'.$escaped.'%';
        }

        $whereSql = implode("\n  AND ", $whereClauses);

        $sql = <<<SQL
            SELECT
                f.id,
                f.epoch_month::text AS epoch_month,
                f.source_result_id,
                f.fact_ordinal,
                f.synthesis_id::text AS synthesis_id,
                f.section_id::text AS section_id,
                f.procurement_id,
                f.lot_id,
                f.document_version_id,
                f.region_id,
                f.source_family_id,
                f.item_ref,
                f.parent_item_ref,
                f.object_ref,
                f.value_kind_id,
                f.role_id,
                f.actor_id,
                f.polarity_id,
                f.provenance_tier_id,
                f.parameter_code,
                f.cat_term_id,
                array_to_json(f.effective_term_ids)::text AS effective_term_ids_json,
                f.num_min_si::text AS num_min_si,
                f.num_max_si::text AS num_max_si,
                f.unit_id,
                f.unit_raw,
                f.evidence_locator::text AS evidence_locator_json,
                f.pii_state,
                f.snapshot_generation,
                f.source_observed_at::text AS source_observed_at,
                f.search_text,
                (({$textScoreSql}) + {$roleBoostSql})::double precision AS rank_score
            FROM intel_searchable_facts f
            WHERE {$whereSql}
            ORDER BY rank_score DESC, f.source_observed_at DESC NULLS LAST, f.procurement_id ASC, f.id ASC
            LIMIT ?
            SQL;

        $bindings = [...$selectBindings, ...$whereBindings, $limit];

        return new CompiledIntelSearchQuery(
            engine: $engine,
            sql: $sql,
            bindings: $bindings,
        );
    }

    /**
     * Выполняет поиск по `intel_searchable_facts` в `agelto_intel` и возвращает ранжированный список фактов.
     *
     * @param  list<int>  $allowedProcurementIds
     * @param  list<int>  $allowedSourceFamilyIds
     * @param  list<list<int>>  $facetTermIdGroups
     * @param  list<int>  $queryAliasTermIds
     * @return array{engine: 'bm25'|'fallback', compiled: CompiledIntelSearchQuery, rows: list<IntelSearchHitRow>}
     */
    public function searchFacts(
        IntelSearchCriteria $criteria,
        array $allowedProcurementIds,
        array $allowedSourceFamilyIds,
        array $facetTermIdGroups = [],
        array $queryAliasTermIds = [],
    ): array {
        $cleanProcIds = self::normalizePositiveInts($allowedProcurementIds);
        $cleanFamilyIds = self::normalizePositiveInts($allowedSourceFamilyIds);

        $compiled = $this->compileFactSearchQuery(
            criteria: $criteria,
            allowedProcurementIds: $cleanProcIds,
            allowedSourceFamilyIds: $cleanFamilyIds,
            facetTermIdGroups: $facetTermIdGroups,
            queryAliasTermIds: $queryAliasTermIds,
        );

        if ($cleanProcIds === [] || $cleanFamilyIds === []) {
            return [
                'engine' => $compiled->engine,
                'compiled' => $compiled,
                'rows' => [],
            ];
        }

        if ($compiled->engine === 'bm25' && $this->bm25Executor !== null) {
            $rawRows = ($this->bm25Executor)(
                $compiled,
                $criteria,
                $cleanProcIds,
                $cleanFamilyIds,
                $facetTermIdGroups,
            );
        } else {
            $rawRows = DB::connection($this->connection)->select($compiled->sql, $compiled->bindings);
        }

        $hits = [];
        foreach ($rawRows as $rawRow) {
            $hits[] = self::hydrateHitRow($rawRow);
        }

        return [
            'engine' => $compiled->engine,
            'compiled' => $compiled,
            'rows' => $hits,
        ];
    }

    /**
     * Читает проверенные фразы обзора (`intel_review_sentences`) для разрешённых закупок.
     *
     * @param  list<int>  $procurementIds
     * @return list<array{
     *     id: string,
     *     epoch_month: string,
     *     procurement_id: int,
     *     subject_id: int,
     *     level_id: int,
     *     mode_id: int,
     *     sentence_ordinal: int,
     *     text: string,
     *     fact_refs: list<string>,
     *     issue_refs: list<string>
     * }>
     */
    public function findReviewSentencesForProcurements(
        array $procurementIds,
        ?string $query = null,
    ): array {
        $cleanIds = self::normalizePositiveInts($procurementIds);
        if ($cleanIds === []) {
            return [];
        }

        $bindings = [self::encodePgIntArray($cleanIds)];
        $textClause = '';
        $trimmedQuery = $query !== null ? trim($query) : '';
        if ($trimmedQuery !== '') {
            $textClause = "AND search_tsv @@ websearch_to_tsquery('russian', ?)";
            $bindings[] = $trimmedQuery;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT
                id::text AS id,
                epoch_month::text AS epoch_month,
                procurement_id,
                subject_id,
                level_id,
                mode_id,
                sentence_ordinal,
                text,
                fact_refs::text AS fact_refs_json,
                issue_refs::text AS issue_refs_json
            FROM intel_review_sentences
            WHERE procurement_id = ANY(?::bigint[])
              AND tenant_id IS NULL
              AND redacted_at IS NULL
              AND pii_state IN (1, 2)
              AND NOT EXISTS (
                  SELECT 1
                  FROM intel_archive_takedowns t
                  WHERE t.procurement_id = intel_review_sentences.procurement_id
                    AND t.redacted_at IS NOT NULL
              )
              AND (
                  intel_review_sentences.synthesis_id IS NULL
                  OR EXISTS (
                      SELECT 1
                      FROM intel_document_syntheses s
                      WHERE s.epoch_month = intel_review_sentences.epoch_month
                        AND s.id = intel_review_sentences.synthesis_id
                        AND s.tenant_id IS NULL
                        AND s.is_active = true
                        AND s.redacted_at IS NULL
                  )
              )
              {$textClause}
            ORDER BY procurement_id ASC, level_id ASC, sentence_ordinal ASC
            SQL, $bindings);

        $out = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $out[] = [
                'id' => self::reqString($attrs, 'id'),
                'epoch_month' => self::reqString($attrs, 'epoch_month'),
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'subject_id' => self::reqInt($attrs, 'subject_id'),
                'level_id' => self::reqInt($attrs, 'level_id'),
                'mode_id' => self::reqInt($attrs, 'mode_id'),
                'sentence_ordinal' => self::reqInt($attrs, 'sentence_ordinal'),
                'text' => self::reqString($attrs, 'text'),
                'fact_refs' => self::decodeStringList(self::reqString($attrs, 'fact_refs_json')),
                'issue_refs' => self::decodeStringList(self::reqString($attrs, 'issue_refs_json')),
            ];
        }

        return $out;
    }

    /**
     * Возвращает список активных не-отозванных синтезов закупки в `agelto_intel` (для `IntelFactProjector`).
     *
     * @return list<array{epoch_month: string, document_version_id: int, synthesis_id: string, lot_id: ?int}>
     */
    public function findActiveSynthesesForProcurement(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                epoch_month::text AS epoch_month,
                document_version_id,
                id::text AS synthesis_id,
                lot_id
            FROM intel_document_syntheses
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND is_active = true
              AND redacted_at IS NULL
              AND pii_state IN (1, 2)
              AND NOT EXISTS (
                  SELECT 1
                  FROM intel_archive_takedowns t
                  WHERE t.procurement_id = intel_document_syntheses.procurement_id
                    AND t.redacted_at IS NOT NULL
              )
            ORDER BY document_version_id ASC, published_at DESC NULLS LAST
            SQL, [$procurementId]);

        $out = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $out[] = [
                'epoch_month' => self::reqString($attrs, 'epoch_month'),
                'document_version_id' => self::reqInt($attrs, 'document_version_id'),
                'synthesis_id' => self::reqString($attrs, 'synthesis_id'),
                'lot_id' => self::nullableInt($attrs, 'lot_id'),
            ];
        }

        return $out;
    }

    private static function hydrateHitRow(mixed $row): IntelSearchHitRow
    {
        $attrs = self::rowArray($row);

        $termIdsDecoded = json_decode(self::reqString($attrs, 'effective_term_ids_json'), true, 512, JSON_THROW_ON_ERROR);
        $effectiveTermIds = [];
        if (is_array($termIdsDecoded)) {
            foreach ($termIdsDecoded as $item) {
                if (is_int($item)) {
                    $effectiveTermIds[] = $item;
                }
            }
        }

        $evidenceDecoded = json_decode(self::reqString($attrs, 'evidence_locator_json'), true, 512, JSON_THROW_ON_ERROR);
        $evidenceLocator = [];
        if (is_array($evidenceDecoded)) {
            foreach ($evidenceDecoded as $key => $val) {
                $evidenceLocator[(string) $key] = $val;
            }
        }

        $rawScore = $attrs['rank_score'] ?? 0.0;
        $rankScore = is_int($rawScore) || is_float($rawScore) || is_numeric($rawScore) ? (float) $rawScore : 0.0;

        return new IntelSearchHitRow(
            id: self::reqInt($attrs, 'id'),
            epochMonth: self::reqString($attrs, 'epoch_month'),
            sourceResultId: self::reqString($attrs, 'source_result_id'),
            factOrdinal: self::reqInt($attrs, 'fact_ordinal'),
            synthesisId: self::nullableString($attrs, 'synthesis_id'),
            sectionId: self::nullableString($attrs, 'section_id'),
            procurementId: self::reqInt($attrs, 'procurement_id'),
            lotId: self::nullableInt($attrs, 'lot_id'),
            documentVersionId: self::nullableInt($attrs, 'document_version_id'),
            regionId: self::reqInt($attrs, 'region_id'),
            sourceFamily: SourceFamilyCode::from(self::reqInt($attrs, 'source_family_id')),
            itemRef: self::reqString($attrs, 'item_ref'),
            parentItemRef: self::nullableString($attrs, 'parent_item_ref'),
            objectRef: self::nullableString($attrs, 'object_ref'),
            valueKind: ValueKindCode::from(self::reqInt($attrs, 'value_kind_id')),
            role: RoleCode::from(self::reqInt($attrs, 'role_id')),
            actor: ActorCode::from(self::reqInt($attrs, 'actor_id')),
            polarity: PolarityCode::from(self::reqInt($attrs, 'polarity_id')),
            provenanceTier: ProvenanceTierCode::from(self::reqInt($attrs, 'provenance_tier_id')),
            parameterCode: self::nullableString($attrs, 'parameter_code'),
            catTermId: self::nullableInt($attrs, 'cat_term_id'),
            effectiveTermIds: $effectiveTermIds,
            numMinSi: self::nullableString($attrs, 'num_min_si'),
            numMaxSi: self::nullableString($attrs, 'num_max_si'),
            unitId: self::reqInt($attrs, 'unit_id'),
            unitRaw: self::nullableString($attrs, 'unit_raw'),
            evidenceLocator: $evidenceLocator,
            piiState: PiiStateCode::from(self::reqInt($attrs, 'pii_state')),
            snapshotGeneration: self::reqInt($attrs, 'snapshot_generation'),
            sourceObservedAt: self::nullableString($attrs, 'source_observed_at'),
            searchText: self::reqString($attrs, 'search_text'),
            rankScore: round($rankScore, 6),
        );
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
        if (preg_match('/^\d{4}-\d{2}-01$/D', $epochMonth) !== 1) {
            throw new InvalidArgumentException("epoch_month must be YYYY-MM-01, got '{$epochMonth}'.");
        }
    }

    /**
     * @return list<string>
     */
    private static function decodeStringList(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return $out;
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
}
