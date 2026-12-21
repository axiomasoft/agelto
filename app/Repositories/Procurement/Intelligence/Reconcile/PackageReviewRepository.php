<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * SQL-репозиторий сводных обзоров пакета в `intel.intel_package_reviews` (05.3, S05, S11 §3).
 *
 * Гарантии:
 * - строго `DB::connection('intel')` и предикат `tenant_id IS NULL`;
 * - атомарная замена активного `PackageReview` в транзакции под `pg_advisory_xact_lock`,
 *   гарантирующая ровно 1 `is_active = true` на `(subject_kind_id, subject_id)` по partial UNIQUE;
 * - сериализация с 152-ФЗ отзывом (`intel-takedown:proc:<id>`);
 * - прозрачный порог 500 строк `DemandLine`: `<= 500` пишется inline (`demand_lines_storage = 1`),
 *   `> 500` сжимается `zstd` и выгружается в `AnalysisPayloadStore` (`demand_lines_storage = 2`)
 *   СТРОГО вне транзакции БД, а при чтении прозрачно распаковывается с проверкой `payload_sha256`.
 */
final readonly class PackageReviewRepository
{
    public const int INLINE_DEMAND_LINES_THRESHOLD = 500;

    public const string DEMAND_LINES_SCHEMA = 'package-demand-lines/1';

    public const string LOCK_KEY_PREFIX = 'intel-package-review:';

    public function __construct(
        private ?AnalysisPayloadStore $payloadStore = null,
        private LinkDecisionRepository $linkDecisions = new LinkDecisionRepository,
        private int $inlineLinesThreshold = self::INLINE_DEMAND_LINES_THRESHOLD,
        private string $connection = 'intel',
    ) {
        if ($inlineLinesThreshold < 0) {
            throw new InvalidArgumentException('inlineLinesThreshold must be non-negative.');
        }
    }

    /**
     * Атомарно сохраняет новый активный `PackageReview` и его `intel_link_decisions` (или
     * идемпотентно возвращает уже активный при совпадении `source_package_fingerprint`).
     *
     * Выгрузка payload >500 строк в S3 выполняется СТРОГО ДО начала транзакции БД.
     *
     * @param  list<LinkDecisionInput>  $linkDecisions
     */
    public function saveActiveReview(PackageReviewInput $input, array $linkDecisions = []): PackageReviewSaveResult
    {
        $demandLinesCount = count($input->demandLines);
        $storedPayload = $this->storeDemandLinesPayload(
            subjectKind: $input->subjectKind,
            subjectId: $input->subjectId,
            demandLines: $input->demandLines,
        );

        $coverageJson = json_encode(
            $input->coverage === [] ? (object) [] : $input->coverage,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $summaryJson = json_encode(
            $input->summaryJson === [] ? (object) [] : $input->summaryJson,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $inlineLinesJson = $storedPayload->inlinePayload === null
            ? null
            : json_encode($storedPayload->inlinePayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $observedLiteral = CarbonImmutable::instance($input->observedAt)->utc()->format('Y-m-d H:i:s.u+00:00');

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use (
            $connection,
            $input,
            $linkDecisions,
            $demandLinesCount,
            $storedPayload,
            $coverageJson,
            $summaryJson,
            $inlineLinesJson,
            $observedLiteral,
        ): PackageReviewSaveResult {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                [IntelTakedownRepository::LOCK_KEY_PREFIX.$input->procurementId],
            );

            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [sprintf('%s%d:%d', self::LOCK_KEY_PREFIX, $input->subjectKind->value, $input->subjectId)],
            );

            if ($this->isProcurementTakedownActiveLocked($connection, $input->procurementId)) {
                $connection->update(<<<'SQL'
                    UPDATE intel_package_reviews
                    SET is_active = false,
                        superseded_at = COALESCE(superseded_at, clock_timestamp())
                    WHERE subject_kind_id = ?
                      AND subject_id = ?
                      AND is_active = true
                    SQL, [$input->subjectKind->value, $input->subjectId]);

                return new PackageReviewSaveResult(
                    review: null,
                    decisions: [],
                    reusedExisting: false,
                    takedownBlocked: true,
                );
            }

            $activeRow = $connection->selectOne(<<<'SQL'
                SELECT
                    id,
                    subject_kind_id,
                    subject_id,
                    procurement_id,
                    lot_id,
                    is_active,
                    source_package_fingerprint,
                    rules_version,
                    coverage::text AS coverage,
                    conflicts_count,
                    summary_json::text AS summary_json,
                    demand_lines_storage,
                    demand_lines_count,
                    demand_lines_jsonb::text AS demand_lines_jsonb,
                    payload_disk,
                    payload_ref,
                    payload_byte_offset,
                    payload_byte_length,
                    payload_sha256,
                    payload_bytes,
                    observed_at::text AS observed_at,
                    superseded_at::text AS superseded_at,
                    created_at::text AS created_at
                FROM intel_package_reviews
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND is_active = true
                  AND tenant_id IS NULL
                FOR UPDATE
                SQL, [$input->subjectKind->value, $input->subjectId]);

            if ($activeRow !== null && ! $input->forceRebuild) {
                $activeAttrs = self::rowArray($activeRow);
                $activeFingerprint = strtolower(trim(self::reqString($activeAttrs, 'source_package_fingerprint')));
                $activeRulesVersion = self::reqString($activeAttrs, 'rules_version');
                $activePayloadSha = strtolower(trim(self::reqString($activeAttrs, 'payload_sha256')));
                $activeStorage = self::reqInt($activeAttrs, 'demand_lines_storage');

                if (
                    hash_equals($activeFingerprint, $input->sourcePackageFingerprint)
                    && $activeRulesVersion === $input->rulesVersion
                    && hash_equals($activePayloadSha, $storedPayload->sha256)
                    && $activeStorage === $storedPayload->storage->value
                ) {
                    $existingReview = $this->hydrateRow($activeRow, includeDemandLines: false, overrideDemandLines: $input->demandLines);
                    $existingDecisions = $this->linkDecisions->findForReview($existingReview->id);

                    return new PackageReviewSaveResult(
                        review: $existingReview,
                        decisions: $existingDecisions,
                        reusedExisting: true,
                        takedownBlocked: false,
                    );
                }
            }

            $connection->update(<<<'SQL'
                UPDATE intel_package_reviews
                SET is_active = false,
                    superseded_at = COALESCE(superseded_at, clock_timestamp())
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND is_active = true
                SQL, [$input->subjectKind->value, $input->subjectId]);

            $reviewId = (string) Str::uuid7();
            $inserted = $connection->selectOne(<<<'SQL'
                INSERT INTO intel_package_reviews (
                    id,
                    subject_kind_id,
                    subject_id,
                    procurement_id,
                    lot_id,
                    tenant_id,
                    is_active,
                    source_package_fingerprint,
                    rules_version,
                    coverage,
                    conflicts_count,
                    summary_json,
                    demand_lines_storage,
                    demand_lines_count,
                    demand_lines_jsonb,
                    payload_disk,
                    payload_ref,
                    payload_byte_offset,
                    payload_byte_length,
                    payload_sha256,
                    payload_bytes,
                    observed_at,
                    superseded_at,
                    created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, NULL, true, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?::timestamptz, NULL, clock_timestamp()
                )
                RETURNING
                    id,
                    subject_kind_id,
                    subject_id,
                    procurement_id,
                    lot_id,
                    is_active,
                    source_package_fingerprint,
                    rules_version,
                    coverage::text AS coverage,
                    conflicts_count,
                    summary_json::text AS summary_json,
                    demand_lines_storage,
                    demand_lines_count,
                    demand_lines_jsonb::text AS demand_lines_jsonb,
                    payload_disk,
                    payload_ref,
                    payload_byte_offset,
                    payload_byte_length,
                    payload_sha256,
                    payload_bytes,
                    observed_at::text AS observed_at,
                    superseded_at::text AS superseded_at,
                    created_at::text AS created_at
                SQL, [
                $reviewId,
                $input->subjectKind->value,
                $input->subjectId,
                $input->procurementId,
                $input->lotId,
                $input->sourcePackageFingerprint,
                $input->rulesVersion,
                $coverageJson,
                $input->conflictsCount,
                $summaryJson,
                $storedPayload->storage->value,
                $demandLinesCount,
                $inlineLinesJson,
                $storedPayload->disk,
                $storedPayload->ref,
                $storedPayload->byteOffset,
                $storedPayload->byteLength,
                $storedPayload->sha256,
                $storedPayload->bytes,
                $observedLiteral,
            ]);

            if ($inserted === null) {
                throw new RuntimeException('Failed to insert active intel_package_reviews row.');
            }

            $savedDecisions = $this->linkDecisions->insertForReviewLocked(
                connection: $connection,
                packageReviewId: $reviewId,
                procurementId: $input->procurementId,
                decisions: $linkDecisions,
            );

            $this->assertSingleActiveInvariantLocked($connection, $input->subjectKind, $input->subjectId);

            return new PackageReviewSaveResult(
                review: $this->hydrateRow($inserted, includeDemandLines: false, overrideDemandLines: $input->demandLines),
                decisions: $savedDecisions,
                reusedExisting: false,
                takedownBlocked: false,
            );
        });
    }

    /**
     * Читает активный `PackageReview` по `(subject_kind_id, subject_id)` с прозрачной загрузкой
     * `DemandLine` из inline JSONB (`storage = 1`) или `AnalysisPayloadStore` zstd S3 (`storage = 2`).
     */
    public function findActiveBySubject(
        SubjectKindCode $subjectKind,
        int $subjectId,
        bool $includeDemandLines = true,
    ): ?PackageReviewRecord {
        if ($subjectId <= 0) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id,
                subject_kind_id,
                subject_id,
                procurement_id,
                lot_id,
                is_active,
                source_package_fingerprint,
                rules_version,
                coverage::text AS coverage,
                conflicts_count,
                summary_json::text AS summary_json,
                demand_lines_storage,
                demand_lines_count,
                demand_lines_jsonb::text AS demand_lines_jsonb,
                payload_disk,
                payload_ref,
                payload_byte_offset,
                payload_byte_length,
                payload_sha256,
                payload_bytes,
                observed_at::text AS observed_at,
                superseded_at::text AS superseded_at,
                created_at::text AS created_at
            FROM intel_package_reviews
            WHERE subject_kind_id = ?
              AND subject_id = ?
              AND is_active = true
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$subjectKind->value, $subjectId]);

        return $row === null ? null : $this->hydrateRow($row, $includeDemandLines);
    }

    public function findById(string $reviewId, bool $includeDemandLines = true): ?PackageReviewRecord
    {
        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id,
                subject_kind_id,
                subject_id,
                procurement_id,
                lot_id,
                is_active,
                source_package_fingerprint,
                rules_version,
                coverage::text AS coverage,
                conflicts_count,
                summary_json::text AS summary_json,
                demand_lines_storage,
                demand_lines_count,
                demand_lines_jsonb::text AS demand_lines_jsonb,
                payload_disk,
                payload_ref,
                payload_byte_offset,
                payload_byte_length,
                payload_sha256,
                payload_bytes,
                observed_at::text AS observed_at,
                superseded_at::text AS superseded_at,
                created_at::text AS created_at
            FROM intel_package_reviews
            WHERE id = ?
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$reviewId]);

        return $row === null ? null : $this->hydrateRow($row, $includeDemandLines);
    }

    /**
     * Возвращает историю обзоров субъекта (сначала активный, затем superseded по убыванию времени).
     *
     * @return list<PackageReviewRecord>
     */
    public function listHistoryForSubject(
        SubjectKindCode $subjectKind,
        int $subjectId,
        int $limit = 20,
    ): array {
        if ($subjectId <= 0 || $limit <= 0) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                id,
                subject_kind_id,
                subject_id,
                procurement_id,
                lot_id,
                is_active,
                source_package_fingerprint,
                rules_version,
                coverage::text AS coverage,
                conflicts_count,
                summary_json::text AS summary_json,
                demand_lines_storage,
                demand_lines_count,
                demand_lines_jsonb::text AS demand_lines_jsonb,
                payload_disk,
                payload_ref,
                payload_byte_offset,
                payload_byte_length,
                payload_sha256,
                payload_bytes,
                observed_at::text AS observed_at,
                superseded_at::text AS superseded_at,
                created_at::text AS created_at
            FROM intel_package_reviews
            WHERE subject_kind_id = ?
              AND subject_id = ?
              AND tenant_id IS NULL
            ORDER BY is_active DESC, created_at DESC
            LIMIT ?
            SQL, [$subjectKind->value, $subjectId, $limit]);

        $records = [];
        foreach ($rows as $row) {
            $records[] = $this->hydrateRow($row, includeDemandLines: false);
        }

        return $records;
    }

    /**
     * Деактивирует активные обзоры закупки (используется при 152-ФЗ takedown всей закупки).
     */
    public function deactivateForProcurement(int $procurementId): int
    {
        if ($procurementId <= 0) {
            return 0;
        }

        return DB::connection($this->connection)->update(<<<'SQL'
            UPDATE intel_package_reviews
            SET is_active = false,
                superseded_at = COALESCE(superseded_at, clock_timestamp())
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND is_active = true
            SQL, [$procurementId]);
    }

    /**
     * @param  list<array<string, mixed>>  $demandLines
     */
    private function storeDemandLinesPayload(
        SubjectKindCode $subjectKind,
        int $subjectId,
        array $demandLines,
    ): StoredPayloadRef {
        $envelope = [
            'schema' => self::DEMAND_LINES_SCHEMA,
            'count' => count($demandLines),
            'lines' => $demandLines,
        ];

        $keyPrefix = sprintf('package-reviews/%s/%d', $subjectKind->key(), $subjectId);

        if (count($demandLines) <= $this->inlineLinesThreshold) {
            $inlineStore = new AnalysisPayloadStore(
                storageMode: AnalysisPayloadStore::MODE_INLINE_ONLY,
                inlineMaxBytes: PHP_INT_MAX,
            );

            return $inlineStore->put($envelope, $keyPrefix, forceExternal: false);
        }

        if ($this->payloadStore !== null) {
            $stored = $this->payloadStore->put($envelope, $keyPrefix, forceExternal: true);
            if ($stored->isExternal()) {
                return $stored;
            }
        }

        $externalStore = new AnalysisPayloadStore(
            storageMode: AnalysisPayloadStore::MODE_HYBRID_S3,
            inlineMaxBytes: 0,
        );

        return $externalStore->put($envelope, $keyPrefix, forceExternal: true);
    }

    /**
     * @param  list<array<string, mixed>>|null  $overrideDemandLines
     */
    private function hydrateRow(
        mixed $row,
        bool $includeDemandLines,
        ?array $overrideDemandLines = null,
    ): PackageReviewRecord {
        $attrs = self::rowArray($row);
        $storage = PayloadStorageCode::from(self::reqInt($attrs, 'demand_lines_storage'));
        $payloadSha256 = strtolower(trim(self::reqString($attrs, 'payload_sha256')));
        $payloadBytes = self::reqInt($attrs, 'payload_bytes');
        $payloadDisk = self::nullableString($attrs, 'payload_disk');
        $payloadRef = self::nullableString($attrs, 'payload_ref');
        $payloadByteOffset = self::nullableInt($attrs, 'payload_byte_offset');
        $payloadByteLength = self::nullableInt($attrs, 'payload_byte_length');

        $coverageDecoded = json_decode(self::reqString($attrs, 'coverage'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $coverage */
        $coverage = is_array($coverageDecoded) ? $coverageDecoded : [];

        $summaryDecoded = json_decode(self::reqString($attrs, 'summary_json'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $summary */
        $summary = is_array($summaryDecoded) ? $summaryDecoded : [];

        $demandLines = $overrideDemandLines;
        if ($demandLines === null && $includeDemandLines) {
            $inlineRaw = self::nullableString($attrs, 'demand_lines_jsonb');
            $inlineDecoded = null;
            if ($inlineRaw !== null) {
                $decoded = json_decode($inlineRaw, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $inlineDecoded */
                    $inlineDecoded = $decoded;
                }
            }

            $store = $this->payloadStore ?? new AnalysisPayloadStore(
                storageMode: $storage === PayloadStorageCode::S3
                    ? AnalysisPayloadStore::MODE_HYBRID_S3
                    : AnalysisPayloadStore::MODE_INLINE_ONLY,
                diskName: $payloadDisk,
            );

            $envelope = $store->get(new StoredPayloadRef(
                storage: $storage,
                inlinePayload: $inlineDecoded,
                disk: $payloadDisk,
                ref: $payloadRef,
                byteOffset: $payloadByteOffset,
                byteLength: $payloadByteLength,
                sha256: $payloadSha256,
                bytes: $payloadBytes,
            ));

            $rawLines = $envelope['lines'] ?? [];
            $linesList = [];
            if (is_array($rawLines)) {
                foreach ($rawLines as $line) {
                    if (is_array($line)) {
                        $typedLine = [];
                        foreach ($line as $k => $v) {
                            $typedLine[(string) $k] = $v;
                        }
                        $linesList[] = $typedLine;
                    }
                }
            }
            $demandLines = $linesList;
        }

        return new PackageReviewRecord(
            id: self::reqString($attrs, 'id'),
            subjectKind: SubjectKindCode::from(self::reqInt($attrs, 'subject_kind_id')),
            subjectId: self::reqInt($attrs, 'subject_id'),
            procurementId: self::reqInt($attrs, 'procurement_id'),
            lotId: self::nullableInt($attrs, 'lot_id'),
            isActive: self::reqBool($attrs, 'is_active'),
            sourcePackageFingerprint: strtolower(trim(self::reqString($attrs, 'source_package_fingerprint'))),
            rulesVersion: self::reqString($attrs, 'rules_version'),
            coverage: $coverage,
            conflictsCount: self::reqInt($attrs, 'conflicts_count'),
            summaryJson: $summary,
            demandLinesStorage: $storage,
            demandLinesCount: self::reqInt($attrs, 'demand_lines_count'),
            demandLines: $demandLines,
            payloadDisk: $payloadDisk,
            payloadRef: $payloadRef,
            payloadByteOffset: $payloadByteOffset,
            payloadByteLength: $payloadByteLength,
            payloadSha256: $payloadSha256,
            payloadBytes: $payloadBytes,
            observedAt: self::reqString($attrs, 'observed_at'),
            supersededAt: self::nullableString($attrs, 'superseded_at'),
            createdAt: self::reqString($attrs, 'created_at'),
        );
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

        return $row !== null && self::reqBool(self::rowArray($row), 'active');
    }

    private function assertSingleActiveInvariantLocked(
        ConnectionInterface $connection,
        SubjectKindCode $subjectKind,
        int $subjectId,
    ): void {
        $row = $connection->selectOne(<<<'SQL'
            SELECT COUNT(*) AS active_count
            FROM intel_package_reviews
            WHERE subject_kind_id = ?
              AND subject_id = ?
              AND is_active = true
            SQL, [$subjectKind->value, $subjectId]);

        $count = $row === null ? 0 : self::reqInt(self::rowArray($row), 'active_count');
        if ($count !== 1) {
            throw new LogicException("intel_package_reviews active invariant violated: expected 1 active row, got {$count}.");
        }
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
