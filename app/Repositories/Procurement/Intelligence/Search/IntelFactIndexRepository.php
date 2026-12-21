<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SQL-репозиторий идемпотентной записи в витрину `intel_searchable_facts` и таблицу
 * проверенных фраз обзора `intel_review_sentences` внешней БД `agelto_intel` (04.2, S04, S11).
 *
 * Гарантии:
 * - только `DB::connection('intel')`, `tenant_id = NULL`;
 * - жёсткая проверка `pii_state IN (1, 2)` до записи (дублирует DB `CHECK`);
 * - идемпотентный UPSERT под транзакционной advisory-блокировкой без дублей при повторах/гонках.
 */
final readonly class IntelFactIndexRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно записывает или обновляет факты одного `source_result_id` в `intel_searchable_facts`
     * по `UNIQUE (epoch_month, source_result_id, fact_ordinal)`.
     *
     * @param  list<IntelFactInput>  $facts
     * @return int число записанных/обновлённых фактов
     */
    public function upsertFacts(
        string $epochMonth,
        string $sourceResultId,
        array $facts,
        bool $pruneStaleOrdinals = true,
    ): int {
        self::assertValidEpochMonth($epochMonth);
        $normalizedSourceId = trim($sourceResultId);
        if ($normalizedSourceId === '') {
            throw new InvalidArgumentException('source_result_id must be non-empty.');
        }

        $deduped = [];
        foreach ($facts as $fact) {
            if (! $fact->piiState->isPublishable()) {
                throw new InvalidArgumentException('152-FZ guard: intel_searchable_facts requires pii_state IN (1, 2).');
            }
            if ($fact->factOrdinal <= 0) {
                throw new InvalidArgumentException('fact_ordinal must be positive.');
            }
            if (trim($fact->searchText) === '') {
                throw new InvalidArgumentException('search_text must be non-empty.');
            }
            $deduped[$fact->factOrdinal] = $fact;
        }
        ksort($deduped, SORT_NUMERIC);

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $normalizedSourceId,
            $deduped,
            $pruneStaleOrdinals,
        ): int {
            $procurementIds = [];
            $documentVersionIds = [];
            foreach ($deduped as $fact) {
                if ($fact->procurementId !== null && $fact->procurementId > 0) {
                    $procurementIds[$fact->procurementId] = true;
                }
                if ($fact->documentVersionId !== null && $fact->documentVersionId > 0) {
                    $documentVersionIds[$fact->documentVersionId] = true;
                }
            }
            $sortedProcIds = array_keys($procurementIds);
            sort($sortedProcIds, SORT_NUMERIC);
            $sortedDocVersionIds = array_keys($documentVersionIds);
            sort($sortedDocVersionIds, SORT_NUMERIC);

            // Сериализуем запись с эксклюзивной блокировкой 152-ФЗ отзыва по закупке.
            foreach ($sortedProcIds as $procId) {
                $connection->selectOne(
                    'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                    [IntelTakedownRepository::LOCK_KEY_PREFIX.$procId],
                );
            }

            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('intel-facts:%s:%s', $epochMonth, $normalizedSourceId)],
            );

            $blockedProcIds = self::loadBlockedProcurementIds($connection, $sortedProcIds);
            $blockedVersionIds = self::loadRedactedDocumentVersionIds($connection, $sortedDocVersionIds);

            $allowedFacts = [];
            foreach ($deduped as $ordinalKey => $fact) {
                if ($fact->procurementId !== null && isset($blockedProcIds[$fact->procurementId])) {
                    continue;
                }
                if ($fact->documentVersionId !== null && isset($blockedVersionIds[$fact->documentVersionId])) {
                    continue;
                }
                $allowedFacts[$ordinalKey] = $fact;
            }

            if ($deduped !== [] && $allowedFacts === []) {
                return 0;
            }

            $ordinals = [];
            foreach ($allowedFacts as $fact) {
                $effectiveTermIds = self::normalizePositiveInts($fact->effectiveTermIds);
                $regimeFlagsJson = json_encode(
                    $fact->regimeFlags === [] ? (object) [] : $fact->regimeFlags,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                $evidenceJson = json_encode(
                    $fact->evidenceLocator === [] ? (object) [] : $fact->evidenceLocator,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );

                $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_searchable_facts (
                        epoch_month,
                        source_result_id,
                        fact_ordinal,
                        synthesis_id,
                        section_id,
                        subject_kind_id,
                        subject_id,
                        procurement_id,
                        lot_id,
                        tenant_id,
                        document_version_id,
                        region_id,
                        source_family_id,
                        item_ref,
                        parent_item_ref,
                        object_ref,
                        value_kind_id,
                        role_id,
                        actor_id,
                        polarity_id,
                        provenance_tier_id,
                        null_reason_id,
                        parameter_code,
                        cat_term_id,
                        effective_term_ids,
                        num_min_si,
                        num_max_si,
                        min_inclusive,
                        max_inclusive,
                        unit_id,
                        unit_raw,
                        regime_flags,
                        evidence_locator,
                        pii_state,
                        redactor_version,
                        redacted_at,
                        snapshot_generation,
                        source_observed_at,
                        search_text
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL,
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?::integer[], ?::numeric(20,6), ?::numeric(20,6), ?, ?, ?,
                        ?, ?::jsonb, ?::jsonb, ?, ?, NULL, ?, ?, ?
                    )
                    ON CONFLICT (epoch_month, source_result_id, fact_ordinal)
                    DO UPDATE SET
                        synthesis_id = EXCLUDED.synthesis_id,
                        section_id = EXCLUDED.section_id,
                        subject_kind_id = EXCLUDED.subject_kind_id,
                        subject_id = EXCLUDED.subject_id,
                        procurement_id = EXCLUDED.procurement_id,
                        lot_id = EXCLUDED.lot_id,
                        document_version_id = EXCLUDED.document_version_id,
                        region_id = EXCLUDED.region_id,
                        source_family_id = EXCLUDED.source_family_id,
                        item_ref = EXCLUDED.item_ref,
                        parent_item_ref = EXCLUDED.parent_item_ref,
                        object_ref = EXCLUDED.object_ref,
                        value_kind_id = EXCLUDED.value_kind_id,
                        role_id = EXCLUDED.role_id,
                        actor_id = EXCLUDED.actor_id,
                        polarity_id = EXCLUDED.polarity_id,
                        provenance_tier_id = EXCLUDED.provenance_tier_id,
                        null_reason_id = EXCLUDED.null_reason_id,
                        parameter_code = EXCLUDED.parameter_code,
                        cat_term_id = EXCLUDED.cat_term_id,
                        effective_term_ids = EXCLUDED.effective_term_ids,
                        num_min_si = EXCLUDED.num_min_si,
                        num_max_si = EXCLUDED.num_max_si,
                        min_inclusive = EXCLUDED.min_inclusive,
                        max_inclusive = EXCLUDED.max_inclusive,
                        unit_id = EXCLUDED.unit_id,
                        unit_raw = EXCLUDED.unit_raw,
                        regime_flags = EXCLUDED.regime_flags,
                        evidence_locator = EXCLUDED.evidence_locator,
                        pii_state = EXCLUDED.pii_state,
                        redactor_version = EXCLUDED.redactor_version,
                        snapshot_generation = EXCLUDED.snapshot_generation,
                        source_observed_at = EXCLUDED.source_observed_at,
                        search_text = EXCLUDED.search_text
                    WHERE intel_searchable_facts.tenant_id IS NULL
                      AND intel_searchable_facts.redacted_at IS NULL
                    SQL, [
                    $epochMonth,
                    $normalizedSourceId,
                    $fact->factOrdinal,
                    $fact->synthesisId,
                    $fact->sectionId,
                    $fact->subjectKind->value,
                    $fact->subjectId,
                    $fact->procurementId,
                    $fact->lotId,
                    $fact->documentVersionId,
                    $fact->regionId,
                    $fact->sourceFamily->value,
                    $fact->itemRef,
                    $fact->parentItemRef,
                    $fact->objectRef,
                    $fact->valueKind->value,
                    $fact->role->value,
                    $fact->actor->value,
                    $fact->polarity->value,
                    $fact->provenanceTier->value,
                    $fact->nullReasonId,
                    $fact->parameterCode,
                    $fact->catTermId,
                    self::encodePgIntArray($effectiveTermIds),
                    $fact->numMinSi,
                    $fact->numMaxSi,
                    $fact->minInclusive,
                    $fact->maxInclusive,
                    $fact->unitId,
                    $fact->unitRaw,
                    $regimeFlagsJson,
                    $evidenceJson,
                    $fact->piiState->value,
                    $fact->redactorVersion,
                    $fact->snapshotGeneration,
                    $fact->sourceObservedAt,
                    $fact->searchText,
                ]);

                $ordinals[] = $fact->factOrdinal;
            }

            if ($pruneStaleOrdinals) {
                if ($ordinals === []) {
                    $connection->delete(<<<'SQL'
                        DELETE FROM intel_searchable_facts
                        WHERE epoch_month = ?
                          AND source_result_id = ?
                          AND tenant_id IS NULL
                        SQL, [$epochMonth, $normalizedSourceId]);
                } else {
                    $connection->delete(<<<'SQL'
                        DELETE FROM intel_searchable_facts
                        WHERE epoch_month = ?
                          AND source_result_id = ?
                          AND tenant_id IS NULL
                          AND NOT (fact_ordinal = ANY(?::integer[]))
                        SQL, [$epochMonth, $normalizedSourceId, self::encodePgIntArray($ordinals)]);
                }
            }

            return count($ordinals);
        });
    }

    /**
     * Идемпотентно записывает проверенные фразы обзора в `intel_review_sentences` по
     * `UNIQUE (epoch_month, level_id, subject_id, sentence_ordinal)`.
     *
     * @param  list<IntelReviewSentenceInput>  $sentences
     * @return int число записанных/обновлённых фраз
     */
    public function upsertReviewSentences(
        string $epochMonth,
        int $levelId,
        int $subjectId,
        array $sentences,
        bool $pruneStaleOrdinals = true,
    ): int {
        self::assertValidEpochMonth($epochMonth);
        if (! in_array($levelId, [1, 2], true) || $subjectId <= 0) {
            throw new InvalidArgumentException('level_id must be 1 or 2 and subject_id must be positive.');
        }

        $deduped = [];
        foreach ($sentences as $sentence) {
            if (! $sentence->piiState->isPublishable()) {
                throw new InvalidArgumentException('152-FZ guard: intel_review_sentences requires pii_state IN (1, 2).');
            }
            if ($sentence->sentenceOrdinal <= 0 || trim($sentence->text) === '') {
                throw new InvalidArgumentException('sentence_ordinal must be positive and text must be non-empty.');
            }
            $deduped[$sentence->sentenceOrdinal] = $sentence;
        }
        ksort($deduped, SORT_NUMERIC);

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $levelId,
            $subjectId,
            $deduped,
            $pruneStaleOrdinals,
        ): int {
            $procurementIds = [];
            foreach ($deduped as $sentence) {
                if ($sentence->procurementId > 0) {
                    $procurementIds[$sentence->procurementId] = true;
                }
            }
            $sortedProcIds = array_keys($procurementIds);
            sort($sortedProcIds, SORT_NUMERIC);

            foreach ($sortedProcIds as $procId) {
                $connection->selectOne(
                    'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                    [IntelTakedownRepository::LOCK_KEY_PREFIX.$procId],
                );
            }

            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('intel-review-sentences:%s:%d:%d', $epochMonth, $levelId, $subjectId)],
            );

            $blockedProcIds = self::loadBlockedProcurementIds($connection, $sortedProcIds);
            $blockedVersionIds = $levelId === 1
                ? self::loadRedactedDocumentVersionIds($connection, [$subjectId])
                : [];

            $allowedSentences = [];
            foreach ($deduped as $ordinalKey => $sentence) {
                if (isset($blockedProcIds[$sentence->procurementId])) {
                    continue;
                }
                if ($levelId === 1 && isset($blockedVersionIds[$subjectId])) {
                    continue;
                }
                $allowedSentences[$ordinalKey] = $sentence;
            }

            if ($deduped !== [] && $allowedSentences === []) {
                return 0;
            }

            $ordinals = [];
            foreach ($allowedSentences as $sentence) {
                $sentenceId = $sentence->id ?? (string) Str::uuid7();
                $factRefsJson = json_encode($sentence->factRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $issueRefsJson = json_encode($sentence->issueRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_review_sentences (
                        epoch_month,
                        id,
                        synthesis_id,
                        package_review_id,
                        procurement_id,
                        subject_id,
                        tenant_id,
                        level_id,
                        mode_id,
                        sentence_ordinal,
                        text,
                        fact_refs,
                        issue_refs,
                        pii_state,
                        redacted_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, NULL
                    )
                    ON CONFLICT (epoch_month, level_id, subject_id, sentence_ordinal)
                    DO UPDATE SET
                        synthesis_id = EXCLUDED.synthesis_id,
                        package_review_id = EXCLUDED.package_review_id,
                        procurement_id = EXCLUDED.procurement_id,
                        mode_id = EXCLUDED.mode_id,
                        text = EXCLUDED.text,
                        fact_refs = EXCLUDED.fact_refs,
                        issue_refs = EXCLUDED.issue_refs,
                        pii_state = EXCLUDED.pii_state
                    WHERE intel_review_sentences.tenant_id IS NULL
                      AND intel_review_sentences.redacted_at IS NULL
                    SQL, [
                    $epochMonth,
                    $sentenceId,
                    $sentence->synthesisId,
                    $sentence->packageReviewId,
                    $sentence->procurementId,
                    $subjectId,
                    $levelId,
                    $sentence->modeId,
                    $sentence->sentenceOrdinal,
                    mb_substr(trim($sentence->text), 0, 400, 'UTF-8'),
                    $factRefsJson,
                    $issueRefsJson,
                    $sentence->piiState->value,
                ]);

                $ordinals[] = $sentence->sentenceOrdinal;
            }

            if ($pruneStaleOrdinals) {
                if ($ordinals === []) {
                    $connection->delete(<<<'SQL'
                        DELETE FROM intel_review_sentences
                        WHERE epoch_month = ?
                          AND level_id = ?
                          AND subject_id = ?
                          AND tenant_id IS NULL
                        SQL, [$epochMonth, $levelId, $subjectId]);
                } else {
                    $connection->delete(<<<'SQL'
                        DELETE FROM intel_review_sentences
                        WHERE epoch_month = ?
                          AND level_id = ?
                          AND subject_id = ?
                          AND tenant_id IS NULL
                          AND NOT (sentence_ordinal = ANY(?::smallint[]))
                        SQL, [$epochMonth, $levelId, $subjectId, self::encodePgIntArray($ordinals)]);
                }
            }

            return count($ordinals);
        });
    }

    public function deleteFactsBySourceResult(string $epochMonth, string $sourceResultId): int
    {
        self::assertValidEpochMonth($epochMonth);

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_searchable_facts
            WHERE epoch_month = ?
              AND source_result_id = ?
              AND tenant_id IS NULL
            SQL, [$epochMonth, trim($sourceResultId)]);
    }

    /**
     * Удаляет все факты витрины для устаревшей/удалённой версии документа (`current_version_id`,
     * `superseded_at`, `removed_at`).
     */
    public function deleteFactsByDocumentVersion(int $procurementId, int $documentVersionId): int
    {
        if ($procurementId <= 0 || $documentVersionId <= 0) {
            return 0;
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_searchable_facts
            WHERE procurement_id = ?
              AND document_version_id = ?
              AND tenant_id IS NULL
            SQL, [$procurementId, $documentVersionId]);
    }

    /**
     * Удаляет фразы обзора уровня документа (`level_id = 1`) для устаревшей/удалённой версии документа.
     */
    public function deleteReviewSentencesByDocumentVersion(int $procurementId, int $documentVersionId): int
    {
        if ($procurementId <= 0 || $documentVersionId <= 0) {
            return 0;
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_review_sentences
            WHERE procurement_id = ?
              AND level_id = 1
              AND subject_id = ?
              AND tenant_id IS NULL
            SQL, [$procurementId, $documentVersionId]);
    }

    /**
     * Удаляет устаревшие `source_result_id` с заданным префиксом (`card_item:`, `estimate:`, `synthesis:`)
     * для закупки, не входящие в актуальный список `$keepSourceResultIds`.
     *
     * @param  list<string>  $keepSourceResultIds
     */
    public function pruneSourceResultsForProcurement(
        int $procurementId,
        string $sourceResultPrefix,
        array $keepSourceResultIds,
    ): int {
        if ($procurementId <= 0 || trim($sourceResultPrefix) === '') {
            return 0;
        }

        $escapedPrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $sourceResultPrefix);
        $likePattern = $escapedPrefix.'%';

        $cleanKeep = array_values(array_unique(array_filter(
            array_map(static fn (string $v): string => trim($v), $keepSourceResultIds),
            static fn (string $v): bool => $v !== '',
        )));

        if ($cleanKeep === []) {
            return DB::connection($this->connection)->delete(<<<'SQL'
                DELETE FROM intel_searchable_facts
                WHERE procurement_id = ?
                  AND tenant_id IS NULL
                  AND source_result_id LIKE ? ESCAPE '\'
                SQL, [$procurementId, $likePattern]);
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_searchable_facts
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND source_result_id LIKE ? ESCAPE '\'
              AND NOT (source_result_id = ANY(?::text[]))
            SQL, [$procurementId, $likePattern, self::encodePgTextArray($cleanKeep)]);
    }

    /**
     * Удаляет устаревшие фразы обзора уровня документа (`level_id = 1`) для закупки,
     * чьи `subject_id` (`document_version_id`) больше не входят в актуальный список.
     *
     * @param  list<int>  $keepDocumentVersionIds
     */
    public function pruneDocumentReviewSentencesForProcurement(
        int $procurementId,
        array $keepDocumentVersionIds,
    ): int {
        if ($procurementId <= 0) {
            return 0;
        }

        $cleanKeep = self::normalizePositiveInts($keepDocumentVersionIds);

        if ($cleanKeep === []) {
            return DB::connection($this->connection)->delete(<<<'SQL'
                DELETE FROM intel_review_sentences
                WHERE procurement_id = ?
                  AND level_id = 1
                  AND tenant_id IS NULL
                SQL, [$procurementId]);
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_review_sentences
            WHERE procurement_id = ?
              AND level_id = 1
              AND tenant_id IS NULL
              AND NOT (subject_id = ANY(?::bigint[]))
            SQL, [$procurementId, self::encodePgIntArray($cleanKeep)]);
    }

    public function countFactsForSourceResult(string $epochMonth, string $sourceResultId): int
    {
        self::assertValidEpochMonth($epochMonth);

        $value = DB::connection($this->connection)->scalar(<<<'SQL'
            SELECT COUNT(*)
            FROM intel_searchable_facts
            WHERE epoch_month = ?
              AND source_result_id = ?
              AND tenant_id IS NULL
            SQL, [$epochMonth, trim($sourceResultId)]);

        return is_numeric($value) ? (int) $value : 0;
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
     * @param  list<int>  $procurementIds
     * @return array<int, true>
     */
    private static function loadBlockedProcurementIds(ConnectionInterface $connection, array $procurementIds): array
    {
        if ($procurementIds === []) {
            return [];
        }

        $rows = $connection->select(<<<'SQL'
            SELECT procurement_id
            FROM intel_archive_takedowns
            WHERE procurement_id = ANY(?::bigint[])
              AND redacted_at IS NOT NULL
            SQL, [self::encodePgIntArray($procurementIds)]);

        $blocked = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $val = get_object_vars($row)['procurement_id'] ?? null;
                if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                    $blocked[(int) $val] = true;
                }
            }
        }

        return $blocked;
    }

    /**
     * @param  list<int>  $documentVersionIds
     * @return array<int, true>
     */
    private static function loadRedactedDocumentVersionIds(ConnectionInterface $connection, array $documentVersionIds): array
    {
        if ($documentVersionIds === []) {
            return [];
        }

        $rows = $connection->select(<<<'SQL'
            SELECT DISTINCT document_version_id
            FROM intel_document_syntheses
            WHERE document_version_id = ANY(?::bigint[])
              AND tenant_id IS NULL
              AND (redacted_at IS NOT NULL OR state = ?)
            SQL, [self::encodePgIntArray($documentVersionIds), SynthesisStateCode::Redacted->value]);

        $blocked = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $val = get_object_vars($row)['document_version_id'] ?? null;
                if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                    $blocked[(int) $val] = true;
                }
            }
        }

        return $blocked;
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
}
