<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий решений сверки и операторских overrides в `intel.intel_link_decisions` (05.3, S05, S11 §3).
 *
 * Все операции выполняются строго на `DB::connection('intel')` с соблюдением инварианта v1 `tenant_id IS NULL`.
 */
final readonly class LinkDecisionRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * Загружает все решения сверки для заданного `package_review_id`.
     *
     * @return list<LinkDecisionRecord>
     */
    public function findForReview(string $packageReviewId, ?LinkDecisionStatus $status = null): array
    {
        $bindings = [$packageReviewId];
        $statusClause = '';
        if ($status !== null) {
            $statusClause = 'AND status = ?';
            $bindings[] = $status->value;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT
                id,
                package_review_id,
                procurement_id,
                link_key,
                status,
                conflict_kind,
                relation_id,
                left_evidence_ref::text AS left_evidence_ref,
                right_evidence_ref::text AS right_evidence_ref,
                source_versions_hash,
                rule_version,
                operator_override_status,
                operator_override_by,
                operator_override_at::text AS operator_override_at,
                operator_override_versions_hash,
                override_is_stale,
                override_stale_reason,
                question_text,
                note,
                created_at::text AS created_at,
                updated_at::text AS updated_at
            FROM intel_link_decisions
            WHERE package_review_id = ?
              AND tenant_id IS NULL
              {$statusClause}
            ORDER BY link_key ASC, id ASC
            SQL, $bindings);

        $records = [];
        foreach ($rows as $row) {
            $records[] = self::hydrateRow($row);
        }

        return $records;
    }

    public function findByKey(string $packageReviewId, string $linkKey): ?LinkDecisionRecord
    {
        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id,
                package_review_id,
                procurement_id,
                link_key,
                status,
                conflict_kind,
                relation_id,
                left_evidence_ref::text AS left_evidence_ref,
                right_evidence_ref::text AS right_evidence_ref,
                source_versions_hash,
                rule_version,
                operator_override_status,
                operator_override_by,
                operator_override_at::text AS operator_override_at,
                operator_override_versions_hash,
                override_is_stale,
                override_stale_reason,
                question_text,
                note,
                created_at::text AS created_at,
                updated_at::text AS updated_at
            FROM intel_link_decisions
            WHERE package_review_id = ?
              AND link_key = ?
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$packageReviewId, $linkKey]);

        return $row === null ? null : self::hydrateRow($row);
    }

    /**
     * Возвращает актуальные операторские overrides закупки по `link_key` (сначала из активного обзора,
     * при отсутствии — последнее зафиксированное решение оператора).
     *
     * @return array<string, LinkDecisionRecord>
     */
    public function findOperatorOverridesForProcurement(int $procurementId, ?string $preferredReviewId = null): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $connection = DB::connection($this->connection);

        if ($preferredReviewId !== null) {
            $rows = $connection->select(<<<'SQL'
                SELECT
                    id,
                    package_review_id,
                    procurement_id,
                    link_key,
                    status,
                    conflict_kind,
                    relation_id,
                    left_evidence_ref::text AS left_evidence_ref,
                    right_evidence_ref::text AS right_evidence_ref,
                    source_versions_hash,
                    rule_version,
                    operator_override_status,
                    operator_override_by,
                    operator_override_at::text AS operator_override_at,
                    operator_override_versions_hash,
                    override_is_stale,
                    override_stale_reason,
                    question_text,
                    note,
                    created_at::text AS created_at,
                    updated_at::text AS updated_at
                FROM intel_link_decisions
                WHERE package_review_id = ?
                  AND procurement_id = ?
                  AND tenant_id IS NULL
                  AND operator_override_by IS NOT NULL
                  AND operator_override_status IS NOT NULL
                ORDER BY link_key ASC
                SQL, [$preferredReviewId, $procurementId]);
        } else {
            $rows = $connection->select(<<<'SQL'
                SELECT DISTINCT ON (d.link_key)
                    d.id,
                    d.package_review_id,
                    d.procurement_id,
                    d.link_key,
                    d.status,
                    d.conflict_kind,
                    d.relation_id,
                    d.left_evidence_ref::text AS left_evidence_ref,
                    d.right_evidence_ref::text AS right_evidence_ref,
                    d.source_versions_hash,
                    d.rule_version,
                    d.operator_override_status,
                    d.operator_override_by,
                    d.operator_override_at::text AS operator_override_at,
                    d.operator_override_versions_hash,
                    d.override_is_stale,
                    d.override_stale_reason,
                    d.question_text,
                    d.note,
                    d.created_at::text AS created_at,
                    d.updated_at::text AS updated_at
                FROM intel_link_decisions d
                JOIN intel_package_reviews r ON r.id = d.package_review_id
                WHERE d.procurement_id = ?
                  AND d.tenant_id IS NULL
                  AND r.tenant_id IS NULL
                  AND d.operator_override_by IS NOT NULL
                  AND d.operator_override_status IS NOT NULL
                ORDER BY d.link_key ASC, r.is_active DESC, d.operator_override_at DESC NULLS LAST, d.updated_at DESC
                SQL, [$procurementId]);
        }

        $overrides = [];
        foreach ($rows as $row) {
            $record = self::hydrateRow($row);
            $overrides[$record->linkKey] = $record;
        }

        return $overrides;
    }

    /**
     * Применяет операторский override к решению в `intel_link_decisions`, фиксируя привязку к
     * `source_versions_hash` и синхронизируя счётчик `conflicts_count` родительского `intel_package_reviews`.
     */
    public function applyOperatorOverride(
        string $packageReviewId,
        string $linkKey,
        LinkDecisionStatus $overrideStatus,
        int $operatorUserId,
        string $note,
    ): LinkDecisionRecord {
        if ($operatorUserId <= 0) {
            throw new InvalidArgumentException('operatorUserId must be positive.');
        }
        $cleanNote = trim($note);
        if ($cleanNote === '') {
            throw new InvalidArgumentException('Operator override requires a non-empty rationale note.');
        }

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $packageReviewId,
            $linkKey,
            $overrideStatus,
            $operatorUserId,
            $cleanNote,
        ): LinkDecisionRecord {
            $existing = $connection->selectOne(<<<'SQL'
                SELECT id, source_versions_hash
                FROM intel_link_decisions
                WHERE package_review_id = ?
                  AND link_key = ?
                  AND tenant_id IS NULL
                FOR UPDATE
                SQL, [$packageReviewId, $linkKey]);

            if ($existing === null) {
                throw new RuntimeException("Link decision '{$linkKey}' not found for review '{$packageReviewId}'.");
            }

            $attrs = self::rowArray($existing);
            $decisionId = self::reqString($attrs, 'id');
            $versionsHash = strtolower(trim(self::reqString($attrs, 'source_versions_hash')));

            $updatedRow = $connection->selectOne(<<<'SQL'
                UPDATE intel_link_decisions
                SET status = ?,
                    operator_override_status = ?,
                    operator_override_by = ?,
                    operator_override_at = clock_timestamp(),
                    operator_override_versions_hash = ?,
                    override_is_stale = false,
                    override_stale_reason = NULL,
                    note = ?,
                    updated_at = clock_timestamp()
                WHERE id = ?
                  AND tenant_id IS NULL
                RETURNING
                    id,
                    package_review_id,
                    procurement_id,
                    link_key,
                    status,
                    conflict_kind,
                    relation_id,
                    left_evidence_ref::text AS left_evidence_ref,
                    right_evidence_ref::text AS right_evidence_ref,
                    source_versions_hash,
                    rule_version,
                    operator_override_status,
                    operator_override_by,
                    operator_override_at::text AS operator_override_at,
                    operator_override_versions_hash,
                    override_is_stale,
                    override_stale_reason,
                    question_text,
                    note,
                    created_at::text AS created_at,
                    updated_at::text AS updated_at
                SQL, [
                $overrideStatus->value,
                $overrideStatus->value,
                $operatorUserId,
                $versionsHash,
                $cleanNote,
                $decisionId,
            ]);

            if ($updatedRow === null) {
                throw new RuntimeException("Failed to apply operator override for link decision '{$linkKey}'.");
            }

            $connection->update(<<<'SQL'
                UPDATE intel_package_reviews
                SET conflicts_count = (
                    SELECT COUNT(*)
                    FROM intel_link_decisions
                    WHERE package_review_id = ?
                      AND tenant_id IS NULL
                      AND status = 'conflict'
                )
                WHERE id = ?
                  AND tenant_id IS NULL
                SQL, [$packageReviewId, $packageReviewId]);

            return self::hydrateRow($updatedRow);
        });
    }

    /**
     * Вставляет список решений сверки внутри уже открытой транзакции сохранения `PackageReview`.
     *
     * @param  list<LinkDecisionInput>  $decisions
     * @return list<LinkDecisionRecord>
     */
    public function insertForReviewLocked(
        ConnectionInterface $connection,
        string $packageReviewId,
        int $procurementId,
        array $decisions,
    ): array {
        if ($decisions === []) {
            return [];
        }

        $saved = [];
        foreach ($decisions as $decision) {
            $id = (string) Str::uuid7();
            $leftJson = json_encode($decision->leftEvidenceRef, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rightJson = $decision->rightEvidenceRef === null
                ? null
                : json_encode($decision->rightEvidenceRef, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $row = $connection->selectOne(<<<'SQL'
                INSERT INTO intel_link_decisions (
                    id,
                    package_review_id,
                    procurement_id,
                    tenant_id,
                    link_key,
                    status,
                    conflict_kind,
                    relation_id,
                    left_evidence_ref,
                    right_evidence_ref,
                    source_versions_hash,
                    rule_version,
                    operator_override_status,
                    operator_override_by,
                    operator_override_at,
                    operator_override_versions_hash,
                    override_is_stale,
                    override_stale_reason,
                    question_text,
                    note,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, NULL, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?::timestamptz, ?, ?, ?, ?, ?, clock_timestamp(), clock_timestamp()
                )
                RETURNING
                    id,
                    package_review_id,
                    procurement_id,
                    link_key,
                    status,
                    conflict_kind,
                    relation_id,
                    left_evidence_ref::text AS left_evidence_ref,
                    right_evidence_ref::text AS right_evidence_ref,
                    source_versions_hash,
                    rule_version,
                    operator_override_status,
                    operator_override_by,
                    operator_override_at::text AS operator_override_at,
                    operator_override_versions_hash,
                    override_is_stale,
                    override_stale_reason,
                    question_text,
                    note,
                    created_at::text AS created_at,
                    updated_at::text AS updated_at
                SQL, [
                $id,
                $packageReviewId,
                $procurementId,
                $decision->linkKey,
                $decision->status->value,
                $decision->conflictKind,
                $decision->relation->value,
                $leftJson,
                $rightJson,
                $decision->sourceVersionsHash,
                $decision->ruleVersion,
                $decision->operatorOverrideStatus?->value,
                $decision->operatorOverrideBy,
                $decision->operatorOverrideAt,
                $decision->operatorOverrideVersionsHash,
                $decision->overrideIsStale,
                $decision->overrideStaleReason,
                $decision->questionText,
                $decision->note,
            ]);

            if ($row === null) {
                throw new RuntimeException("Failed to insert intel_link_decisions row for key '{$decision->linkKey}'.");
            }

            $saved[] = self::hydrateRow($row);
        }

        return $saved;
    }

    private static function hydrateRow(mixed $row): LinkDecisionRecord
    {
        $attrs = self::rowArray($row);
        $leftDecoded = json_decode(self::reqString($attrs, 'left_evidence_ref'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $leftEvidence */
        $leftEvidence = is_array($leftDecoded) ? $leftDecoded : [];

        $rightRaw = self::nullableString($attrs, 'right_evidence_ref');
        $rightEvidence = null;
        if ($rightRaw !== null) {
            $rightDecoded = json_decode($rightRaw, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($rightDecoded)) {
                /** @var array<string, mixed> $rightEvidence */
                $rightEvidence = $rightDecoded;
            }
        }

        $overrideStatusRaw = self::nullableString($attrs, 'operator_override_status');
        $overrideVersionsHash = self::nullableString($attrs, 'operator_override_versions_hash');

        return new LinkDecisionRecord(
            id: self::reqString($attrs, 'id'),
            packageReviewId: self::reqString($attrs, 'package_review_id'),
            procurementId: self::reqInt($attrs, 'procurement_id'),
            linkKey: self::reqString($attrs, 'link_key'),
            status: LinkDecisionStatus::from(self::reqString($attrs, 'status')),
            conflictKind: self::nullableString($attrs, 'conflict_kind'),
            relation: LinkRelationCode::from(self::reqInt($attrs, 'relation_id')),
            leftEvidenceRef: $leftEvidence,
            rightEvidenceRef: $rightEvidence,
            sourceVersionsHash: strtolower(trim(self::reqString($attrs, 'source_versions_hash'))),
            ruleVersion: self::reqString($attrs, 'rule_version'),
            operatorOverrideStatus: $overrideStatusRaw !== null ? LinkDecisionStatus::from($overrideStatusRaw) : null,
            operatorOverrideBy: self::nullableInt($attrs, 'operator_override_by'),
            operatorOverrideAt: self::nullableString($attrs, 'operator_override_at'),
            operatorOverrideVersionsHash: $overrideVersionsHash !== null ? strtolower(trim($overrideVersionsHash)) : null,
            overrideIsStale: self::reqBool($attrs, 'override_is_stale'),
            overrideStaleReason: self::nullableString($attrs, 'override_stale_reason'),
            questionText: self::nullableString($attrs, 'question_text'),
            note: self::nullableString($attrs, 'note'),
            createdAt: self::reqString($attrs, 'created_at'),
            updatedAt: self::reqString($attrs, 'updated_at'),
        );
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

    /** @param array<string, mixed> $attrs */
    private static function reqBool(array $attrs, string $key): bool
    {
        $val = $attrs[$key] ?? null;
        if (is_bool($val)) {
            return $val;
        }
        if ($val === 't' || $val === 'true' || $val === 1 || $val === '1') {
            return true;
        }
        if ($val === 'f' || $val === 'false' || $val === 0 || $val === '0') {
            return false;
        }

        throw new RuntimeException("Expected boolean column '{$key}'.");
    }
}
