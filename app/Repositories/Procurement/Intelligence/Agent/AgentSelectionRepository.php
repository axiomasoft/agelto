<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий приватных выборок агента в `intel.intel_agent_selections` (06.1a, S06, S11).
 *
 * Гарантии:
 * - пишет и читает ТОЛЬКО `intel.intel_agent_selections` в `DB::connection('intel')` (0 мутаций в `agelto`);
 * - соблюдает v1-инвариант `tenant_id IS NULL` (дополнительно закреплённый DB CHECK);
 * - жёсткая изоляция владельца: `WHERE id = ? AND created_by = ? AND tenant_id IS NULL` —
 *   чужой `selection_id` не подтверждается и не раскрывает состав выборки.
 */
final readonly class AgentSelectionRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * @param  array<string, mixed>  $querySpec
     * @param  list<array<string, mixed>>  $subjectRefs
     */
    public function createSelection(
        int $createdBy,
        array $querySpec,
        array $subjectRefs,
        ?DateTimeInterface $expiresAt = null,
        ?string $selectionId = null,
    ): AgentSelectionRecord {
        if ($createdBy <= 0) {
            throw new InvalidArgumentException('createdBy must be a positive user id.');
        }

        $id = $selectionId ?? (string) Str::uuid7();
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('selectionId must be a valid UUID.');
        }

        $subjectsCount = count($subjectRefs);
        $querySpecJson = json_encode(
            $querySpec === [] ? (object) [] : $querySpec,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $subjectRefsJson = json_encode(
            $subjectRefs,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $expiresLiteral = $expiresAt !== null
            ? CarbonImmutable::instance($expiresAt)->utc()->format('Y-m-d H:i:s.u+00:00')
            : null;

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            INSERT INTO intel_agent_selections (
                id,
                created_by,
                tenant_id,
                query_spec,
                subject_refs,
                subjects_count,
                expires_at,
                created_at
            ) VALUES (
                ?::uuid,
                ?,
                NULL,
                ?::jsonb,
                ?::jsonb,
                ?,
                ?::timestamptz,
                clock_timestamp()
            )
            RETURNING
                id::text AS id,
                created_by,
                query_spec::text AS query_spec,
                subject_refs::text AS subject_refs,
                subjects_count,
                expires_at::text AS expires_at,
                created_at::text AS created_at
            SQL, [
            $id,
            $createdBy,
            $querySpecJson,
            $subjectRefsJson,
            $subjectsCount,
            $expiresLiteral,
        ]);

        if ($row === null) {
            throw new RuntimeException('Failed to insert intel_agent_selections row.');
        }

        return self::hydrate($row);
    }

    /**
     * Возвращает выборку строго при совпадении владельца (`created_by = $actorId`) и `tenant_id IS NULL`.
     * Для чужого или несуществующего `selectionId` возвращает `null` без раскрытия факта существования.
     */
    public function findOwnedForActor(string $selectionId, int $actorId): ?AgentSelectionRecord
    {
        if ($actorId <= 0 || ! Str::isUuid($selectionId)) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id::text AS id,
                created_by,
                query_spec::text AS query_spec,
                subject_refs::text AS subject_refs,
                subjects_count,
                expires_at::text AS expires_at,
                created_at::text AS created_at
            FROM intel_agent_selections
            WHERE id = ?::uuid
              AND created_by = ?
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$selectionId, $actorId]);

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Жёстко требует владение выборкой (`created_by = $actorId`).
     *
     * @throws AuthorizationException
     */
    public function requireOwnedForActor(string $selectionId, int $actorId): AgentSelectionRecord
    {
        $record = $this->findOwnedForActor($selectionId, $actorId);
        if ($record === null) {
            throw new AuthorizationException('Selection is not accessible.');
        }

        return $record;
    }

    /**
     * Возвращает последние выборки владельца по индексу `(created_by, created_at DESC)`.
     *
     * @return list<AgentSelectionRecord>
     */
    public function listRecentForActor(int $actorId, int $limit = 20): array
    {
        if ($actorId <= 0 || $limit <= 0) {
            return [];
        }

        $cappedLimit = min(100, $limit);
        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                id::text AS id,
                created_by,
                query_spec::text AS query_spec,
                subject_refs::text AS subject_refs,
                subjects_count,
                expires_at::text AS expires_at,
                created_at::text AS created_at
            FROM intel_agent_selections
            WHERE created_by = ?
              AND tenant_id IS NULL
            ORDER BY created_at DESC
            LIMIT ?
            SQL, [$actorId, $cappedLimit]);

        $records = [];
        foreach ($rows as $row) {
            $records[] = self::hydrate($row);
        }

        return $records;
    }

    public function deleteOwnedForActor(string $selectionId, int $actorId): bool
    {
        if ($actorId <= 0 || ! Str::isUuid($selectionId)) {
            return false;
        }

        $deleted = DB::connection($this->connection)->delete(<<<'SQL'
            DELETE FROM intel_agent_selections
            WHERE id = ?::uuid
              AND created_by = ?
              AND tenant_id IS NULL
            SQL, [$selectionId, $actorId]);

        return $deleted > 0;
    }

    private static function hydrate(mixed $row): AgentSelectionRecord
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

        $decodedRefs = json_decode(self::reqString($attrs, 'subject_refs'), true, 512, JSON_THROW_ON_ERROR);
        /** @var list<array<string, mixed>> $subjectRefs */
        $subjectRefs = [];
        if (is_array($decodedRefs)) {
            foreach ($decodedRefs as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $typed = [];
                foreach ($entry as $ek => $ev) {
                    $typed[(string) $ek] = $ev;
                }
                $subjectRefs[] = $typed;
            }
        }

        $expiresRaw = self::nullableString($attrs, 'expires_at');

        return new AgentSelectionRecord(
            id: self::reqString($attrs, 'id'),
            createdBy: self::reqInt($attrs, 'created_by'),
            querySpec: $querySpec,
            subjectRefs: $subjectRefs,
            subjectsCount: self::reqInt($attrs, 'subjects_count'),
            expiresAt: $expiresRaw !== null ? CarbonImmutable::parse($expiresRaw, 'UTC')->utc() : null,
            createdAt: CarbonImmutable::parse(self::reqString($attrs, 'created_at'), 'UTC')->utc(),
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
