<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Search;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only репозиторий основной БД `agelto` (`pgsql`) для проекции фактов и двухшаговой
 * проверки прав AzGuard (04.2, S04, S11 §4).
 *
 * Строгий инвариант: НИКАКИХ кросс-БД JOIN с `agelto_intel` — все запросы выполняются
 * исключительно внутри `agelto` и обмениваются с `intel` только списками целочисленных ID.
 */
final readonly class AgeltoFactSourceRepository
{
    public function __construct(
        private string $connection = 'pgsql',
    ) {}

    /**
     * Загружает метаданные закупки и её канонический `epoch_month` (`YYYY-MM-01` UTC).
     *
     * @return array{
     *     procurement_id: int,
     *     platform_id: int,
     *     is_public: bool,
     *     title: string,
     *     region_id: int,
     *     epoch_month: string,
     *     head_generation: int,
     *     source_observed_at: ?string
     * }|null
     */
    public function loadProcurementSnapshot(int $procurementId): ?array
    {
        if ($procurementId <= 0) {
            return null;
        }

        $row = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT
                p.id AS procurement_id,
                p.platform_id,
                COALESCE(pl.is_public, true) AS is_public,
                COALESCE(p.title, '') AS title,
                p.region_code,
                p.head_generation,
                to_char(
                    date_trunc('month', COALESCE(p.published_at, p.first_seen_at, p.created_at) AT TIME ZONE 'UTC'),
                    'YYYY-MM-DD'
                ) AS epoch_month,
                COALESCE(p.source_observed_at, p.published_at, p.created_at)::text AS source_observed_at
            FROM prc_procurements p
            LEFT JOIN prc_platforms pl ON pl.id = p.platform_id
            WHERE p.id = ?
            LIMIT 1
            SQL, [$procurementId]);

        if ($row === null) {
            return null;
        }

        $attrs = self::rowArray($row);
        $epochMonth = self::nullableString($attrs, 'epoch_month')
            ?? CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');

        return [
            'procurement_id' => self::reqInt($attrs, 'procurement_id'),
            'platform_id' => self::reqInt($attrs, 'platform_id'),
            'is_public' => (bool) ($attrs['is_public'] ?? true),
            'title' => self::nullableString($attrs, 'title') ?? '',
            'region_id' => self::parseRegionId(self::nullableString($attrs, 'region_code')),
            'epoch_month' => $epochMonth,
            'head_generation' => max(1, self::nullableInt($attrs, 'head_generation') ?? 1),
            'source_observed_at' => self::nullableString($attrs, 'source_observed_at'),
        ];
    }

    /**
     * Загружает позиции карточки закупки (`prc_items`) с привязкой к `prc_lots` (если указан `lot_id`).
     *
     * @return list<array{
     *     id: int,
     *     procurement_id: int,
     *     lot_id: ?int,
     *     lot_number: ?int,
     *     lot_subject: ?string,
     *     position_number: ?int,
     *     name: string,
     *     characteristics: ?string,
     *     classifier_scheme: ?string,
     *     classifier_code: ?string,
     *     quantity: ?string,
     *     unit: ?string,
     *     unit_price: ?string,
     *     total_cost: ?string
     * }>
     */
    public function loadPurchaseItems(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                i.id,
                i.procurement_id,
                i.lot_id,
                l.lot_number,
                l.subject AS lot_subject,
                i.position_number,
                COALESCE(i.name, '') AS name,
                i.characteristics,
                i.classifier_scheme,
                i.classifier_code,
                i.quantity::text AS quantity,
                i.unit,
                i.unit_price::text AS unit_price,
                i.total_cost::text AS total_cost
            FROM prc_items i
            LEFT JOIN prc_lots l ON l.id = i.lot_id
            WHERE i.procurement_id = ?
            ORDER BY i.position_number ASC NULLS LAST, i.id ASC
            SQL, [$procurementId]);

        $items = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $items[] = [
                'id' => self::reqInt($attrs, 'id'),
                'procurement_id' => self::reqInt($attrs, 'procurement_id'),
                'lot_id' => self::nullableInt($attrs, 'lot_id'),
                'lot_number' => self::nullableInt($attrs, 'lot_number'),
                'lot_subject' => self::nullableString($attrs, 'lot_subject'),
                'position_number' => self::nullableInt($attrs, 'position_number'),
                'name' => self::nullableString($attrs, 'name') ?? '',
                'characteristics' => self::nullableString($attrs, 'characteristics'),
                'classifier_scheme' => self::nullableString($attrs, 'classifier_scheme'),
                'classifier_code' => self::nullableString($attrs, 'classifier_code'),
                'quantity' => self::nullableScalarString($attrs['quantity'] ?? null),
                'unit' => self::nullableString($attrs, 'unit'),
                'unit_price' => self::nullableScalarString($attrs['unit_price'] ?? null),
                'total_cost' => self::nullableScalarString($attrs['total_cost'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * Загружает актуальные основные не-дубль сметы закупки с позициями (`prc_estimate_items`)
     * и ресурсами (`prc_estimate_resources`) без N+1 (компактная проекция S04/S11).
     *
     * @return list<array{
     *     estimate_id: int,
     *     procurement_id: int,
     *     document_id: int,
     *     document_version_id: int,
     *     estimate_number: ?string,
     *     ordinal: int,
     *     items: list<array{
     *         id: int,
     *         row_index: int,
     *         code: ?string,
     *         name: string,
     *         unit: ?string,
     *         quantity: ?string,
     *         resources: list<array{
     *             id: int,
     *             resource_type: string,
     *             code: ?string,
     *             name: string,
     *             unit: ?string,
     *             quantity: ?string
     *         }>
     *     }>
     * }>
     */
    public function loadPrimaryEstimates(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $estimates = Estimate::query()
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->where('prc_estimates.procurement_id', $procurementId)
            ->join('prc_document_versions as v', 'v.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', static function (JoinClause $join): void {
                $join->on('d.id', '=', 'v.document_id')
                    ->on('d.current_version_id', '=', 'v.id');
            })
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
            ->orderBy('prc_estimates.id')
            ->get([
                'prc_estimates.id as estimate_id',
                'prc_estimates.procurement_id',
                'd.id as document_id',
                'prc_estimates.document_version_id',
                'prc_estimates.estimate_number',
                'prc_estimates.ordinal',
            ]);

        if ($estimates->isEmpty()) {
            return [];
        }

        $estimateIds = [];
        foreach ($estimates as $estimate) {
            $estimateIds[] = self::reqInt(['id' => $estimate->getAttribute('estimate_id')], 'id');
        }

        $itemRows = DB::connection($this->connection)->table('prc_estimate_items')
            ->whereIn('estimate_id', $estimateIds)
            ->orderBy('estimate_id')
            ->orderBy('row_index')
            ->orderBy('id')
            ->get(['id', 'estimate_id', 'row_index', 'code', 'name', 'unit', 'quantity']);

        $itemIds = [];
        foreach ($itemRows as $row) {
            $itemIds[] = self::reqInt(self::rowArray($row), 'id');
        }

        $resourcesByItem = [];
        if ($itemIds !== []) {
            $resourceRows = DB::connection($this->connection)->table('prc_estimate_resources')
                ->whereIn('item_id', $itemIds)
                ->orderBy('item_id')
                ->orderBy('id')
                ->get(['id', 'item_id', 'resource_type', 'code', 'name', 'unit', 'quantity']);

            foreach ($resourceRows as $resRow) {
                $res = self::rowArray($resRow);
                $itemId = self::reqInt($res, 'item_id');
                $resourcesByItem[$itemId][] = [
                    'id' => self::reqInt($res, 'id'),
                    'resource_type' => self::nullableString($res, 'resource_type') ?? 'other',
                    'code' => self::nullableString($res, 'code'),
                    'name' => self::nullableString($res, 'name') ?? '',
                    'unit' => self::nullableString($res, 'unit'),
                    'quantity' => self::nullableScalarString($res['quantity'] ?? null),
                ];
            }
        }

        $itemsByEstimate = [];
        foreach ($itemRows as $itemRow) {
            $item = self::rowArray($itemRow);
            $estimateId = self::reqInt($item, 'estimate_id');
            $itemId = self::reqInt($item, 'id');
            $itemsByEstimate[$estimateId][] = [
                'id' => $itemId,
                'row_index' => self::reqInt($item, 'row_index'),
                'code' => self::nullableString($item, 'code'),
                'name' => self::nullableString($item, 'name') ?? '',
                'unit' => self::nullableString($item, 'unit'),
                'quantity' => self::nullableScalarString($item['quantity'] ?? null),
                'resources' => $resourcesByItem[$itemId] ?? [],
            ];
        }

        $result = [];
        foreach ($estimates as $estimate) {
            $estimateId = self::reqInt(['id' => $estimate->getAttribute('estimate_id')], 'id');
            $result[] = [
                'estimate_id' => $estimateId,
                'procurement_id' => self::reqInt(['v' => $estimate->getAttribute('procurement_id')], 'v'),
                'document_id' => self::reqInt(['v' => $estimate->getAttribute('document_id')], 'v'),
                'document_version_id' => self::reqInt(['v' => $estimate->getAttribute('document_version_id')], 'v'),
                'estimate_number' => is_string($estimate->getAttribute('estimate_number')) ? $estimate->getAttribute('estimate_number') : null,
                'ordinal' => self::nullableInt(['v' => $estimate->getAttribute('ordinal')], 'v') ?? 1,
                'items' => $itemsByEstimate[$estimateId] ?? [],
            ];
        }

        return $result;
    }

    /**
     * Шаг 1 двухшаговой авторизации AzGuard (строго в `agelto`): возвращает список видимых
     * пользователю `procurement_id` (с учётом публичной площадки, AzGuard и опционального `lot_id`).
     *
     * @return list<int>
     */
    public function resolveVisibleProcurementIds(
        ?User $actor,
        ?PackageReadScope $scope = null,
        ?int $lotId = null,
    ): array {
        if ($scope !== null) {
            if ($scope->procurements === null) {
                return [];
            }
            $query = (clone $scope->procurements)->publicPlatform();
        } else {
            if (! $actor instanceof User || ! $actor->hasPermission(ProcurementPermission::View)) {
                return [];
            }
            $query = Procurement::query()->publicPlatform();
        }

        if ($lotId !== null) {
            if ($lotId <= 0) {
                return [];
            }

            $query->whereExists(static function (QueryBuilder $sub) use ($lotId): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_lots as l')
                    ->whereColumn('l.procurement_id', 'prc_procurements.id')
                    ->where('l.id', '=', $lotId);
            });
        }

        $ids = [];
        foreach ($query->orderBy('prc_procurements.id')->pluck('prc_procurements.id') as $rawId) {
            if (is_int($rawId) || (is_string($rawId) && ctype_digit($rawId))) {
                $ids[] = (int) $rawId;
            }
        }

        return $ids;
    }

    /**
     * Возвращает актуальные (не удалённые, `current_version_id`, без снятой связи
     * `prc_procurement_documents.removed_at` и без вытесненного/отклонённого extraction-анализа)
     * версии документов закупки, допустимые для проекции синтезов в `intel_searchable_facts`.
     *
     * @return array<int, array{document_id: int, active_synthesis_ids: list<string>}>
     */
    public function resolveLiveSynthesisDocumentVersionIds(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        $docRows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT d.id AS document_id, d.current_version_id
            FROM prc_documents d
            WHERE d.procurement_id = ?
              AND d.current_version_id IS NOT NULL
              AND d.removed_at IS NULL
              AND d.deduplicated_by_document_id IS NULL
              AND d.status <> ?
              AND NOT EXISTS (
                  SELECT 1
                  FROM prc_procurement_documents pd
                  WHERE pd.procurement_id = d.procurement_id
                    AND pd.document_id = d.id
                    AND pd.removed_at IS NOT NULL
              )
            ORDER BY d.id ASC
            SQL, [$procurementId, DocumentStatus::DeduplicatedSibling->value]);

        if ($docRows === []) {
            return [];
        }

        $docIdByVersion = [];
        foreach ($docRows as $row) {
            $attrs = self::rowArray($row);
            $versionId = self::reqInt($attrs, 'current_version_id');
            $docIdByVersion[$versionId] = self::reqInt($attrs, 'document_id');
        }

        $versionIds = array_keys($docIdByVersion);
        $analysisRows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT
                a.document_version_id,
                a.status,
                a.review_status,
                a.superseded_at,
                COALESCE(a.result->>'intel_synthesis_id', a.result->>'synthesis_id') AS intel_synthesis_id
            FROM prc_ai_analyses a
            WHERE a.document_version_id = ANY(?::bigint[])
              AND a.step = ?
            ORDER BY a.id ASC
            SQL, [self::encodePgIntArray($versionIds), AnalysisStep::Extraction->value]);

        $hasExtractionAnalysis = [];
        $activeExtractionByVersion = [];
        /** @var array<int, list<string>> $activeSynthesisIdsByVersion */
        $activeSynthesisIdsByVersion = [];

        foreach ($analysisRows as $analysisRow) {
            $attrs = self::rowArray($analysisRow);
            $vid = self::reqInt($attrs, 'document_version_id');
            $hasExtractionAnalysis[$vid] = true;

            $supersededAt = $attrs['superseded_at'] ?? null;
            $status = self::nullableString($attrs, 'status');
            $reviewStatus = self::nullableString($attrs, 'review_status');
            if (
                $supersededAt === null
                && $status === AnalysisStatus::Succeeded->value
                && $reviewStatus !== ReviewStatus::Rejected->value
            ) {
                $activeExtractionByVersion[$vid] = true;
                $synthId = self::nullableString($attrs, 'intel_synthesis_id');
                if ($synthId !== null && trim($synthId) !== '') {
                    $activeSynthesisIdsByVersion[$vid][] = trim($synthId);
                }
            }
        }

        $live = [];
        foreach ($docIdByVersion as $versionId => $documentId) {
            if (isset($hasExtractionAnalysis[$versionId]) && ! isset($activeExtractionByVersion[$versionId])) {
                continue;
            }

            $synthIds = isset($activeSynthesisIdsByVersion[$versionId])
                ? array_values(array_unique($activeSynthesisIdsByVersion[$versionId]))
                : [];

            $live[$versionId] = [
                'document_id' => $documentId,
                'active_synthesis_ids' => $synthIds,
            ];
        }

        return $live;
    }

    /**
     * Проверяет, остаётся ли `document_version_id` (и опционально конкретный `synthesis_id`)
     * актуальным в основной БД `agelto` для проекции синтеза (защита от гонки v1 после v2).
     */
    public function isDocumentVersionLiveForSynthesis(
        int $procurementId,
        int $documentVersionId,
        ?string $synthesisId = null,
    ): bool {
        if ($procurementId <= 0 || $documentVersionId <= 0) {
            return false;
        }

        $live = $this->resolveLiveSynthesisDocumentVersionIds($procurementId);
        if (! isset($live[$documentVersionId])) {
            return false;
        }

        $activeSynthIds = $live[$documentVersionId]['active_synthesis_ids'];
        if ($synthesisId !== null && $activeSynthIds !== [] && ! in_array($synthesisId, $activeSynthIds, true)) {
            return false;
        }

        return true;
    }

    /**
     * Загружает актуальные `head_generation` видимых закупок в `agelto` для детекции отставания проекции.
     *
     * @param  list<int>  $procurementIds
     * @return array<int, int>
     */
    public function loadProcurementHeadGenerations(array $procurementIds, ?PackageReadScope $scope = null): array
    {
        if ($procurementIds === []) {
            return [];
        }

        $query = $scope !== null && $scope->procurements !== null
            ? (clone $scope->procurements)->publicPlatform()
            : Procurement::query()->publicPlatform();

        $rows = $query
            ->whereIn('prc_procurements.id', $procurementIds)
            ->orderBy('prc_procurements.id')
            ->get(['prc_procurements.id', 'prc_procurements.head_generation']);

        $generations = [];
        foreach ($rows as $row) {
            $id = self::reqInt(['v' => $row->getAttribute('id')], 'v');
            $generations[$id] = max(1, self::nullableInt(['v' => $row->getAttribute('head_generation')], 'v') ?? 1);
        }

        return $generations;
    }

    /**
     * Шаг 3 двухшаговой авторизации AzGuard (строго в `agelto`, без кросс-БД JOIN):
     * перепроверяет `document_version_id` кандидатов, найденных в `agelto_intel`, на актуальность
     * (`current_version_id`, не удалён, публичная площадка) и права `DocumentPermission::View`,
     * `AnalysisPermission::View` и `EstimatePermission::View`.
     *
     * @param  list<int>  $documentVersionIds
     * @return array{
     *     visible_versions: array<int, array{document_id: int, procurement_id: int, title: ?string}>,
     *     analysis_allowed_versions: array<int, true>,
     *     active_synthesis_ids_by_version: array<int, list<string>>,
     *     estimate_allowed_versions: array<int, true>,
     *     stale_versions: array<int, true>
     * }
     */
    public function verifyDocumentBackedVersions(
        array $documentVersionIds,
        ?User $actor,
        ?PackageReadScope $scope = null,
    ): array {
        $cleanIds = [];
        foreach ($documentVersionIds as $id) {
            if ($id > 0) {
                $cleanIds[$id] = $id;
            }
        }

        if ($cleanIds === []) {
            return [
                'visible_versions' => [],
                'analysis_allowed_versions' => [],
                'active_synthesis_ids_by_version' => [],
                'estimate_allowed_versions' => [],
                'stale_versions' => [],
            ];
        }

        $versionIdList = array_values($cleanIds);

        // Доступ к документам: при наличии actor ОБЯЗАТЕЛЬНО право DocumentPermission::View.
        $canViewDocuments = $this->canViewDocuments($actor, $scope);
        if (! $canViewDocuments) {
            return [
                'visible_versions' => [],
                'analysis_allowed_versions' => [],
                'active_synthesis_ids_by_version' => [],
                'estimate_allowed_versions' => [],
                'stale_versions' => [],
            ];
        }

        /** @var Builder<Document> $docQuery */
        $docQuery = $scope !== null && $scope->documents !== null
            ? (clone $scope->documents)
            : Document::query();

        $docRows = $docQuery
            ->publicPlatform()
            ->whereNull('prc_documents.removed_at')
            ->whereNull('prc_documents.deduplicated_by_document_id')
            ->where('prc_documents.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereIn('prc_documents.current_version_id', $versionIdList)
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_documents.procurement_id')
                    ->whereColumn('pd.document_id', 'prc_documents.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->get([
                'prc_documents.id as document_id',
                'prc_documents.procurement_id',
                'prc_documents.current_version_id',
                'prc_documents.title',
            ]);

        $visibleVersions = [];
        foreach ($docRows as $row) {
            $versionId = self::reqInt(['v' => $row->getAttribute('current_version_id')], 'v');
            $visibleVersions[$versionId] = [
                'document_id' => self::reqInt(['v' => $row->getAttribute('document_id')], 'v'),
                'procurement_id' => self::reqInt(['v' => $row->getAttribute('procurement_id')], 'v'),
                'title' => is_string($row->getAttribute('title')) ? $row->getAttribute('title') : null,
            ];
        }

        // Отмечаем версии, которые существуют в доступных документах публичной площадки, но устарели
        // (`current_version_id` сменился или документ удалён), не раскрывая закрытые/чужие площадки.
        $staleVersions = [];
        $missingVersionIds = array_values(array_diff($versionIdList, array_keys($visibleVersions)));
        if ($missingVersionIds !== []) {
            /** @var Builder<Document> $staleDocQuery */
            $staleDocQuery = $scope !== null && $scope->documents !== null
                ? (clone $scope->documents)
                : Document::query();

            $staleRows = $staleDocQuery
                ->publicPlatform()
                ->join('prc_document_versions as v', 'v.document_id', '=', 'prc_documents.id')
                ->whereIn('v.id', $missingVersionIds)
                ->pluck('v.id');

            foreach ($staleRows as $staleVid) {
                if (is_int($staleVid) || (is_string($staleVid) && ctype_digit($staleVid))) {
                    $staleVersions[(int) $staleVid] = true;
                }
            }
        }

        if ($visibleVersions === []) {
            return [
                'visible_versions' => [],
                'analysis_allowed_versions' => [],
                'active_synthesis_ids_by_version' => [],
                'estimate_allowed_versions' => [],
                'stale_versions' => $staleVersions,
            ];
        }

        $liveVersionIds = array_keys($visibleVersions);

        // Проверка доступа к анализам/синтезам (AnalysisPermission::View + актуальность extraction в prc_ai_analyses).
        $analysisAllowedVersions = [];
        /** @var array<int, list<string>> $activeSynthesisIdsByVersion */
        $activeSynthesisIdsByVersion = [];
        if ($this->canViewAnalyses($actor, $scope)) {
            if ($scope !== null && $scope->analyses !== null) {
                $allowedRows = (clone $scope->analyses)
                    ->publicPlatform()
                    ->active()
                    ->where('prc_ai_analyses.step', AnalysisStep::Extraction->value)
                    ->where('prc_ai_analyses.status', AnalysisStatus::Succeeded->value)
                    ->where('prc_ai_analyses.review_status', '!=', ReviewStatus::Rejected->value)
                    ->whereIn('prc_ai_analyses.document_version_id', $liveVersionIds)
                    ->get([
                        'prc_ai_analyses.document_version_id',
                        'prc_ai_analyses.result',
                    ]);

                foreach ($allowedRows as $allowedRow) {
                    $vid = self::reqInt(['v' => $allowedRow->getAttribute('document_version_id')], 'v');
                    $analysisAllowedVersions[$vid] = true;
                    $synthId = self::extractIntelSynthesisId($allowedRow->result?->all());
                    if ($synthId !== null) {
                        $activeSynthesisIdsByVersion[$vid][] = $synthId;
                    }
                }
            } else {
                // Если для версии существуют extraction-записи в prc_ai_analyses, проверяем, что есть активная
                // неотклонённая запись (`superseded_at IS NULL`); если синтез ещё без квитанции prc_ai_analyses,
                // версия уже проверена на current_version_id + DocumentPermission::View + AnalysisPermission::View.
                $analysesByVersion = Analysis::query()
                    ->publicPlatform()
                    ->where('prc_ai_analyses.step', AnalysisStep::Extraction->value)
                    ->whereIn('prc_ai_analyses.document_version_id', $liveVersionIds)
                    ->get([
                        'prc_ai_analyses.document_version_id',
                        'prc_ai_analyses.status',
                        'prc_ai_analyses.review_status',
                        'prc_ai_analyses.superseded_at',
                        'prc_ai_analyses.result',
                    ]);

                $hasAnyExtraction = [];
                $hasActiveValidExtraction = [];
                foreach ($analysesByVersion as $analysisRow) {
                    $vid = self::reqInt(['v' => $analysisRow->getAttribute('document_version_id')], 'v');
                    $hasAnyExtraction[$vid] = true;
                    $statusValue = $analysisRow->getRawOriginal('status');
                    $reviewStatusValue = $analysisRow->getRawOriginal('review_status');
                    if (
                        $analysisRow->superseded_at === null
                        && $statusValue === AnalysisStatus::Succeeded->value
                        && $reviewStatusValue !== ReviewStatus::Rejected->value
                    ) {
                        $hasActiveValidExtraction[$vid] = true;
                        $synthId = self::extractIntelSynthesisId($analysisRow->result?->all());
                        if ($synthId !== null) {
                            $activeSynthesisIdsByVersion[$vid][] = $synthId;
                        }
                    }
                }

                foreach ($liveVersionIds as $vid) {
                    if (! isset($hasAnyExtraction[$vid]) || isset($hasActiveValidExtraction[$vid])) {
                        $analysisAllowedVersions[$vid] = true;
                    } else {
                        $staleVersions[$vid] = true;
                    }
                }
            }
        }

        foreach ($activeSynthesisIdsByVersion as $vid => $ids) {
            $activeSynthesisIdsByVersion[$vid] = array_values(array_unique($ids));
        }

        // Проверка доступа к сметам (DocumentPermission::View + EstimatePermission::View + primary nonDuplicate).
        $estimateAllowedVersions = [];
        if ($this->canViewEstimates($actor, $scope)) {
            /** @var Builder<Estimate> $estQuery */
            $estQuery = $scope !== null && $scope->estimates !== null
                ? (clone $scope->estimates)
                : Estimate::query();

            $estVersionIds = $estQuery
                ->publicPlatform()
                ->primary()
                ->nonDuplicate()
                ->whereIn('prc_estimates.document_version_id', $liveVersionIds)
                ->pluck('prc_estimates.document_version_id');

            foreach ($estVersionIds as $vid) {
                if (is_int($vid) || (is_string($vid) && ctype_digit($vid))) {
                    $estimateAllowedVersions[(int) $vid] = true;
                }
            }
        }

        return [
            'visible_versions' => $visibleVersions,
            'analysis_allowed_versions' => $analysisAllowedVersions,
            'active_synthesis_ids_by_version' => $activeSynthesisIdsByVersion,
            'estimate_allowed_versions' => $estimateAllowedVersions,
            'stale_versions' => $staleVersions,
        ];
    }

    /**
     * Загружает заголовки видимых закупок (строго в `agelto`).
     *
     * @param  list<int>  $procurementIds
     * @return array<int, string>
     */
    public function loadProcurementTitles(array $procurementIds, ?PackageReadScope $scope = null): array
    {
        if ($procurementIds === []) {
            return [];
        }

        $query = $scope !== null && $scope->procurements !== null
            ? (clone $scope->procurements)->publicPlatform()
            : Procurement::query()->publicPlatform();

        $rows = $query
            ->whereIn('prc_procurements.id', $procurementIds)
            ->orderBy('prc_procurements.id')
            ->get(['prc_procurements.id', 'prc_procurements.title']);

        $titles = [];
        foreach ($rows as $row) {
            $id = self::reqInt(['v' => $row->getAttribute('id')], 'v');
            $titles[$id] = is_string($row->getAttribute('title')) ? $row->getAttribute('title') : '';
        }

        return $titles;
    }

    public function canViewDocuments(?User $actor, ?PackageReadScope $scope = null): bool
    {
        if ($actor instanceof User) {
            if (! $actor->hasPermission(DocumentPermission::View)) {
                return false;
            }

            return $scope === null || $scope->documents !== null;
        }

        return $scope !== null && $scope->documents !== null;
    }

    public function canViewAnalyses(?User $actor, ?PackageReadScope $scope = null): bool
    {
        if (! $this->canViewDocuments($actor, $scope)) {
            return false;
        }

        if ($actor instanceof User) {
            if (! $actor->hasPermission(AnalysisPermission::View)) {
                return false;
            }

            return $scope === null || $scope->analyses !== null;
        }

        return $scope !== null && $scope->analyses !== null;
    }

    public function canViewEstimates(?User $actor, ?PackageReadScope $scope = null): bool
    {
        if (! $this->canViewDocuments($actor, $scope)) {
            return false;
        }

        if ($actor instanceof User) {
            if (! $actor->hasPermission(EstimatePermission::View)) {
                return false;
            }

            return $scope === null || $scope->estimates !== null;
        }

        return $scope !== null && $scope->estimates !== null;
    }

    /**
     * @param  array<array-key, mixed>|null  $result
     */
    private static function extractIntelSynthesisId(?array $result): ?string
    {
        if ($result === null) {
            return null;
        }

        $candidate = $result['intel_synthesis_id'] ?? $result['synthesis_id'] ?? null;
        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }

        return null;
    }

    /**
     * @param  list<int>  $values
     */
    private static function encodePgIntArray(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }

    private static function parseRegionId(?string $regionCode): int
    {
        if ($regionCode === null) {
            return 0;
        }

        $digits = (string) preg_replace('/\D+/', '', $regionCode);
        if ($digits === '') {
            return 0;
        }

        $parsed = (int) $digits;

        return $parsed >= 0 && $parsed <= 32767 ? $parsed : 0;
    }

    /**
     * @return array<string, mixed>
     */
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

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function reqInt(array $attrs, string $key): int
    {
        $value = $attrs[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new RuntimeException("Expected integer column '{$key}'.");
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function nullableInt(array $attrs, string $key): ?int
    {
        $value = $attrs[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private static function nullableString(array $attrs, string $key): ?string
    {
        $value = $attrs[$key] ?? null;

        return is_string($value) ? $value : null;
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
