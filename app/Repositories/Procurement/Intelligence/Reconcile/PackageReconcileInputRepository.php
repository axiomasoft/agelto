<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Reconcile;

use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only репозиторий входов сверки `PackageReconcileService` (05.3, S05, S11 §4).
 *
 * Строго разделяет запросы к `pgsql` (`agelto`) и `intel` (`agelto_intel`):
 * никаких cross-DB JOIN, обязательный предикат `tenant_id IS NULL` в `intel`
 * и строгая фильтрация отозванных по 152-ФЗ версий документов.
 *
 * @phpstan-import-type ActiveSynthesisRead from IntelSynthesisRepository
 */
final readonly class PackageReconcileInputRepository
{
    public function __construct(
        private IntelSynthesisRepository $syntheses = new IntelSynthesisRepository,
        private string $coreConnection = 'pgsql',
        private string $intelConnection = 'intel',
    ) {}

    /**
     * Системная область видимости смет для фоновой пересборки `PackageReview` без HTTP-сессии.
     *
     * @return Builder<Estimate>
     */
    public function systemEstimateScope(): Builder
    {
        return Estimate::query();
    }

    /**
     * Системная область видимости документов для фоновой пересборки `PackageReview` без HTTP-сессии.
     *
     * @return Builder<Document>
     */
    public function systemDocumentScope(): Builder
    {
        return Document::query();
    }

    /**
     * Загружает явные лоты закупки из `agelto.prc_lots`.
     *
     * @return list<array{
     *     id: int,
     *     procurement_id: int,
     *     lot_number: int,
     *     lot_guid: ?string,
     *     subject: ?string,
     *     initial_price: ?string,
     *     currency: ?string,
     *     status: ?string,
     *     okpd2_code: ?string
     * }>
     */
    public function loadLotsForProcurement(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $rows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT
                id,
                procurement_id,
                lot_number,
                lot_guid,
                subject,
                initial_price::text AS initial_price,
                currency,
                status,
                okpd2_code
            FROM prc_lots
            WHERE procurement_id = ?
            ORDER BY lot_number ASC, id ASC
            SQL, [$procurementId]);

        $lots = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $lots[] = [
                'id' => self::reqInt($attrs, 'id'),
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'lot_number' => self::reqInt($attrs, 'lot_number'),
                'lot_guid' => self::nullableString($attrs, 'lot_guid'),
                'subject' => self::nullableString($attrs, 'subject'),
                'initial_price' => self::nullableScalarString($attrs['initial_price'] ?? null),
                'currency' => self::nullableString($attrs, 'currency'),
                'status' => self::nullableString($attrs, 'status'),
                'okpd2_code' => self::nullableString($attrs, 'okpd2_code'),
            ];
        }

        return $lots;
    }

    /**
     * Загружает актуальные не-удалённые документы закупки и их текущие версии (`agelto`).
     *
     * @return list<array{
     *     document_id: int,
     *     document_version_id: int,
     *     title: ?string,
     *     extension: ?string,
     *     content_hash: ?string
     * }>
     */
    public function loadActiveDocumentsForProcurement(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $rows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT
                d.id AS document_id,
                d.current_version_id AS document_version_id,
                d.title,
                d.extension,
                encode(v.content_hash, 'hex') AS content_hash
            FROM prc_documents d
            JOIN prc_document_versions v ON v.id = d.current_version_id
            WHERE d.procurement_id = ?
              AND d.removed_at IS NULL
              AND d.current_version_id IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM prc_procurement_documents pd
                  WHERE pd.procurement_id = ?
                    AND pd.document_id = d.id
                    AND pd.removed_at IS NOT NULL
              )
            ORDER BY d.id ASC
            SQL, [$procurementId, $procurementId]);

        $docs = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $hash = self::nullableString($attrs, 'content_hash');
            $docs[] = [
                'document_id' => self::reqInt($attrs, 'document_id'),
                'document_version_id' => self::reqInt($attrs, 'document_version_id'),
                'title' => self::nullableString($attrs, 'title'),
                'extension' => self::nullableString($attrs, 'extension'),
                'content_hash' => $hash !== null ? strtolower(trim($hash)) : null,
            ];
        }

        return $docs;
    }

    /**
     * Возвращает множество `document_version_id` закупки, отозванных по 152-ФЗ
     * (`redacted_at IS NOT NULL OR state = 4` в `intel.intel_document_syntheses`).
     *
     * @return array<int, true>
     */
    public function loadRedactedDocumentVersionIds(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
            SELECT DISTINCT document_version_id
            FROM intel_document_syntheses
            WHERE procurement_id = ?
              AND tenant_id IS NULL
              AND (redacted_at IS NOT NULL OR state = ?)
            SQL, [$procurementId, SynthesisStateCode::Redacted->value]);

        $blocked = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $blocked[self::reqInt($attrs, 'document_version_id')] = true;
        }

        return $blocked;
    }

    /**
     * Загружает все активные, не отозванные синтезы документов закупки из `agelto_intel`
     * по списку актуальных `document_version_id`.
     *
     * @param  list<int>  $documentVersionIds
     * @param  array<int, true>  $redactedVersionIds
     * @return list<ActiveSynthesisRead>
     */
    public function loadActiveSynthesesForVersions(
        array $documentVersionIds,
        array $redactedVersionIds = [],
    ): array {
        $result = [];
        $seen = [];

        foreach ($documentVersionIds as $versionId) {
            if ($versionId <= 0 || isset($seen[$versionId]) || isset($redactedVersionIds[$versionId])) {
                continue;
            }
            $seen[$versionId] = true;

            $active = $this->syntheses->findActiveForVersion(
                documentVersionId: $versionId,
                includePayload: true,
            );
            if ($active === null || ! $active['pii_state']->isPublishable()) {
                continue;
            }
            if ($active['state'] === SynthesisStateCode::Redacted) {
                continue;
            }

            $result[] = $active;
        }

        return $result;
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
    private static function nullableString(array $attrs, string $key): ?string
    {
        $val = $attrs[$key] ?? null;

        return is_string($val) ? $val : null;
    }

    private static function nullableScalarString(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        if (is_string($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }

        return null;
    }
}
