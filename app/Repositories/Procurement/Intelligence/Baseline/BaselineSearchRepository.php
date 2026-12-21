<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Baseline;

use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchHit;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchMode;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchQuery;
use App\Dto\Procurement\Intelligence\Baseline\BaselineSearchResult;
use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Контрольный read-only поиск вариантов А / Б1 / Б2 поверх таблиц `agelto` (01.3, S04).
 *
 * Инварианты:
 * - Вариант А: только `prc_procurements.title` (неподдерживаемый фильтр скрининга → пустой ответ с `unsupportedFilter = true`).
 * - Вариант Б1: А (когда нет screening-only фильтров) UNION активный v2-скрининг (`activeScreening()` +
 *   `(result ->> 'schema_version') = '2'` под partial GIN/btree индексы PostgreSQL), пересечённый с
 *   актуальным видимым составом пакета 01.1.
 * - Вариант Б2: Б1 UNION позиции действующих основных не-дубль смет (`prc_estimate_items.name`).
 * - Группировка по `procurement_id` выполняется ДО `LIMIT`/`OFFSET` с детерминированным tie-breaker
 *   `ORDER BY procurement_id ASC`.
 * - Пустой запрос НЕ отменяет `activeScreening()` и не возвращает всю таблицу.
 * - Ни одно совпадение не помечается как подтверждённая обязательная поставка (`is_confirmed_requirement = false`).
 */
final readonly class BaselineSearchRepository
{
    /**
     * @throws AuthorizationException
     */
    public function search(PackageReadScope $scope, BaselineSearchQuery $query): BaselineSearchResult
    {
        $startedAt = hrtime(true);

        if ($scope->tenantId !== null) {
            throw new InvalidArgumentException('v1 baseline search invariant violated: tenant_id must be NULL.');
        }

        if ($scope->procurements === null) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $search = $query->normalizedSearch();
        $tag = $query->normalizedTag();
        $documentType = $query->documentType;
        $hasScreeningOnlyFilter = $query->hasScreeningOnlyFilters();

        if ($query->mode === BaselineSearchMode::A && $hasScreeningOnlyFilter) {
            return $this->emptyResult($query, $startedAt, unsupportedFilter: true);
        }

        if ($search === '' && ! $hasScreeningOnlyFilter) {
            return $this->emptyResult($query, $startedAt);
        }

        $includeCardTitles = $search !== '' && ! $hasScreeningOnlyFilter;
        $includeScreening = $query->mode !== BaselineSearchMode::A
            && $scope->analyses !== null
            && $scope->documents !== null;
        $includeEstimateItems = $query->mode === BaselineSearchMode::B2
            && $search !== ''
            && ! $hasScreeningOnlyFilter
            && $scope->estimates !== null
            && $scope->documents !== null;

        /** @var array<int, int> $matchedIdSet */
        $matchedIdSet = [];

        if ($includeCardTitles) {
            foreach ($this->findTitleMatchProcurementIds($scope->procurements, $search) as $id) {
                $matchedIdSet[$id] = $id;
            }
        }

        if ($includeScreening) {
            /** @var Builder<Analysis> $analysesScope */
            $analysesScope = $scope->analyses;
            /** @var Builder<Document> $documentsScope */
            $documentsScope = $scope->documents;

            foreach ($this->findScreeningMatchProcurementIds(
                procurementsScope: $scope->procurements,
                documentsScope: $documentsScope,
                analysesScope: $analysesScope,
                search: $search,
                tag: $tag,
                documentType: $documentType?->value,
            ) as $id) {
                $matchedIdSet[$id] = $id;
            }
        }

        if ($includeEstimateItems) {
            /** @var Builder<Estimate> $estimatesScope */
            $estimatesScope = $scope->estimates;
            /** @var Builder<Document> $documentsScope */
            $documentsScope = $scope->documents;

            foreach ($this->findEstimateItemMatchProcurementIds(
                procurementsScope: $scope->procurements,
                documentsScope: $documentsScope,
                estimatesScope: $estimatesScope,
                search: $search,
            ) as $id) {
                $matchedIdSet[$id] = $id;
            }
        }

        if ($matchedIdSet === []) {
            return $this->emptyResult($query, $startedAt);
        }

        // Детерминированный порядок по procurement_id (группировка ДО LIMIT/OFFSET).
        ksort($matchedIdSet, SORT_NUMERIC);
        $allProcurementIds = array_values($matchedIdSet);
        $total = count($allProcurementIds);
        $topFiveIds = array_slice($allProcurementIds, 0, 5);

        $offset = ($query->page - 1) * $query->perPage;
        $pageProcurementIds = array_slice($allProcurementIds, $offset, $query->perPage);

        if ($pageProcurementIds === []) {
            return new BaselineSearchResult(
                mode: $query->mode,
                total: $total,
                page: $query->page,
                perPage: $query->perPage,
                allProcurementIds: $allProcurementIds,
                topFiveProcurementIds: $topFiveIds,
                hits: [],
                elapsedMs: $this->elapsedMs($startedAt),
            );
        }

        $procurementsById = $this->loadProcurementTitles($scope->procurements, $pageProcurementIds);

        /** @var array<int, list<array{source: string, field: string, match_kind: string, document_id: ?int, version_id: ?int, analysis_id: ?int, estimate_id: ?int, estimate_item_id: ?int, detail: ?string, is_confirmed_requirement: bool}>> $reasonsByProcurement */
        $reasonsByProcurement = [];
        foreach ($pageProcurementIds as $procurementId) {
            $reasonsByProcurement[$procurementId] = [];
        }

        if ($includeCardTitles) {
            foreach ($this->loadTitleReasons($scope->procurements, $pageProcurementIds, $search) as $row) {
                $reasonsByProcurement[$row['procurement_id']][] = $row['reason'];
            }
        }

        if ($includeScreening) {
            /** @var Builder<Analysis> $analysesScope */
            $analysesScope = $scope->analyses;
            /** @var Builder<Document> $documentsScope */
            $documentsScope = $scope->documents;

            foreach ($this->loadScreeningReasons(
                procurementsScope: $scope->procurements,
                documentsScope: $documentsScope,
                analysesScope: $analysesScope,
                procurementIds: $pageProcurementIds,
                search: $search,
                tag: $tag,
                documentType: $documentType?->value,
            ) as $row) {
                $reasonsByProcurement[$row['procurement_id']][] = $row['reason'];
            }
        }

        if ($includeEstimateItems) {
            /** @var Builder<Estimate> $estimatesScope */
            $estimatesScope = $scope->estimates;
            /** @var Builder<Document> $documentsScope */
            $documentsScope = $scope->documents;

            foreach ($this->loadEstimateItemReasons(
                procurementsScope: $scope->procurements,
                documentsScope: $documentsScope,
                estimatesScope: $estimatesScope,
                procurementIds: $pageProcurementIds,
                search: $search,
            ) as $row) {
                $reasonsByProcurement[$row['procurement_id']][] = $row['reason'];
            }
        }

        $hits = [];
        foreach ($pageProcurementIds as $procurementId) {
            if (! isset($procurementsById[$procurementId])) {
                continue;
            }

            $hits[] = new BaselineSearchHit(
                procurementId: $procurementId,
                title: $procurementsById[$procurementId],
                reasons: $reasonsByProcurement[$procurementId] ?? [],
            );
        }

        return new BaselineSearchResult(
            mode: $query->mode,
            total: $total,
            page: $query->page,
            perPage: $query->perPage,
            allProcurementIds: $allProcurementIds,
            topFiveProcurementIds: $topFiveIds,
            hits: $hits,
            elapsedMs: $this->elapsedMs($startedAt),
        );
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @return list<int>
     */
    private function findTitleMatchProcurementIds(Builder $procurementsScope, string $search): array
    {
        $rows = (clone $procurementsScope)
            ->publicPlatform()
            ->whereRaw(
                "to_tsvector('russian', coalesce(prc_procurements.title, '')) @@ websearch_to_tsquery('russian', ?)",
                [$search],
            )
            ->select('prc_procurements.id')
            ->groupBy('prc_procurements.id')
            ->orderBy('prc_procurements.id')
            ->get();

        return $this->extractIds($rows, 'id');
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  Builder<Document>  $documentsScope
     * @param  Builder<Analysis>  $analysesScope
     * @return list<int>
     */
    private function findScreeningMatchProcurementIds(
        Builder $procurementsScope,
        Builder $documentsScope,
        Builder $analysesScope,
        string $search,
        ?string $tag,
        ?string $documentType,
    ): array {
        $liveDocs = $this->liveCurrentDocumentsQuery($procurementsScope, $documentsScope);

        $rows = $this->buildScreeningBaseQuery($analysesScope, $search, $tag, $documentType)
            ->joinSub($liveDocs, 'live_docs', static function (JoinClause $join): void {
                $join->on('live_docs.current_version_id', '=', 'prc_ai_analyses.document_version_id');
            })
            ->select('live_docs.procurement_id')
            ->groupBy('live_docs.procurement_id')
            ->orderBy('live_docs.procurement_id')
            ->get();

        return $this->extractIds($rows, 'procurement_id');
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  Builder<Document>  $documentsScope
     * @param  Builder<Estimate>  $estimatesScope
     * @return list<int>
     */
    private function findEstimateItemMatchProcurementIds(
        Builder $procurementsScope,
        Builder $documentsScope,
        Builder $estimatesScope,
        string $search,
    ): array {
        $liveDocs = $this->liveCurrentDocumentsQuery($procurementsScope, $documentsScope);

        $rows = (clone $estimatesScope)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->joinSub($liveDocs, 'live_docs', static function (JoinClause $join): void {
                $join->on('live_docs.current_version_id', '=', 'prc_estimates.document_version_id')
                    ->on('live_docs.procurement_id', '=', 'prc_estimates.procurement_id')
                    ->on('live_docs.platform_id', '=', 'prc_estimates.platform_id');
            })
            ->join('prc_estimate_items', 'prc_estimate_items.estimate_id', '=', 'prc_estimates.id')
            ->whereRaw(
                "to_tsvector('russian', coalesce(prc_estimate_items.name, '')) @@ websearch_to_tsquery('russian', ?)",
                [$search],
            )
            ->select('live_docs.procurement_id')
            ->groupBy('live_docs.procurement_id')
            ->orderBy('live_docs.procurement_id')
            ->get();

        return $this->extractIds($rows, 'procurement_id');
    }

    /**
     * Строит базовый запрос к активному v2-скринингу с явным `activeScreening()` и
     * `(result ->> 'schema_version') = '2'` (соответствует partial GIN/btree индексам PG).
     *
     * @param  Builder<Analysis>  $analysesScope
     * @return Builder<Analysis>
     */
    private function buildScreeningBaseQuery(
        Builder $analysesScope,
        string $search,
        ?string $tag,
        ?string $documentType,
    ): Builder {
        $query = (clone $analysesScope)
            ->publicPlatform()
            ->activeScreening()
            ->whereRaw("(prc_ai_analyses.result ->> 'schema_version') = '2'")
            ->where('prc_ai_analyses.status', AnalysisStatus::Succeeded->value)
            ->where('prc_ai_analyses.review_status', '!=', ReviewStatus::Rejected->value);

        if ($search !== '') {
            $query->withScreeningSearch($search);
        }

        if ($tag !== null && $tag !== '') {
            $query->withScreeningTag($tag);
        }

        if ($documentType !== null) {
            $query->where('prc_ai_analyses.document_type', $documentType);
        }

        return $query;
    }

    /**
     * Подзапрос актуальных видимых документов с живыми текущими версиями (контракт 01.1).
     *
     * @param  Builder<Procurement>  $procurementsScope
     * @param  Builder<Document>  $documentsScope
     * @param  list<int>|null  $procurementIds
     */
    private function liveCurrentDocumentsQuery(
        Builder $procurementsScope,
        Builder $documentsScope,
        ?array $procurementIds = null,
    ): QueryBuilder {
        $visibleProcurements = (clone $procurementsScope)
            ->publicPlatform()
            ->select(['prc_procurements.id', 'prc_procurements.platform_id']);

        if ($procurementIds !== null) {
            $visibleProcurements->whereIn('prc_procurements.id', $procurementIds);
        }

        $scopedDocs = (clone $documentsScope)
            ->publicPlatform()
            ->whereNull('prc_documents.removed_at')
            ->whereNull('prc_documents.deduplicated_by_document_id')
            ->where('prc_documents.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereNotNull('prc_documents.current_version_id')
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_documents.procurement_id')
                    ->whereColumn('pd.document_id', 'prc_documents.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->select([
                'prc_documents.id',
                'prc_documents.procurement_id',
                'prc_documents.platform_id',
                'prc_documents.current_version_id',
                'prc_documents.parent_document_id',
            ])
            ->toBase();

        $scopedSql = $scopedDocs->toSql();
        $scopedBindings = $scopedDocs->getBindings();

        $query = (clone $documentsScope)
            ->publicPlatform()
            ->joinSub($visibleProcurements, 'vis_proc', static function (JoinClause $join): void {
                $join->on('vis_proc.id', '=', 'prc_documents.procurement_id')
                    ->on('vis_proc.platform_id', '=', 'prc_documents.platform_id');
            })
            ->whereNull('prc_documents.removed_at')
            ->whereNull('prc_documents.deduplicated_by_document_id')
            ->where('prc_documents.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereNotNull('prc_documents.current_version_id')
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_documents.procurement_id')
                    ->whereColumn('pd.document_id', 'prc_documents.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->whereRaw(
                new Expression(
                    <<<SQL
                    (
                        prc_documents.parent_document_id IS NULL
                        OR EXISTS (
                            WITH RECURSIVE scoped_docs AS ({$scopedSql}),
                            valid_chain AS (
                                SELECT
                                    d.id,
                                    d.procurement_id,
                                    d.platform_id,
                                    d.current_version_id,
                                    0 AS depth,
                                    ARRAY[d.id] AS path
                                FROM scoped_docs d
                                WHERE d.parent_document_id IS NULL
                                UNION ALL
                                SELECT
                                    c.id,
                                    c.procurement_id,
                                    c.platform_id,
                                    c.current_version_id,
                                    vc.depth + 1 AS depth,
                                    vc.path || c.id AS path
                                FROM scoped_docs c
                                JOIN valid_chain vc
                                  ON vc.id = c.parent_document_id
                                 AND vc.procurement_id = c.procurement_id
                                 AND vc.platform_id = c.platform_id
                                JOIN prc_document_versions cv
                                  ON cv.id = c.current_version_id
                                 AND cv.document_id = c.id
                                WHERE vc.depth < 10
                                  AND NOT (c.id = ANY(vc.path))
                                  AND (cv.parent_version_id IS NULL OR cv.parent_version_id = vc.current_version_id)
                            )
                            SELECT 1
                            FROM valid_chain vc
                            WHERE vc.id = prc_documents.id
                        )
                    )
                    SQL
                ),
                $scopedBindings,
            )
            ->select([
                'prc_documents.id as document_id',
                'prc_documents.procurement_id',
                'prc_documents.platform_id',
                'prc_documents.current_version_id',
            ]);

        return $query->toBase();
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  list<int>  $procurementIds
     * @return array<int, string>
     */
    private function loadProcurementTitles(Builder $procurementsScope, array $procurementIds): array
    {
        $rows = (clone $procurementsScope)
            ->publicPlatform()
            ->whereIn('prc_procurements.id', $procurementIds)
            ->orderBy('prc_procurements.id')
            ->get(['prc_procurements.id', 'prc_procurements.title']);

        $titles = [];
        foreach ($rows as $row) {
            $titles[$this->requireInt($row->getAttribute('id'), 'prc_procurements.id')] = (string) ($row->getAttribute('title') ?? '');
        }

        return $titles;
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  list<int>  $procurementIds
     * @return list<array{procurement_id: int, reason: array{source: string, field: string, match_kind: string, document_id: ?int, version_id: ?int, analysis_id: ?int, estimate_id: ?int, estimate_item_id: ?int, detail: ?string, is_confirmed_requirement: bool}}>
     */
    private function loadTitleReasons(Builder $procurementsScope, array $procurementIds, string $search): array
    {
        $rows = (clone $procurementsScope)
            ->publicPlatform()
            ->whereIn('prc_procurements.id', $procurementIds)
            ->whereRaw(
                "to_tsvector('russian', coalesce(prc_procurements.title, '')) @@ websearch_to_tsquery('russian', ?)",
                [$search],
            )
            ->orderBy('prc_procurements.id')
            ->get(['prc_procurements.id', 'prc_procurements.title']);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'procurement_id' => $this->requireInt($row->getAttribute('id'), 'prc_procurements.id'),
                'reason' => [
                    'source' => 'procurement',
                    'field' => 'prc_procurements.title',
                    'match_kind' => 'title_fts',
                    'document_id' => null,
                    'version_id' => null,
                    'analysis_id' => null,
                    'estimate_id' => null,
                    'estimate_item_id' => null,
                    'detail' => $this->nullableString($row->getAttribute('title')),
                    'is_confirmed_requirement' => false,
                ],
            ];
        }

        return $out;
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  Builder<Document>  $documentsScope
     * @param  Builder<Analysis>  $analysesScope
     * @param  list<int>  $procurementIds
     * @return list<array{procurement_id: int, reason: array{source: string, field: string, match_kind: string, document_id: ?int, version_id: ?int, analysis_id: ?int, estimate_id: ?int, estimate_item_id: ?int, detail: ?string, is_confirmed_requirement: bool}}>
     */
    private function loadScreeningReasons(
        Builder $procurementsScope,
        Builder $documentsScope,
        Builder $analysesScope,
        array $procurementIds,
        string $search,
        ?string $tag,
        ?string $documentType,
    ): array {
        $liveDocs = $this->liveCurrentDocumentsQuery($procurementsScope, $documentsScope, $procurementIds);

        $query = $this->buildScreeningBaseQuery($analysesScope, $search, $tag, $documentType)
            ->joinSub($liveDocs, 'live_docs', static function (JoinClause $join): void {
                $join->on('live_docs.current_version_id', '=', 'prc_ai_analyses.document_version_id');
            })
            ->select([
                'live_docs.procurement_id',
                'live_docs.document_id',
                'prc_ai_analyses.id as analysis_id',
                'prc_ai_analyses.document_version_id',
                'prc_ai_analyses.document_type',
            ])
            ->selectRaw("prc_ai_analyses.result #>> '{screening,summary}' AS screening_summary");

        if ($search !== '') {
            $query->selectRaw(
                "to_tsvector('russian', coalesce(prc_ai_analyses.result #>> '{screening,summary}', '')) @@ websearch_to_tsquery('russian', ?) AS matched_summary",
                [$search],
            )->selectRaw(
                "coalesce(prc_ai_analyses.result #> '{screening,tags}', '[]'::jsonb) @> to_jsonb(ARRAY[?::text]) AS matched_search_tag",
                [$search],
            );
        }

        $rows = $query
            ->orderBy('live_docs.procurement_id')
            ->orderBy('prc_ai_analyses.id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $procurementId = $this->requireInt($row->getAttribute('procurement_id'), 'live_docs.procurement_id');
            $documentId = $this->requireInt($row->getAttribute('document_id'), 'live_docs.document_id');
            $analysisId = $this->requireInt($row->getAttribute('analysis_id'), 'prc_ai_analyses.id');
            $versionId = $this->requireInt($row->getAttribute('document_version_id'), 'prc_ai_analyses.document_version_id');
            $summary = $this->nullableString($row->getAttribute('screening_summary'));
            $rowDocType = $this->nullableString($row->getAttribute('document_type'));

            $matchedSummary = $search !== '' && (bool) $row->getAttribute('matched_summary');
            $matchedSearchTag = $search !== '' && (bool) $row->getAttribute('matched_search_tag');

            if ($tag !== null && $tag !== '') {
                $out[] = [
                    'procurement_id' => $procurementId,
                    'reason' => [
                        'source' => 'screening',
                        'field' => 'prc_ai_analyses.result.screening.tags',
                        'match_kind' => 'tag',
                        'document_id' => $documentId,
                        'version_id' => $versionId,
                        'analysis_id' => $analysisId,
                        'estimate_id' => null,
                        'estimate_item_id' => null,
                        'detail' => $tag,
                        'is_confirmed_requirement' => false,
                    ],
                ];

                continue;
            }

            if ($matchedSummary) {
                $out[] = [
                    'procurement_id' => $procurementId,
                    'reason' => [
                        'source' => 'screening',
                        'field' => 'prc_ai_analyses.result.screening.summary',
                        'match_kind' => 'summary_mention',
                        'document_id' => $documentId,
                        'version_id' => $versionId,
                        'analysis_id' => $analysisId,
                        'estimate_id' => null,
                        'estimate_item_id' => null,
                        'detail' => $summary,
                        'is_confirmed_requirement' => false,
                    ],
                ];

                continue;
            }

            if ($matchedSearchTag) {
                $out[] = [
                    'procurement_id' => $procurementId,
                    'reason' => [
                        'source' => 'screening',
                        'field' => 'prc_ai_analyses.result.screening.tags',
                        'match_kind' => 'tag',
                        'document_id' => $documentId,
                        'version_id' => $versionId,
                        'analysis_id' => $analysisId,
                        'estimate_id' => null,
                        'estimate_item_id' => null,
                        'detail' => $search,
                        'is_confirmed_requirement' => false,
                    ],
                ];

                continue;
            }

            if ($documentType !== null) {
                $out[] = [
                    'procurement_id' => $procurementId,
                    'reason' => [
                        'source' => 'screening',
                        'field' => 'prc_ai_analyses.document_type',
                        'match_kind' => 'document_type',
                        'document_id' => $documentId,
                        'version_id' => $versionId,
                        'analysis_id' => $analysisId,
                        'estimate_id' => null,
                        'estimate_item_id' => null,
                        'detail' => $rowDocType,
                        'is_confirmed_requirement' => false,
                    ],
                ];
            }
        }

        return $out;
    }

    /**
     * @param  Builder<Procurement>  $procurementsScope
     * @param  Builder<Document>  $documentsScope
     * @param  Builder<Estimate>  $estimatesScope
     * @param  list<int>  $procurementIds
     * @return list<array{procurement_id: int, reason: array{source: string, field: string, match_kind: string, document_id: ?int, version_id: ?int, analysis_id: ?int, estimate_id: ?int, estimate_item_id: ?int, detail: ?string, is_confirmed_requirement: bool}}>
     */
    private function loadEstimateItemReasons(
        Builder $procurementsScope,
        Builder $documentsScope,
        Builder $estimatesScope,
        array $procurementIds,
        string $search,
    ): array {
        $liveDocs = $this->liveCurrentDocumentsQuery($procurementsScope, $documentsScope, $procurementIds);

        $rows = (clone $estimatesScope)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->joinSub($liveDocs, 'live_docs', static function (JoinClause $join): void {
                $join->on('live_docs.current_version_id', '=', 'prc_estimates.document_version_id')
                    ->on('live_docs.procurement_id', '=', 'prc_estimates.procurement_id')
                    ->on('live_docs.platform_id', '=', 'prc_estimates.platform_id');
            })
            ->join('prc_estimate_items', 'prc_estimate_items.estimate_id', '=', 'prc_estimates.id')
            ->whereRaw(
                "to_tsvector('russian', coalesce(prc_estimate_items.name, '')) @@ websearch_to_tsquery('russian', ?)",
                [$search],
            )
            ->select([
                'live_docs.procurement_id',
                'live_docs.document_id',
                'prc_estimates.document_version_id',
                'prc_estimates.id as estimate_id',
                'prc_estimate_items.id as estimate_item_id',
                'prc_estimate_items.name as item_name',
            ])
            ->orderBy('live_docs.procurement_id')
            ->orderBy('prc_estimates.id')
            ->orderBy('prc_estimate_items.id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'procurement_id' => $this->requireInt($row->getAttribute('procurement_id'), 'live_docs.procurement_id'),
                'reason' => [
                    'source' => 'estimate_item',
                    'field' => 'prc_estimate_items.name',
                    'match_kind' => 'estimate_item_fts',
                    'document_id' => $this->requireInt($row->getAttribute('document_id'), 'live_docs.document_id'),
                    'version_id' => $this->requireInt($row->getAttribute('document_version_id'), 'prc_estimates.document_version_id'),
                    'analysis_id' => null,
                    'estimate_id' => $this->requireInt($row->getAttribute('estimate_id'), 'prc_estimates.id'),
                    'estimate_item_id' => $this->requireInt($row->getAttribute('estimate_item_id'), 'prc_estimate_items.id'),
                    'detail' => $this->nullableString($row->getAttribute('item_name')),
                    'is_confirmed_requirement' => false,
                ],
            ];
        }

        return $out;
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return list<int>
     */
    private function extractIds(iterable $rows, string $column): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $this->requireInt(
                method_exists($row, 'getAttribute') ? $row->getAttribute($column) : ($row->{$column} ?? null),
                $column,
            );
        }

        return $ids;
    }

    private function emptyResult(
        BaselineSearchQuery $query,
        int $startedAt,
        bool $unsupportedFilter = false,
    ): BaselineSearchResult {
        return new BaselineSearchResult(
            mode: $query->mode,
            total: 0,
            page: $query->page,
            perPage: $query->perPage,
            allProcurementIds: [],
            topFiveProcurementIds: [],
            hits: [],
            elapsedMs: $this->elapsedMs($startedAt),
            unsupportedFilter: $unsupportedFilter,
        );
    }

    private function elapsedMs(int $startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1_000_000, 3);
    }

    private function requireInt(mixed $value, string $column): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException("Expected integer column '{$column}'.");
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
