<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Lots;

use App\Enums\Telemetry\LogChannel;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Хранилище профилей лотов в `intel.intel_lot_profiles` (S11 §3 табл. 8).
 *
 * Запись выполняется строго на внешнем подключении `intel` после commit транзакции `pgsql`
 * (`DB::afterCommit`) в режиме fail-open: недоступность `agelto_intel` логируется и
 * учитывается счётчиком отказов, но не срывает `detail`.
 */
final class LotProfileRepository
{
    private static int $writeFailureCount = 0;

    public function __construct(
        private readonly string $connection = 'intel',
    ) {}

    /**
     * Регистрирует fail-open синхронизацию профилей лотов строго после commit текущей транзакции `pgsql`.
     *
     * @param  list<LotProfileInput>  $profiles
     */
    public function scheduleAfterCommit(int $procurementId, array $profiles, bool $pruneStale = true): void
    {
        if ($profiles === []) {
            return;
        }

        DB::afterCommit(function () use ($procurementId, $profiles, $pruneStale): void {
            $this->upsertProfilesFailOpen($procurementId, $profiles, $pruneStale);
        });
    }

    /**
     * Идемпотентный upsert профилей лотов в `intel.intel_lot_profiles` в режиме fail-open.
     *
     * При неизменном `input_signature_hash` PostgreSQL не перезаписывает строку (`updated_at` и `id`
     * остаются нетронутыми).
     *
     * @param  list<LotProfileInput>  $profiles
     */
    public function upsertProfilesFailOpen(int $procurementId, array $profiles, bool $pruneStale = true): bool
    {
        if ($profiles === []) {
            return true;
        }

        try {
            $connection = DB::connection($this->connection);
            $activeExternalKeys = [];

            foreach ($profiles as $profile) {
                $observedLiteral = CarbonImmutable::instance($profile->observedAt)->utc()->format('Y-m-d H:i:s.u+00:00');
                $coverageJson = json_encode($profile->coverage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $summaryJson = json_encode($profile->summaryJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_lot_profiles (
                        id,
                        procurement_id,
                        lot_id,
                        lot_external_key,
                        binding_id,
                        tenant_id,
                        lot_number,
                        title,
                        initial_price,
                        currency,
                        status,
                        okpd2_code,
                        primary_category_term_id,
                        coverage,
                        summary_json,
                        input_signature_hash,
                        observed_at,
                        updated_at
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?)
                    ON CONFLICT (procurement_id, lot_external_key) DO UPDATE SET
                        lot_id = EXCLUDED.lot_id,
                        binding_id = EXCLUDED.binding_id,
                        lot_number = EXCLUDED.lot_number,
                        title = EXCLUDED.title,
                        initial_price = EXCLUDED.initial_price,
                        currency = EXCLUDED.currency,
                        status = EXCLUDED.status,
                        okpd2_code = EXCLUDED.okpd2_code,
                        primary_category_term_id = COALESCE(intel_lot_profiles.primary_category_term_id, EXCLUDED.primary_category_term_id),
                        coverage = EXCLUDED.coverage,
                        summary_json = EXCLUDED.summary_json,
                        input_signature_hash = EXCLUDED.input_signature_hash,
                        observed_at = EXCLUDED.observed_at,
                        updated_at = EXCLUDED.updated_at
                    WHERE intel_lot_profiles.input_signature_hash IS DISTINCT FROM EXCLUDED.input_signature_hash
                    SQL, [
                    (string) Str::uuid7(),
                    $profile->procurementId,
                    $profile->lotId,
                    $profile->lotExternalKey,
                    $profile->binding->value,
                    $profile->tenantId,
                    $profile->lotNumber,
                    $profile->title,
                    $profile->initialPrice,
                    $profile->currency,
                    $profile->status,
                    $profile->okpd2Code,
                    $profile->primaryCategoryTermId,
                    $coverageJson,
                    $summaryJson,
                    $profile->inputSignatureHash,
                    $observedLiteral,
                    $observedLiteral,
                ]);

                $activeExternalKeys[] = $profile->lotExternalKey;
            }

            if ($pruneStale) {
                $placeholders = implode(', ', array_fill(0, count($activeExternalKeys), '?'));
                $connection->delete(
                    "DELETE FROM intel_lot_profiles WHERE procurement_id = ? AND tenant_id IS NULL AND lot_external_key NOT IN ({$placeholders})",
                    [$procurementId, ...$activeExternalKeys],
                );
            }

            return true;
        } catch (\Throwable $failure) {
            self::$writeFailureCount++;
            $this->logWriteFailure($procurementId, count($profiles), $failure);

            return false;
        }
    }

    /**
     * Обновляет сводные профили лотов закупки в `intel.intel_lot_profiles` данными из `PackageReview` (05.3).
     *
     * Сохраняет существующие поля карточки лота (`title`, `initial_price`, `currency`, `status`,
     * `okpd2_code`, `primary_category_term_id`), объединяет `coverage` и записывает сводный блок
     * `summary_json['package_review']`. При отсутствии строки создаёт профиль с соблюдением CHECK-ограничений.
     *
     * @param  list<LotProfileReviewUpdate>  $updates
     * @return int число созданных или обновлённых профилей лотов
     */
    public function updateFromPackageReview(int $procurementId, array $updates): int
    {
        if ($procurementId <= 0 || $updates === []) {
            return 0;
        }

        $connection = DB::connection($this->connection);

        return $connection->transaction(function () use ($connection, $procurementId, $updates): int {
            $touched = 0;

            foreach ($updates as $update) {
                if ($update->procurementId !== $procurementId) {
                    continue;
                }

                $existing = $connection->selectOne(<<<'SQL'
                    SELECT
                        id,
                        lot_id,
                        binding_id,
                        lot_number,
                        title,
                        initial_price::text AS initial_price,
                        currency,
                        status,
                        okpd2_code,
                        primary_category_term_id,
                        coverage::text AS coverage,
                        summary_json::text AS summary_json,
                        input_signature_hash
                    FROM intel_lot_profiles
                    WHERE procurement_id = ?
                      AND lot_external_key = ?
                      AND tenant_id IS NULL
                    FOR UPDATE
                    SQL, [$procurementId, $update->lotExternalKey]);

                $observedLiteral = CarbonImmutable::instance($update->observedAt)->utc()->format('Y-m-d H:i:s.u+00:00');

                if ($existing !== null && is_object($existing)) {
                    $attrs = get_object_vars($existing);
                    $existingCoverage = is_string($attrs['coverage'] ?? null)
                        ? json_decode($attrs['coverage'], true, 512, JSON_THROW_ON_ERROR)
                        : [];
                    $existingSummary = is_string($attrs['summary_json'] ?? null)
                        ? json_decode($attrs['summary_json'], true, 512, JSON_THROW_ON_ERROR)
                        : [];

                    /** @var array<string, mixed> $mergedCoverage */
                    $mergedCoverage = is_array($existingCoverage) ? array_merge($existingCoverage, $update->coveragePatch) : $update->coveragePatch;
                    /** @var array<string, mixed> $mergedSummary */
                    $mergedSummary = is_array($existingSummary) ? $existingSummary : [];
                    $mergedSummary['package_review'] = $update->packageReviewSummary;

                    $recomputedInput = new LotProfileInput(
                        procurementId: $procurementId,
                        lotId: self::nullableIntValue($attrs['lot_id'] ?? null),
                        lotExternalKey: $update->lotExternalKey,
                        binding: LotProfileBindingCode::from(self::requireIntValue($attrs['binding_id'] ?? null, 'binding_id')),
                        lotNumber: self::nullableIntValue($attrs['lot_number'] ?? null),
                        title: is_string($attrs['title'] ?? null) ? $attrs['title'] : null,
                        initialPrice: is_string($attrs['initial_price'] ?? null) ? $attrs['initial_price'] : null,
                        currency: is_string($attrs['currency'] ?? null) ? $attrs['currency'] : null,
                        status: is_string($attrs['status'] ?? null) ? $attrs['status'] : null,
                        okpd2Code: is_string($attrs['okpd2_code'] ?? null) ? $attrs['okpd2_code'] : null,
                        observedAt: $update->observedAt,
                        coverage: $mergedCoverage,
                        summaryJson: $mergedSummary,
                        primaryCategoryTermId: self::nullableIntValue($attrs['primary_category_term_id'] ?? null),
                        tenantId: null,
                    );

                    $coverageJson = json_encode($mergedCoverage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $summaryJson = json_encode($mergedSummary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    $affected = $connection->update(<<<'SQL'
                        UPDATE intel_lot_profiles
                        SET coverage = ?::jsonb,
                            summary_json = ?::jsonb,
                            input_signature_hash = ?,
                            observed_at = ?::timestamptz,
                            updated_at = ?::timestamptz
                        WHERE procurement_id = ?
                          AND lot_external_key = ?
                          AND tenant_id IS NULL
                          AND input_signature_hash IS DISTINCT FROM ?
                        SQL, [
                        $coverageJson,
                        $summaryJson,
                        $recomputedInput->inputSignatureHash,
                        $observedLiteral,
                        $observedLiteral,
                        $procurementId,
                        $update->lotExternalKey,
                        $recomputedInput->inputSignatureHash,
                    ]);

                    $touched += $affected;

                    continue;
                }

                $newSummary = ['package_review' => $update->packageReviewSummary];
                $newProfile = new LotProfileInput(
                    procurementId: $procurementId,
                    lotId: $update->lotId,
                    lotExternalKey: $update->lotExternalKey,
                    binding: $update->binding,
                    lotNumber: $update->lotNumber,
                    title: $update->title,
                    initialPrice: $update->initialPrice,
                    currency: $update->currency,
                    status: $update->status,
                    okpd2Code: $update->okpd2Code,
                    observedAt: $update->observedAt,
                    coverage: $update->coveragePatch,
                    summaryJson: $newSummary,
                    primaryCategoryTermId: null,
                    tenantId: null,
                );

                $coverageJson = json_encode($newProfile->coverage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $summaryJson = json_encode($newProfile->summaryJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $inserted = $connection->affectingStatement(<<<'SQL'
                    INSERT INTO intel_lot_profiles (
                        id,
                        procurement_id,
                        lot_id,
                        lot_external_key,
                        binding_id,
                        tenant_id,
                        lot_number,
                        title,
                        initial_price,
                        currency,
                        status,
                        okpd2_code,
                        primary_category_term_id,
                        coverage,
                        summary_json,
                        input_signature_hash,
                        observed_at,
                        updated_at
                    )
                    VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, NULL, ?::jsonb, ?::jsonb, ?, ?::timestamptz, ?::timestamptz)
                    ON CONFLICT (procurement_id, lot_external_key) DO UPDATE SET
                        coverage = EXCLUDED.coverage,
                        summary_json = EXCLUDED.summary_json,
                        input_signature_hash = EXCLUDED.input_signature_hash,
                        observed_at = EXCLUDED.observed_at,
                        updated_at = EXCLUDED.updated_at
                    WHERE intel_lot_profiles.input_signature_hash IS DISTINCT FROM EXCLUDED.input_signature_hash
                    SQL, [
                    (string) Str::uuid7(),
                    $newProfile->procurementId,
                    $newProfile->lotId,
                    $newProfile->lotExternalKey,
                    $newProfile->binding->value,
                    $newProfile->lotNumber,
                    $newProfile->title,
                    $newProfile->initialPrice,
                    $newProfile->currency,
                    $newProfile->status,
                    $newProfile->okpd2Code,
                    $coverageJson,
                    $summaryJson,
                    $newProfile->inputSignatureHash,
                    $observedLiteral,
                    $observedLiteral,
                ]);

                $touched += $inserted;
            }

            return $touched;
        });
    }

    /**
     * Читает профили лотов закупки с соблюдением инварианта v1 `tenant_id IS NULL`.
     *
     * @return list<array<string, mixed>>
     */
    public function findForProcurement(int $procurementId): array
    {
        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                id,
                procurement_id,
                lot_id,
                lot_external_key,
                binding_id,
                tenant_id,
                lot_number,
                title,
                initial_price,
                currency,
                status,
                okpd2_code,
                primary_category_term_id,
                coverage,
                summary_json,
                input_signature_hash,
                observed_at,
                updated_at
            FROM intel_lot_profiles
            WHERE procurement_id = ?
              AND tenant_id IS NULL
            ORDER BY lot_number ASC NULLS FIRST, lot_external_key ASC
            SQL, [$procurementId]);

        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $mapped = [];
            foreach (get_object_vars($row) as $key => $value) {
                $mapped[(string) $key] = $value;
            }
            $result[] = $mapped;
        }

        return $result;
    }

    public static function writeFailureCount(): int
    {
        return self::$writeFailureCount;
    }

    public static function resetWriteFailureCount(): void
    {
        self::$writeFailureCount = 0;
    }

    private function logWriteFailure(int $procurementId, int $profileCount, \Throwable $failure): void
    {
        $context = [
            'connection' => $this->connection,
            'procurement_id' => $procurementId,
            'profile_count' => $profileCount,
            'exception' => $failure::class,
        ];

        $sqlState = $this->extractSqlState($failure);
        if ($sqlState !== null) {
            $context['sqlstate'] = $sqlState;
        }

        try {
            LogChannel::Procurement->warning('intel.lot_profiles.write_failed', $context);
        } catch (\Throwable) {
            // Fail-open telemetry must never break the committed pgsql flow.
        }
    }

    private function extractSqlState(\Throwable $failure): ?string
    {
        if ($failure instanceof QueryException) {
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && strlen($state) === 5) {
                return $state;
            }
        }
        if ($failure instanceof \PDOException) {
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && strlen($state) === 5) {
                return $state;
            }
        }

        return null;
    }

    private static function requireIntValue(mixed $value, string $column): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new \RuntimeException("Expected integer column '{$column}' in intel_lot_profiles.");
    }

    private static function nullableIntValue(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
