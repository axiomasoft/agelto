<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\SavedSearch;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use RuntimeException;

/**
 * SQL-репозиторий сохранённых поисков в `intel.intel_saved_searches` (06.2, S06, S11).
 *
 * Гарантии:
 * - пишет ТОЛЬКО в `intel.intel_saved_searches` на `DB::connection('intel')` (0 мутаций в `agelto`);
 * - соблюдает v1-инвариант `tenant_id IS NULL` (закреплён также DB CHECK);
 * - жёсткая изоляция владельца: `WHERE id = ?::uuid AND owner_user_id = ? AND tenant_id IS NULL`;
 * - транзакционная блокировка `pg_advisory_xact_lock` + `FOR UPDATE` исключает гонки и двойной учёт
 *   `retracted_count` при конкурентном повторном открытии одного `saved_search`.
 */
final readonly class SavedSearchRepository
{
    public const string LOCK_KEY_PREFIX = 'intel-saved-search:';

    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * @param  array<string, mixed>  $querySpec
     * @param  list<array<string, mixed>>  $lastSnapshotRefs
     */
    public function create(
        int $ownerUserId,
        string $title,
        array $querySpec,
        array $lastSnapshotRefs = [],
        int $retractedCount = 0,
        ?DateTimeInterface $lastExecutedAt = null,
        ?string $savedSearchId = null,
    ): SavedSearchRecord {
        if ($ownerUserId <= 0) {
            throw new InvalidArgumentException('ownerUserId must be a positive user id.');
        }

        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new InvalidArgumentException('title must be non-empty.');
        }

        if ($retractedCount < 0) {
            throw new InvalidArgumentException('retractedCount must be non-negative.');
        }

        $id = $savedSearchId ?? (string) Str::uuid7();
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('savedSearchId must be a valid UUID.');
        }

        $querySpecJson = self::encodeObjectJson($querySpec);
        $snapshotRefsJson = self::encodeArrayJson($lastSnapshotRefs);
        $executedLiteral = $lastExecutedAt !== null
            ? CarbonImmutable::instance($lastExecutedAt)->utc()->format('Y-m-d H:i:s.u+00:00')
            : null;

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            INSERT INTO intel_saved_searches (
                id,
                owner_user_id,
                tenant_id,
                title,
                query_spec,
                last_snapshot_refs,
                retracted_count,
                last_executed_at,
                created_at,
                updated_at
            ) VALUES (
                ?::uuid,
                ?,
                NULL,
                ?,
                ?::jsonb,
                ?::jsonb,
                ?,
                ?::timestamptz,
                clock_timestamp(),
                clock_timestamp()
            )
            RETURNING
                id::text AS id,
                owner_user_id,
                title,
                query_spec::text AS query_spec,
                last_snapshot_refs::text AS last_snapshot_refs,
                retracted_count,
                last_executed_at::text AS last_executed_at,
                created_at::text AS created_at,
                updated_at::text AS updated_at
            SQL, [
            $id,
            $ownerUserId,
            $cleanTitle,
            $querySpecJson,
            $snapshotRefsJson,
            $retractedCount,
            $executedLiteral,
        ]);

        if ($row === null) {
            throw new RuntimeException('Failed to insert intel_saved_searches row.');
        }

        return self::hydrate($row);
    }

    /**
     * Возвращает сохранённый поиск строго при совпадении владельца (`owner_user_id = $userId`)
     * и `tenant_id IS NULL`. Для чужого или несуществующего `id` возвращает `null` без утечек.
     */
    public function findOwned(string $id, int $userId): ?SavedSearchRecord
    {
        if ($userId <= 0 || ! Str::isUuid($id)) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id::text AS id,
                owner_user_id,
                title,
                query_spec::text AS query_spec,
                last_snapshot_refs::text AS last_snapshot_refs,
                retracted_count,
                last_executed_at::text AS last_executed_at,
                created_at::text AS created_at,
                updated_at::text AS updated_at
            FROM intel_saved_searches
            WHERE id = ?::uuid
              AND owner_user_id = ?
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$id, $userId]);

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Жёстко требует владение сохранённым поиском (`owner_user_id = $userId`).
     *
     * @throws AuthorizationException
     */
    public function requireOwned(string $id, int $userId): SavedSearchRecord
    {
        $record = $this->findOwned($id, $userId);
        if ($record === null) {
            throw new AuthorizationException('Saved search is not accessible.');
        }

        return $record;
    }

    /**
     * Возвращает список сохранённых поисков владельца по индексу `(owner_user_id, created_at DESC)`.
     *
     * @return list<SavedSearchRecord>
     */
    public function listOwned(int $userId, int $limit = 50): array
    {
        if ($userId <= 0 || $limit <= 0) {
            return [];
        }

        $cappedLimit = min(200, $limit);
        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                id::text AS id,
                owner_user_id,
                title,
                query_spec::text AS query_spec,
                last_snapshot_refs::text AS last_snapshot_refs,
                retracted_count,
                last_executed_at::text AS last_executed_at,
                created_at::text AS created_at,
                updated_at::text AS updated_at
            FROM intel_saved_searches
            WHERE owner_user_id = ?
              AND tenant_id IS NULL
            ORDER BY created_at DESC, id DESC
            LIMIT ?
            SQL, [$userId, $cappedLimit]);

        $records = [];
        foreach ($rows as $row) {
            $records[] = self::hydrate($row);
        }

        return $records;
    }

    /**
     * Атомарно обновляет снимок и `retracted_count` сохранённого поиска под эксклюзивной блокировкой.
     *
     * @param  list<array<string, mixed>>  $lastSnapshotRefs
     * @param  array<string, mixed>|null  $querySpec
     *
     * @throws AuthorizationException
     */
    public function updateExecutionSnapshot(
        string $id,
        int $userId,
        array $lastSnapshotRefs,
        int $retractedCount,
        ?DateTimeInterface $lastExecutedAt = null,
        ?array $querySpec = null,
    ): SavedSearchRecord {
        if ($retractedCount < 0) {
            throw new InvalidArgumentException('retractedCount must be non-negative.');
        }

        return $this->applyExecutionSnapshotAtomic(
            id: $id,
            userId: $userId,
            reconcile: static fn (SavedSearchRecord $locked): array => [
                'last_snapshot_refs' => $lastSnapshotRefs,
                'retracted_count' => $retractedCount,
                'query_spec' => $querySpec ?? $locked->querySpec,
            ],
            lastExecutedAt: $lastExecutedAt,
        );
    }

    /**
     * Захватывает эксклюзивную транзакционную блокировку на `saved_search`, читает актуальную строку
     * `FOR UPDATE`, выполняет чистую in-memory сверку `$reconcile($lockedRecord)` и атомарно сохраняет
     * обновлённый снимок без гонок и двойного учёта `retracted_count`.
     *
     * @param  callable(SavedSearchRecord): array{
     *     last_snapshot_refs: list<array<string, mixed>>,
     *     retracted_count: int,
     *     query_spec?: array<string, mixed>
     * }  $reconcile
     *
     * @throws AuthorizationException
     */
    public function applyExecutionSnapshotAtomic(
        string $id,
        int $userId,
        callable $reconcile,
        ?DateTimeInterface $lastExecutedAt = null,
    ): SavedSearchRecord {
        if ($userId <= 0 || ! Str::isUuid($id)) {
            throw new AuthorizationException('Saved search is not accessible.');
        }

        $connection = DB::connection($this->connection);
        $executedLiteral = $lastExecutedAt !== null
            ? CarbonImmutable::instance($lastExecutedAt)->utc()->format('Y-m-d H:i:s.u+00:00')
            : null;

        return $connection->transaction(function () use ($connection, $id, $userId, $reconcile, $executedLiteral): SavedSearchRecord {
            $connection->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [self::LOCK_KEY_PREFIX.$id],
            );

            $lockedRow = $connection->selectOne(<<<'SQL'
                SELECT
                    id::text AS id,
                    owner_user_id,
                    title,
                    query_spec::text AS query_spec,
                    last_snapshot_refs::text AS last_snapshot_refs,
                    retracted_count,
                    last_executed_at::text AS last_executed_at,
                    created_at::text AS created_at,
                    updated_at::text AS updated_at
                FROM intel_saved_searches
                WHERE id = ?::uuid
                  AND owner_user_id = ?
                  AND tenant_id IS NULL
                FOR UPDATE
                SQL, [$id, $userId]);

            if ($lockedRow === null) {
                throw new AuthorizationException('Saved search is not accessible.');
            }

            $lockedRecord = self::hydrate($lockedRow);
            $next = $reconcile($lockedRecord);

            $nextRetractedCount = $next['retracted_count'];
            if ($nextRetractedCount < 0) {
                throw new InvalidArgumentException('retracted_count must be non-negative.');
            }

            $nextQuerySpec = $next['query_spec'] ?? $lockedRecord->querySpec;
            $nextSnapshotRefs = $next['last_snapshot_refs'];

            $updatedRow = $connection->selectOne(<<<'SQL'
                UPDATE intel_saved_searches
                SET query_spec = ?::jsonb,
                    last_snapshot_refs = ?::jsonb,
                    retracted_count = ?,
                    last_executed_at = COALESCE(?::timestamptz, clock_timestamp()),
                    updated_at = clock_timestamp()
                WHERE id = ?::uuid
                  AND owner_user_id = ?
                  AND tenant_id IS NULL
                RETURNING
                    id::text AS id,
                    owner_user_id,
                    title,
                    query_spec::text AS query_spec,
                    last_snapshot_refs::text AS last_snapshot_refs,
                    retracted_count,
                    last_executed_at::text AS last_executed_at,
                    created_at::text AS created_at,
                    updated_at::text AS updated_at
                SQL, [
                self::encodeObjectJson($nextQuerySpec),
                self::encodeArrayJson($nextSnapshotRefs),
                $nextRetractedCount,
                $executedLiteral,
                $id,
                $userId,
            ]);

            if ($updatedRow === null) {
                throw new AuthorizationException('Saved search is not accessible.');
            }

            return self::hydrate($updatedRow);
        });
    }

    /**
     * Удаляет сохранённый поиск строго при совпадении владельца (`owner_user_id = $userId`) и `tenant_id IS NULL`.
     */
    public function deleteOwned(string $id, int $userId): bool
    {
        if ($userId <= 0 || ! Str::isUuid($id)) {
            return false;
        }

        $deleted = DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_saved_searches
            WHERE id = ?::uuid
              AND owner_user_id = ?
              AND tenant_id IS NULL
            SQL, [$id, $userId]);

        return $deleted > 0;
    }

    /**
     * Вычисляет детерминированную версию словаря `intel_taxonomy_terms` (06.2, phases/06-agents.md).
     */
    public function currentTaxonomyDictionaryVersion(): string
    {
        try {
            $row = DB::connection($this->connection)->selectOne(<<<'SQL'
                SELECT
                    COUNT(*)::bigint AS terms_count,
                    COALESCE(MAX(id), 0)::bigint AS max_id,
                    MAX(updated_at)::text AS max_updated_at
                FROM intel_taxonomy_terms
                SQL);
        } catch (QueryException|PDOException) {
            return 'taxonomy-v1:unavailable';
        }

        if ($row === null) {
            return 'taxonomy-v1:empty';
        }

        $attrs = self::rowArray($row);
        $count = self::reqInt($attrs, 'terms_count');
        $maxId = self::reqInt($attrs, 'max_id');
        $maxUpdated = self::nullableString($attrs, 'max_updated_at') ?? 'none';

        $fingerprint = hash('sha256', sprintf('taxonomy:v1:%d:%d:%s', $count, $maxId, $maxUpdated));

        return 'taxonomy-v1:'.substr($fingerprint, 0, 16);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function encodeObjectJson(array $data): string
    {
        return json_encode(
            $data === [] ? (object) [] : $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $data
     */
    private static function encodeArrayJson(array $data): string
    {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    private static function hydrate(mixed $row): SavedSearchRecord
    {
        $attrs = self::rowArray($row);

        $decodedSpec = json_decode(self::reqString($attrs, 'query_spec'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $querySpec */
        $querySpec = [];
        if (is_array($decodedSpec)) {
            foreach ($decodedSpec as $k => $v) {
                $querySpec[(string) $k] = $v;
            }
        }

        $decodedRefs = json_decode(self::reqString($attrs, 'last_snapshot_refs'), true, 512, JSON_THROW_ON_ERROR);
        /** @var list<array<string, mixed>> $snapshotRefs */
        $snapshotRefs = [];
        if (is_array($decodedRefs)) {
            foreach ($decodedRefs as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $typed = [];
                foreach ($entry as $ek => $ev) {
                    $typed[(string) $ek] = $ev;
                }
                $snapshotRefs[] = $typed;
            }
        }

        $lastExecutedRaw = self::nullableString($attrs, 'last_executed_at');

        return new SavedSearchRecord(
            id: self::reqString($attrs, 'id'),
            ownerUserId: self::reqInt($attrs, 'owner_user_id'),
            title: self::reqString($attrs, 'title'),
            querySpec: $querySpec,
            lastSnapshotRefs: $snapshotRefs,
            retractedCount: self::reqInt($attrs, 'retracted_count'),
            lastExecutedAt: $lastExecutedRaw !== null ? CarbonImmutable::parse($lastExecutedRaw, 'UTC')->utc() : null,
            createdAt: CarbonImmutable::parse(self::reqString($attrs, 'created_at'), 'UTC')->utc(),
            updatedAt: CarbonImmutable::parse(self::reqString($attrs, 'updated_at'), 'UTC')->utc(),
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
}
