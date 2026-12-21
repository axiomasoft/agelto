<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchHitRow;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;

/**
 * Read-only репозиторий загрузки свидетельств (факты, позиции карточки, сметы,
 * синтезы `AnalysisPayloadStore` и фразы обзора) для `EvidenceOperation` (06.1a, S06, S11).
 *
 * Строгие инварианты:
 * - ZERO cross-DB JOIN;
 * - `tenant_id IS NULL`, `redacted_at IS NULL`, `pii_state IN (1, 2)`,
 *   `NOT EXISTS intel_archive_takedowns` на каждом запросе в `agelto_intel`;
 * - исключение удалённых документов и снятых связей `removed_at` в `agelto`.
 *
 * @phpstan-import-type ActiveSynthesisRead from IntelSynthesisRepository
 */
final readonly class AgentEvidenceRepository
{
    public function __construct(
        private IntelSynthesisRepository $syntheses = new IntelSynthesisRepository,
        private string $coreConnection = 'pgsql',
        private string $intelConnection = 'intel',
    ) {}

    public function findFactById(int $factId): ?IntelSearchHitRow
    {
        if ($factId <= 0) {
            return null;
        }

        try {
            $row = DB::connection($this->intelConnection)->selectOne(<<<'SQL'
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
                    f.search_text
                FROM intel_searchable_facts f
                WHERE f.id = ?
                  AND f.tenant_id IS NULL
                  AND f.redacted_at IS NULL
                  AND f.pii_state IN (1, 2)
                  AND NOT EXISTS (
                      SELECT 1
                      FROM intel_archive_takedowns t
                      WHERE t.procurement_id = f.procurement_id
                        AND t.redacted_at IS NOT NULL
                  )
                  AND (
                      f.synthesis_id IS NULL
                      OR EXISTS (
                          SELECT 1
                          FROM intel_document_syntheses s
                          WHERE s.epoch_month = f.epoch_month
                            AND s.id = f.synthesis_id
                            AND s.tenant_id IS NULL
                            AND s.is_active = true
                            AND s.redacted_at IS NULL
                      )
                  )
                LIMIT 1
                SQL, [$factId]);
        } catch (QueryException|PDOException) {
            return null;
        }

        if ($row === null) {
            return null;
        }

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
            foreach ($evidenceDecoded as $k => $v) {
                $evidenceLocator[(string) $k] = $v;
            }
        }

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
            rankScore: 0.0,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     epoch_month: string,
     *     procurement_id: int,
     *     subject_id: int,
     *     level_id: int,
     *     mode_id: int,
     *     sentence_ordinal: int,
     *     synthesis_id: ?string,
     *     text: string,
     *     fact_refs: list<string>,
     *     issue_refs: list<string>
     * }|null
     */
    public function findReviewSentenceById(string $sentenceId): ?array
    {
        if (! Str::isUuid($sentenceId)) {
            return null;
        }

        try {
            $row = DB::connection($this->intelConnection)->selectOne(<<<'SQL'
                SELECT
                    s.id::text AS id,
                    s.epoch_month::text AS epoch_month,
                    s.procurement_id,
                    s.subject_id,
                    s.level_id,
                    s.mode_id,
                    s.sentence_ordinal,
                    s.synthesis_id::text AS synthesis_id,
                    s.text,
                    s.fact_refs::text AS fact_refs_json,
                    s.issue_refs::text AS issue_refs_json
                FROM intel_review_sentences s
                WHERE s.id = ?::uuid
                  AND s.tenant_id IS NULL
                  AND s.redacted_at IS NULL
                  AND s.pii_state IN (1, 2)
                  AND NOT EXISTS (
                      SELECT 1
                      FROM intel_archive_takedowns t
                      WHERE t.procurement_id = s.procurement_id
                        AND t.redacted_at IS NOT NULL
                  )
                  AND (
                      s.synthesis_id IS NULL
                      OR EXISTS (
                          SELECT 1
                          FROM intel_document_syntheses syn
                          WHERE syn.epoch_month = s.epoch_month
                            AND syn.id = s.synthesis_id
                            AND syn.tenant_id IS NULL
                            AND syn.is_active = true
                            AND syn.redacted_at IS NULL
                      )
                  )
                LIMIT 1
                SQL, [$sentenceId]);
        } catch (QueryException|PDOException) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);

        return [
            'id' => self::reqString($attrs, 'id'),
            'epoch_month' => self::reqString($attrs, 'epoch_month'),
            'procurement_id' => self::reqInt($attrs, 'procurement_id'),
            'subject_id' => self::reqInt($attrs, 'subject_id'),
            'level_id' => self::reqInt($attrs, 'level_id'),
            'mode_id' => self::reqInt($attrs, 'mode_id'),
            'sentence_ordinal' => self::reqInt($attrs, 'sentence_ordinal'),
            'synthesis_id' => self::nullableString($attrs, 'synthesis_id'),
            'text' => self::reqString($attrs, 'text'),
            'fact_refs' => self::decodeStringList(self::reqString($attrs, 'fact_refs_json')),
            'issue_refs' => self::decodeStringList(self::reqString($attrs, 'issue_refs_json')),
        ];
    }

    /**
     * Находит активный неотзванный синтез по `synthesis_id` и дочитывает полный проверенный payload
     * через `AnalysisPayloadStore`.
     *
     * @return ActiveSynthesisRead|null
     */
    public function findActiveSynthesisById(string $synthesisId): ?array
    {
        if (! Str::isUuid($synthesisId)) {
            return null;
        }

        try {
            $row = DB::connection($this->intelConnection)->selectOne(<<<'SQL'
                SELECT
                    epoch_month::text AS epoch_month,
                    document_version_id,
                    procurement_id
                FROM intel_document_syntheses
                WHERE id = ?::uuid
                  AND tenant_id IS NULL
                  AND is_active = true
                  AND redacted_at IS NULL
                  AND state <> ?
                  AND pii_state IN (1, 2)
                  AND NOT EXISTS (
                      SELECT 1
                      FROM intel_archive_takedowns t
                      WHERE t.procurement_id = intel_document_syntheses.procurement_id
                        AND t.redacted_at IS NOT NULL
                  )
                LIMIT 1
                SQL, [$synthesisId, SynthesisStateCode::Redacted->value]);
        } catch (QueryException|PDOException) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);
        $epochMonth = self::reqString($attrs, 'epoch_month');
        $versionId = self::reqInt($attrs, 'document_version_id');

        $active = $this->syntheses->findActiveForVersion(
            documentVersionId: $versionId,
            epochMonth: $epochMonth,
            includePayload: true,
        );

        if ($active === null || $active['synthesis_id']->value !== $synthesisId) {
            return null;
        }

        if (! $active['pii_state']->isPublishable() || $active['state'] === SynthesisStateCode::Redacted) {
            return null;
        }

        return $active;
    }

    /**
     * @return ActiveSynthesisRead|null
     */
    public function findActiveSynthesisForVersion(int $documentVersionId, ?string $epochMonth = null): ?array
    {
        if ($documentVersionId <= 0) {
            return null;
        }

        try {
            $active = $this->syntheses->findActiveForVersion(
                documentVersionId: $documentVersionId,
                epochMonth: $epochMonth,
                includePayload: true,
            );
        } catch (QueryException|PDOException) {
            return null;
        }

        if ($active === null || ! $active['pii_state']->isPublishable() || $active['state'] === SynthesisStateCode::Redacted) {
            return null;
        }

        return $active;
    }

    /**
     * @return array{
     *     item_id: int,
     *     procurement_id: int,
     *     lot_id: ?int,
     *     position_number: ?int,
     *     name: string,
     *     characteristics: ?string,
     *     classifier_code: ?string,
     *     quantity: ?string,
     *     unit: ?string,
     *     unit_price: ?string,
     *     total_cost: ?string
     * }|null
     */
    public function findCardItem(int $itemId): ?array
    {
        if ($itemId <= 0) {
            return null;
        }

        $row = DB::connection($this->coreConnection)->selectOne(<<<'SQL'
            SELECT
                id AS item_id,
                procurement_id,
                lot_id,
                position_number,
                COALESCE(name, '') AS name,
                characteristics,
                classifier_code,
                quantity::text AS quantity,
                unit,
                unit_price::text AS unit_price,
                total_cost::text AS total_cost
            FROM prc_items
            WHERE id = ?
            LIMIT 1
            SQL, [$itemId]);

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);

        return [
            'item_id' => self::reqInt($attrs, 'item_id'),
            'procurement_id' => self::reqInt($attrs, 'procurement_id'),
            'lot_id' => self::nullableInt($attrs, 'lot_id'),
            'position_number' => self::nullableInt($attrs, 'position_number'),
            'name' => self::reqString($attrs, 'name'),
            'characteristics' => self::nullableString($attrs, 'characteristics'),
            'classifier_code' => self::nullableString($attrs, 'classifier_code'),
            'quantity' => self::nullableScalarString($attrs['quantity'] ?? null),
            'unit' => self::nullableString($attrs, 'unit'),
            'unit_price' => self::nullableScalarString($attrs['unit_price'] ?? null),
            'total_cost' => self::nullableScalarString($attrs['total_cost'] ?? null),
        ];
    }

    /**
     * Загружает смету строго через `PackageReadScope::estimates`, исключая удалённые документы и снятые связи `removed_at`.
     *
     * @return array{
     *     estimate_id: int,
     *     procurement_id: int,
     *     document_id: int,
     *     document_version_id: int,
     *     estimate_number: ?string,
     *     ordinal: int,
     *     currency: string,
     *     total_amount: ?string,
     *     validation_status: string,
     *     document_title: ?string
     * }|null
     */
    public function findVisibleEstimate(
        int $estimateId,
        PackageReadScope $scope,
        bool $includeDocumentTitle,
    ): ?array {
        if ($estimateId <= 0 || $scope->estimates === null) {
            return null;
        }

        $row = (clone $scope->estimates)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->join('prc_document_versions as dv', 'dv.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', static function (JoinClause $join): void {
                $join->on('d.id', '=', 'dv.document_id')
                    ->on('d.current_version_id', '=', 'dv.id');
            })
            ->where('prc_estimates.id', $estimateId)
            ->whereNull('d.removed_at')
            ->whereNull('d.deduplicated_by_document_id')
            ->where('d.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_estimates.procurement_id')
                    ->whereColumn('pd.document_id', 'd.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->first([
                'prc_estimates.id as estimate_id',
                'prc_estimates.procurement_id',
                'd.id as document_id',
                'prc_estimates.document_version_id',
                'prc_estimates.estimate_number',
                'prc_estimates.ordinal',
                'prc_estimates.currency',
                'prc_estimates.total_amount',
                'prc_estimates.validation_status',
            ]);

        if ($row === null) {
            return null;
        }

        $docId = self::reqInt(['v' => $row->getAttribute('document_id')], 'v');
        $docTitle = null;
        if ($includeDocumentTitle && $scope->documents !== null) {
            $titleVal = (clone $scope->documents)
                ->publicPlatform()
                ->whereNull('prc_documents.removed_at')
                ->whereKey($docId)
                ->value('title');
            $docTitle = is_string($titleVal) ? $titleVal : null;
        }

        $estNum = $row->getAttribute('estimate_number');
        $currency = $row->getAttribute('currency');
        $totalAmount = $row->getAttribute('total_amount');
        $validationStatus = $row->getAttribute('validation_status');

        return [
            'estimate_id' => self::reqInt(['v' => $row->getAttribute('estimate_id')], 'v'),
            'procurement_id' => self::reqInt(['v' => $row->getAttribute('procurement_id')], 'v'),
            'document_id' => $docId,
            'document_version_id' => self::reqInt(['v' => $row->getAttribute('document_version_id')], 'v'),
            'estimate_number' => is_string($estNum) && trim($estNum) !== '' ? trim($estNum) : null,
            'ordinal' => self::nullableInt(['v' => $row->getAttribute('ordinal')], 'v') ?? 1,
            'currency' => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : 'UNKNOWN',
            'total_amount' => is_string($totalAmount) || is_int($totalAmount) || is_float($totalAmount)
                ? (string) $totalAmount
                : null,
            'validation_status' => is_string($validationStatus) ? $validationStatus : 'unknown',
            'document_title' => $includeDocumentTitle ? $docTitle : null,
        ];
    }

    /**
     * Загружает позицию сметы строго через видимую смету (`PackageReadScope::estimates`),
     * исключая удалённые документы и снятые связи `removed_at`.
     *
     * @return array{
     *     estimate_item_id: int,
     *     estimate_id: int,
     *     procurement_id: int,
     *     document_id: int,
     *     document_version_id: int,
     *     row_index: int,
     *     code: ?string,
     *     name: string,
     *     unit: ?string,
     *     quantity: ?string,
     *     estimate_number: ?string,
     *     document_title: ?string
     * }|null
     */
    public function findVisibleEstimateItem(
        int $estimateItemId,
        PackageReadScope $scope,
        bool $includeDocumentTitle,
    ): ?array {
        if ($estimateItemId <= 0 || $scope->estimates === null) {
            return null;
        }

        $itemRow = DB::connection($this->coreConnection)->selectOne(<<<'SQL'
            SELECT
                id AS estimate_item_id,
                estimate_id,
                row_index,
                code,
                COALESCE(name, '') AS name,
                unit,
                quantity::text AS quantity
            FROM prc_estimate_items
            WHERE id = ?
            LIMIT 1
            SQL, [$estimateItemId]);

        if ($itemRow === null) {
            return null;
        }

        $attrs = self::rowArray($itemRow);
        $estimateId = self::reqInt($attrs, 'estimate_id');
        $estimate = $this->findVisibleEstimate($estimateId, $scope, $includeDocumentTitle);
        if ($estimate === null) {
            return null;
        }

        return [
            'estimate_item_id' => self::reqInt($attrs, 'estimate_item_id'),
            'estimate_id' => $estimate['estimate_id'],
            'procurement_id' => $estimate['procurement_id'],
            'document_id' => $estimate['document_id'],
            'document_version_id' => $estimate['document_version_id'],
            'row_index' => self::reqInt($attrs, 'row_index'),
            'code' => self::nullableString($attrs, 'code'),
            'name' => self::reqString($attrs, 'name'),
            'unit' => self::nullableString($attrs, 'unit'),
            'quantity' => self::nullableScalarString($attrs['quantity'] ?? null),
            'estimate_number' => $estimate['estimate_number'],
            'document_title' => $estimate['document_title'],
        ];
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

    private static function nullableScalarString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }
}
