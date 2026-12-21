<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SQL-репозиторий воспроизводимых расчётов агента в `intel.intel_agent_calculations` (06.1b, S06, S11).
 *
 * Гарантии:
 * - пишет и читает ТОЛЬКО `intel.intel_agent_calculations` в `DB::connection('intel')` (0 мутаций в `agelto`);
 * - соблюдает v1-инвариант `tenant_id IS NULL` (закреплён также DB CHECK);
 * - идемпотентный UPSERT (`ON CONFLICT (selection_id, metric_key, metric_version, reproducible_inputs_hash) DO NOTHING`)
 *   возвращает тот же `calculation_id` без дублей при повторных и параллельных вызовах;
 * - жёсткая изоляция владельца: `WHERE id = ? AND created_by = ? AND tenant_id IS NULL`.
 */
final readonly class AgentCalculationRepository
{
    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * Идемпотентно сохраняет или возвращает существующий расчёт по ключу
     * `(selection_id, metric_key, metric_version, reproducible_inputs_hash)`.
     *
     * @param  array<string, mixed>  $resultPayload
     * @param  array<string, mixed>  $contributorsPayload
     */
    public function upsertIdempotent(
        string $selectionId,
        int $createdBy,
        string $metricKey,
        int $metricVersion,
        string $reproducibleInputsHashHex,
        array $resultPayload,
        array $contributorsPayload,
        ?string $calculationId = null,
    ): AgentCalculationRecord {
        if ($createdBy <= 0) {
            throw new InvalidArgumentException('createdBy must be a positive user id.');
        }

        if (! Str::isUuid($selectionId)) {
            throw new InvalidArgumentException('selectionId must be a valid UUID.');
        }

        $cleanKey = trim($metricKey);
        if ($cleanKey === '') {
            throw new InvalidArgumentException('metricKey must be non-empty.');
        }

        if ($metricVersion <= 0) {
            throw new InvalidArgumentException('metricVersion must be a positive integer.');
        }

        $hashHex = strtolower(trim($reproducibleInputsHashHex));
        if (preg_match('/^[0-9a-f]{64}$/D', $hashHex) !== 1) {
            throw new InvalidArgumentException('reproducibleInputsHashHex must be a 64-char hex SHA-256 string (32 bytes).');
        }

        $id = $calculationId ?? (string) Str::uuid7();
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('calculationId must be a valid UUID.');
        }

        $resultJson = json_encode(
            $resultPayload === [] ? (object) [] : $resultPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $contributorsJson = json_encode(
            $contributorsPayload === [] ? (object) [] : $contributorsPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $connection = DB::connection($this->connection);

        $inserted = $connection->selectOne(<<<'SQL'
            INSERT INTO intel_agent_calculations (
                id,
                selection_id,
                created_by,
                tenant_id,
                metric_key,
                metric_version,
                reproducible_inputs_hash,
                result_payload,
                contributors_payload,
                created_at
            ) VALUES (
                ?::uuid,
                ?::uuid,
                ?,
                NULL,
                ?,
                ?,
                decode(?, 'hex'),
                ?::jsonb,
                ?::jsonb,
                clock_timestamp()
            )
            ON CONFLICT (selection_id, metric_key, metric_version, reproducible_inputs_hash)
            DO NOTHING
            RETURNING
                id::text AS id,
                selection_id::text AS selection_id,
                created_by,
                metric_key,
                metric_version,
                encode(reproducible_inputs_hash, 'hex') AS reproducible_inputs_hash_hex,
                result_payload::text AS result_payload,
                contributors_payload::text AS contributors_payload,
                created_at::text AS created_at
            SQL, [
            $id,
            $selectionId,
            $createdBy,
            $cleanKey,
            $metricVersion,
            $hashHex,
            $resultJson,
            $contributorsJson,
        ]);

        if ($inserted !== null) {
            return self::hydrate($inserted);
        }

        $existing = $this->findByKeyForActor(
            selectionId: $selectionId,
            actorId: $createdBy,
            metricKey: $cleanKey,
            metricVersion: $metricVersion,
            reproducibleInputsHashHex: $hashHex,
        );

        if ($existing === null) {
            throw new RuntimeException('Conflict detected on intel_agent_calculations, but existing row could not be loaded for actor.');
        }

        return $existing;
    }

    public function findByKeyForActor(
        string $selectionId,
        int $actorId,
        string $metricKey,
        int $metricVersion,
        string $reproducibleInputsHashHex,
    ): ?AgentCalculationRecord {
        if ($actorId <= 0 || ! Str::isUuid($selectionId) || $metricVersion <= 0) {
            return null;
        }

        $hashHex = strtolower(trim($reproducibleInputsHashHex));
        if (preg_match('/^[0-9a-f]{64}$/D', $hashHex) !== 1) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id::text AS id,
                selection_id::text AS selection_id,
                created_by,
                metric_key,
                metric_version,
                encode(reproducible_inputs_hash, 'hex') AS reproducible_inputs_hash_hex,
                result_payload::text AS result_payload,
                contributors_payload::text AS contributors_payload,
                created_at::text AS created_at
            FROM intel_agent_calculations
            WHERE selection_id = ?::uuid
              AND created_by = ?
              AND metric_key = ?
              AND metric_version = ?
              AND reproducible_inputs_hash = decode(?, 'hex')
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$selectionId, $actorId, trim($metricKey), $metricVersion, $hashHex]);

        return $row === null ? null : self::hydrate($row);
    }

    public function findOwnedForActor(string $calculationId, int $actorId): ?AgentCalculationRecord
    {
        if ($actorId <= 0 || ! Str::isUuid($calculationId)) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                id::text AS id,
                selection_id::text AS selection_id,
                created_by,
                metric_key,
                metric_version,
                encode(reproducible_inputs_hash, 'hex') AS reproducible_inputs_hash_hex,
                result_payload::text AS result_payload,
                contributors_payload::text AS contributors_payload,
                created_at::text AS created_at
            FROM intel_agent_calculations
            WHERE id = ?::uuid
              AND created_by = ?
              AND tenant_id IS NULL
            LIMIT 1
            SQL, [$calculationId, $actorId]);

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @throws AuthorizationException
     */
    public function requireOwnedForActor(string $calculationId, int $actorId): AgentCalculationRecord
    {
        $record = $this->findOwnedForActor($calculationId, $actorId);
        if ($record === null) {
            throw new AuthorizationException('Calculation is not accessible.');
        }

        return $record;
    }

    private static function hydrate(mixed $row): AgentCalculationRecord
    {
        $attrs = self::rowArray($row);

        $decodedResult = json_decode(self::reqString($attrs, 'result_payload'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $resultPayload */
        $resultPayload = [];
        if (is_array($decodedResult)) {
            foreach ($decodedResult as $k => $v) {
                $resultPayload[(string) $k] = $v;
            }
        }

        $decodedContributors = json_decode(self::reqString($attrs, 'contributors_payload'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $contributorsPayload */
        $contributorsPayload = [];
        if (is_array($decodedContributors)) {
            foreach ($decodedContributors as $k => $v) {
                $contributorsPayload[(string) $k] = $v;
            }
        }

        return new AgentCalculationRecord(
            id: self::reqString($attrs, 'id'),
            selectionId: self::reqString($attrs, 'selection_id'),
            createdBy: self::reqInt($attrs, 'created_by'),
            metricKey: self::reqString($attrs, 'metric_key'),
            metricVersion: self::reqInt($attrs, 'metric_version'),
            reproducibleInputsHashHex: strtolower(trim(self::reqString($attrs, 'reproducible_inputs_hash_hex'))),
            resultPayload: $resultPayload,
            contributorsPayload: $contributorsPayload,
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
