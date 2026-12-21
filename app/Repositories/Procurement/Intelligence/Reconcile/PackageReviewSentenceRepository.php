<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий проверенных фраз обзора уровня пакета Г2 (`level_id = 2`)
 * в партиционированной таблице `intel.intel_review_sentences` (05.3, S04, S11 §3 табл. 6).
 *
 * Гарантии:
 * - строго `DB::connection('intel')`, `tenant_id IS NULL`, `level_id = 2`;
 * - жёсткий 152-ФЗ guard: сериализуется с `IntelTakedownRepository` (`intel-takedown:proc:<id>`),
 *   блокирует запись для отозванной закупки (`intel_archive_takedowns`) и отбрасывает фразы,
 *   ссылающиеся на отозванные версии документов (`intel_document_syntheses.redacted_at IS NOT NULL / state = 4`);
 * - соблюдает `CHECK (pii_state IN (1, 2))` и ограничение длины текста <= 400 символов.
 */
final readonly class PackageReviewSentenceRepository
{
    public const int LEVEL_PACKAGE = 2;

    public function __construct(
        private IntelPartitionManager $partitionManager = new IntelPartitionManager,
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно заменяет package-level предложения (`level_id = 2`) для заданного субъекта и `package_review_id`.
     *
     * @param  list<PackageReviewSentenceInput>  $sentences
     * @return int число записанных предложений
     */
    public function replaceForPackageReview(
        string $epochMonth,
        int $procurementId,
        int $subjectId,
        string $packageReviewId,
        array $sentences,
    ): int {
        self::assertValidEpochMonth($epochMonth);
        if ($procurementId <= 0 || $subjectId <= 0) {
            throw new InvalidArgumentException('procurementId and subjectId must be positive.');
        }

        // Гарантируем наличие помесячной партиции до открытия транзакции записи.
        $this->partitionManager->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

        $deduped = [];
        $allReferencedVersionIds = [];
        foreach ($sentences as $sentence) {
            if (! $sentence->piiState->isPublishable()) {
                throw new InvalidArgumentException('152-FZ guard: intel_review_sentences requires pii_state IN (1, 2).');
            }
            $deduped[$sentence->sentenceOrdinal] = $sentence;
            foreach ($sentence->referencedDocumentVersionIds as $verId) {
                if ($verId > 0) {
                    $allReferencedVersionIds[$verId] = true;
                }
            }
        }
        ksort($deduped, SORT_NUMERIC);
        $sortedVersionIds = array_keys($allReferencedVersionIds);
        sort($sortedVersionIds, SORT_NUMERIC);

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $epochMonth,
            $procurementId,
            $subjectId,
            $packageReviewId,
            $deduped,
            $sortedVersionIds,
        ): int {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                [IntelTakedownRepository::LOCK_KEY_PREFIX.$procurementId],
            );

            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('intel-review-sentences:%s:%d:%d', $epochMonth, self::LEVEL_PACKAGE, $subjectId)],
            );

            if ($this->isProcurementTakedownActiveLocked($connection, $procurementId)) {
                $connection->delete(<<<'SQL'
                    DELETE FROM intel_review_sentences
                    WHERE procurement_id = ?
                      AND level_id = ?
                      AND tenant_id IS NULL
                    SQL, [$procurementId, self::LEVEL_PACKAGE]);

                return 0;
            }

            $redactedVersions = $this->loadRedactedVersionIdsLocked($connection, $sortedVersionIds);

            $allowed = [];
            foreach ($deduped as $sentence) {
                $blockedByVersion = false;
                foreach ($sentence->referencedDocumentVersionIds as $verId) {
                    if (isset($redactedVersions[$verId])) {
                        $blockedByVersion = true;
                        break;
                    }
                }
                if (! $blockedByVersion) {
                    $allowed[] = $sentence;
                }
            }

            if ($allowed === []) {
                $connection->delete(<<<'SQL'
                    DELETE FROM intel_review_sentences
                    WHERE epoch_month = ?
                      AND level_id = ?
                      AND subject_id = ?
                      AND tenant_id IS NULL
                    SQL, [$epochMonth, self::LEVEL_PACKAGE, $subjectId]);

                return 0;
            }

            $writtenOrdinals = [];
            $ordinal = 0;
            foreach ($allowed as $sentence) {
                $ordinal++;
                $factRefsJson = json_encode($sentence->factRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $issueRefsJson = json_encode($sentence->issueRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $text = mb_substr(trim($sentence->text), 0, 400, 'UTF-8');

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
                        ?, ?, NULL, ?, ?, ?, NULL, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, NULL
                    )
                    ON CONFLICT (epoch_month, level_id, subject_id, sentence_ordinal)
                    DO UPDATE SET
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
                    (string) Str::uuid7(),
                    $packageReviewId,
                    $procurementId,
                    $subjectId,
                    self::LEVEL_PACKAGE,
                    $sentence->modeId,
                    $ordinal,
                    $text,
                    $factRefsJson,
                    $issueRefsJson,
                    $sentence->piiState->value,
                ]);

                $writtenOrdinals[] = $ordinal;
            }

            $connection->delete(<<<'SQL'
                DELETE FROM intel_review_sentences
                WHERE epoch_month = ?
                  AND level_id = ?
                  AND subject_id = ?
                  AND tenant_id IS NULL
                  AND NOT (sentence_ordinal = ANY(?::smallint[]))
                SQL, [$epochMonth, self::LEVEL_PACKAGE, $subjectId, '{'.implode(',', $writtenOrdinals).'}']);

            return count($writtenOrdinals);
        });
    }

    /**
     * Удаляет все `level_id = 2` фразы пакета для закупки/субъекта (например, при 152-ФЗ takedown).
     */
    public function deleteForProcurement(int $procurementId, ?int $subjectId = null): int
    {
        if ($procurementId <= 0) {
            return 0;
        }

        if ($subjectId !== null) {
            return DB::connection($this->connection)->delete(<<<'SQL'
                DELETE FROM intel_review_sentences
                WHERE procurement_id = ?
                  AND subject_id = ?
                  AND level_id = ?
                  AND tenant_id IS NULL
                SQL, [$procurementId, $subjectId, self::LEVEL_PACKAGE]);
        }

        return DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_review_sentences
            WHERE procurement_id = ?
              AND level_id = ?
              AND tenant_id IS NULL
            SQL, [$procurementId, self::LEVEL_PACKAGE]);
    }

    /**
     * Читает актуальные package-level (`level_id = 2`) фразы закупки.
     *
     * @return list<array{
     *     id: string,
     *     epoch_month: string,
     *     package_review_id: ?string,
     *     procurement_id: int,
     *     subject_id: int,
     *     level_id: int,
     *     mode_id: int,
     *     sentence_ordinal: int,
     *     text: string,
     *     fact_refs: list<string>,
     *     issue_refs: list<string>,
     *     pii_state: int
     * }>
     */
    public function findForProcurement(int $procurementId, ?int $subjectId = null): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $bindings = [$procurementId, self::LEVEL_PACKAGE];
        $subjectClause = '';
        if ($subjectId !== null) {
            $subjectClause = 'AND subject_id = ?';
            $bindings[] = $subjectId;
        }

        $rows = DB::connection($this->connection)->select(<<<SQL
            SELECT
                id,
                epoch_month::text AS epoch_month,
                package_review_id,
                procurement_id,
                subject_id,
                level_id,
                mode_id,
                sentence_ordinal,
                text,
                fact_refs::text AS fact_refs,
                issue_refs::text AS issue_refs,
                pii_state
            FROM intel_review_sentences
            WHERE procurement_id = ?
              AND level_id = ?
              AND tenant_id IS NULL
              AND redacted_at IS NULL
              {$subjectClause}
            ORDER BY sentence_ordinal ASC
            SQL, $bindings);

        $out = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $attrs = [];
            foreach (get_object_vars($row) as $key => $value) {
                $attrs[(string) $key] = $value;
            }
            $factRefs = self::decodeStringList($attrs['fact_refs'] ?? '[]');
            $issueRefs = self::decodeStringList($attrs['issue_refs'] ?? '[]');

            $out[] = [
                'id' => self::reqString($attrs, 'id'),
                'epoch_month' => self::reqString($attrs, 'epoch_month'),
                'package_review_id' => is_string($attrs['package_review_id'] ?? null) ? $attrs['package_review_id'] : null,
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'subject_id' => self::reqInt($attrs, 'subject_id'),
                'level_id' => self::reqInt($attrs, 'level_id'),
                'mode_id' => self::reqInt($attrs, 'mode_id'),
                'sentence_ordinal' => self::reqInt($attrs, 'sentence_ordinal'),
                'text' => self::reqString($attrs, 'text'),
                'fact_refs' => $factRefs,
                'issue_refs' => $issueRefs,
                'pii_state' => self::reqInt($attrs, 'pii_state'),
            ];
        }

        return $out;
    }

    private function isProcurementTakedownActiveLocked(ConnectionInterface $connection, int $procurementId): bool
    {
        $row = $connection->selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM intel_archive_takedowns
                WHERE procurement_id = ?
                  AND redacted_at IS NOT NULL
            ) AS active
            SQL, [$procurementId]);

        if (! is_object($row)) {
            return false;
        }
        $val = get_object_vars($row)['active'] ?? false;

        return $val === true || $val === 't' || $val === 'true' || $val === 1 || $val === '1';
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, true>
     */
    private function loadRedactedVersionIdsLocked(ConnectionInterface $connection, array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $rows = $connection->select(<<<'SQL'
            SELECT DISTINCT document_version_id
            FROM intel_document_syntheses
            WHERE document_version_id = ANY(?::bigint[])
              AND tenant_id IS NULL
              AND (redacted_at IS NOT NULL OR state = ?)
            SQL, ['{'.implode(',', $versionIds).'}', SynthesisStateCode::Redacted->value]);

        $blocked = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $val = get_object_vars($row)['document_version_id'] ?? null;
            if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                $blocked[(int) $val] = true;
            }
        }

        return $blocked;
    }

    private static function assertValidEpochMonth(string $epochMonth): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-01$/D', $epochMonth, $matches) !== 1
            || ! checkdate((int) $matches[2], 1, (int) $matches[1])) {
            throw new InvalidArgumentException("epoch_month must be YYYY-MM-01, got '{$epochMonth}'.");
        }
    }

    /** @return list<string> */
    private static function decodeStringList(mixed $raw): array
    {
        if (! is_string($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return [];
        }

        $list = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list;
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
}
