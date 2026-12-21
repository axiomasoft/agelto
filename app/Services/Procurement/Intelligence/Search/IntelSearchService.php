<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Search;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchCriteria;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchHitRow;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchQueryRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use PDOException;

/**
 * Сервис структурированного и полнотекстового поиска по витрине `agelto_intel` (04.2, S04, S11).
 *
 * Архитектурные инварианты:
 * - Нулевые кросс-БД JOIN: авторизация AzGuard (шаг 1 и шаг 3) выполняется строго в `agelto`
 *   (`AgeltoFactSourceRepository`), а поиск и ранжирование (шаг 2) — строго в `agelto_intel`
 *   (`IntelSearchQueryRepository`).
 * - Поддерживает обе ветки `IntelCapabilities`: BM25 (`pg_textsearch`) и fallback (`search_tsv` GIN + `pg_trgm`).
 * - Разворачивает иерархию (`parent_id`) и синонимы (`aliases`) через `IntelTaxonomyRepository`
 *   и фильтрует витрину через `effective_term_ids && ?::integer[]`.
 * - Строго изолирует v1 `tenant_id IS NULL` и не возвращает скрытые факты, фрагменты и заголовки
 *   пользователям без `DocumentPermission::View` / `AnalysisPermission::View` / `EstimatePermission::View`.
 */
final readonly class IntelSearchService
{
    /** @var list<SourceFamilyCode> */
    private const array ANALYSIS_SOURCE_FAMILIES = [
        SourceFamilyCode::TechSpec,
        SourceFamilyCode::Specification,
        SourceFamilyCode::Vor,
        SourceFamilyCode::ContractDraft,
        SourceFamilyCode::Schedule,
        SourceFamilyCode::Kac,
        SourceFamilyCode::MarketplaceOffer,
    ];

    public function __construct(
        private AgeltoFactSourceRepository $ageltoSource = new AgeltoFactSourceRepository,
        private IntelSearchQueryRepository $queryRepository = new IntelSearchQueryRepository,
        private IntelTaxonomyRepository $taxonomyRepository = new IntelTaxonomyRepository,
    ) {}

    public function search(
        IntelSearchCriteria $criteria,
        ?User $actor = null,
        ?PackageReadScope $scope = null,
    ): IntelSearchResult {
        $startedAt = hrtime(true);

        if ($scope !== null && $scope->tenantId !== null) {
            throw new InvalidArgumentException('v1 intel search invariant violated: tenant_id must be NULL.');
        }

        $resolvedActor = $actor ?? ($scope === null && Auth::user() instanceof User ? Auth::user() : null);

        // Шаг 1 (в agelto): вычисляем разрешённые procurement_id с учётом AzGuard, публичных площадок и lot_id.
        $allowedProcurementIds = $this->ageltoSource->resolveVisibleProcurementIds(
            actor: $resolvedActor,
            scope: $scope,
            lotId: $criteria->lotId,
        );

        $allowedSourceFamilyIds = $this->resolveAllowedSourceFamilyIds(
            actor: $resolvedActor,
            scope: $scope,
            requestedFamilies: $criteria->sourceFamilies,
        );

        if ($allowedProcurementIds === [] || $allowedSourceFamilyIds === []) {
            return new IntelSearchResult(
                engine: $this->queryRepository->activeEngine(),
                totalProcurements: 0,
                totalFacts: 0,
                hits: [],
                elapsedMs: self::elapsedMs($startedAt),
            );
        }

        // Разрешение фасетов таксономии (иерархия parent_id + синонимы aliases) и шаг 2 в agelto_intel.
        // При недоступности DB::connection('intel') возвращаем мягкий degraded-ответ без 500.
        try {
            $expandedFacets = [];
            $facetTermIdGroups = [];
            foreach ($criteria->facets as $axisKey => $rawValues) {
                if ($rawValues === []) {
                    continue;
                }

                $axis = TaxonomyAxisCode::fromKey($axisKey);
                $resolvedRootIds = [];
                foreach ($rawValues as $rawValue) {
                    if (is_int($rawValue)) {
                        if ($rawValue > 0) {
                            $resolvedRootIds[] = $rawValue;
                        }

                        continue;
                    }

                    foreach ($this->taxonomyRepository->resolveAliases($rawValue, $axis) as $term) {
                        $resolvedRootIds[] = $term->id;
                    }
                }

                $expanded = $this->taxonomyRepository->expandHierarchy($resolvedRootIds);
                if ($expanded === []) {
                    // Запрошенный фасет не сопоставился ни с одним известным термином — выдачу не расширяем.
                    return new IntelSearchResult(
                        engine: $this->queryRepository->activeEngine(),
                        totalProcurements: 0,
                        totalFacts: 0,
                        hits: [],
                        expandedFacets: $expandedFacets,
                        elapsedMs: self::elapsedMs($startedAt),
                    );
                }

                $expandedFacets[$axis->key()] = $expanded;
                $facetTermIdGroups[] = $expanded;
            }

            if ($criteria->termIds !== []) {
                $expandedTerms = $this->taxonomyRepository->expandHierarchy($criteria->termIds);
                if ($expandedTerms === []) {
                    return new IntelSearchResult(
                        engine: $this->queryRepository->activeEngine(),
                        totalProcurements: 0,
                        totalFacts: 0,
                        hits: [],
                        expandedFacets: $expandedFacets,
                        elapsedMs: self::elapsedMs($startedAt),
                    );
                }

                $expandedFacets['terms'] = $expandedTerms;
                $facetTermIdGroups[] = $expandedTerms;
            }

            // Разрешение синонимов текстового запроса (`aliases`).
            $queryAliasTermIds = [];
            $normalizedQuery = $criteria->normalizedQuery();
            if ($criteria->resolveQueryAliases && $normalizedQuery !== '') {
                $matchedAliasIds = array_map(
                    static fn ($term): int => $term->id,
                    $this->taxonomyRepository->resolveAliases($normalizedQuery),
                );
                if ($matchedAliasIds !== []) {
                    $queryAliasTermIds = $this->taxonomyRepository->expandHierarchy($matchedAliasIds);
                }
            }

            // Шаг 2 (в agelto_intel): выполняем ранжированный запрос по витрине intel_searchable_facts.
            $searchOutput = $this->queryRepository->searchFacts(
                criteria: $criteria,
                allowedProcurementIds: $allowedProcurementIds,
                allowedSourceFamilyIds: $allowedSourceFamilyIds,
                facetTermIdGroups: $facetTermIdGroups,
                queryAliasTermIds: $queryAliasTermIds,
            );
        } catch (QueryException|PDOException) {
            return new IntelSearchResult(
                engine: 'fallback',
                totalProcurements: 0,
                totalFacts: 0,
                hits: [],
                elapsedMs: self::elapsedMs($startedAt),
                isPartial: true,
                partialReason: 'intel_unavailable',
                completeTotalAvailable: false,
            );
        }

        $candidateRows = $searchOutput['rows'];
        if ($candidateRows === []) {
            return new IntelSearchResult(
                engine: $searchOutput['engine'],
                totalProcurements: 0,
                totalFacts: 0,
                hits: [],
                resolvedAliasTermIds: $queryAliasTermIds,
                expandedFacets: $expandedFacets,
                compiledQuery: $searchOutput['compiled'],
                elapsedMs: self::elapsedMs($startedAt),
            );
        }

        // Шаг 3 (в agelto, без кросс-БД JOIN): перепроверяем document_version_id, актуальность и права AzGuard.
        $docVersionIds = [];
        $candidateProcIds = [];
        foreach ($candidateRows as $row) {
            $candidateProcIds[$row->procurementId] = $row->procurementId;
            if ($row->documentVersionId !== null) {
                $docVersionIds[$row->documentVersionId] = $row->documentVersionId;
            }
        }

        $verification = $this->ageltoSource->verifyDocumentBackedVersions(
            documentVersionIds: array_values($docVersionIds),
            actor: $resolvedActor,
            scope: $scope,
        );
        $headGenerations = $this->ageltoSource->loadProcurementHeadGenerations(
            procurementIds: array_values($candidateProcIds),
            scope: $scope,
        );

        /** @var array<int, list<IntelSearchHitRow>> $factsByProcurement */
        $factsByProcurement = [];
        /** @var array<int, float> $topScoreByProcurement */
        $topScoreByProcurement = [];
        $totalVerifiedFacts = 0;
        $staleFactsExcluded = 0;
        $projectionLagDetected = false;

        foreach ($candidateRows as $row) {
            $liveGeneration = $headGenerations[$row->procurementId] ?? null;
            if ($liveGeneration !== null && $row->snapshotGeneration < $liveGeneration) {
                $projectionLagDetected = true;
            }

            if ($row->documentVersionId !== null) {
                $versionId = $row->documentVersionId;
                $versionMeta = $verification['visible_versions'][$versionId] ?? null;
                if ($versionMeta === null || $versionMeta['procurement_id'] !== $row->procurementId) {
                    if (isset($verification['stale_versions'][$versionId])) {
                        $staleFactsExcluded++;
                        $projectionLagDetected = true;
                    }

                    continue;
                }

                if ($row->sourceFamily === SourceFamilyCode::Estimate) {
                    if (! isset($verification['estimate_allowed_versions'][$versionId])) {
                        continue;
                    }
                } elseif (self::isAnalysisSourceFamily($row->sourceFamily)) {
                    if (! isset($verification['analysis_allowed_versions'][$versionId])) {
                        if (isset($verification['stale_versions'][$versionId])) {
                            $staleFactsExcluded++;
                            $projectionLagDetected = true;
                        }

                        continue;
                    }

                    $activeSynthIds = $verification['active_synthesis_ids_by_version'][$versionId] ?? [];
                    if (
                        $row->synthesisId !== null
                        && $activeSynthIds !== []
                        && ! in_array($row->synthesisId, $activeSynthIds, true)
                    ) {
                        $staleFactsExcluded++;
                        $projectionLagDetected = true;

                        continue;
                    }
                }

                $row = $row->withDocumentTitle($versionMeta['title']);
            }

            $procId = $row->procurementId;
            $factsByProcurement[$procId][] = $row;
            if (! isset($topScoreByProcurement[$procId]) || $row->rankScore > $topScoreByProcurement[$procId]) {
                $topScoreByProcurement[$procId] = $row->rankScore;
            }
            $totalVerifiedFacts++;
        }

        if ($factsByProcurement === []) {
            return new IntelSearchResult(
                engine: $searchOutput['engine'],
                totalProcurements: 0,
                totalFacts: 0,
                hits: [],
                resolvedAliasTermIds: $queryAliasTermIds,
                expandedFacets: $expandedFacets,
                compiledQuery: $searchOutput['compiled'],
                elapsedMs: self::elapsedMs($startedAt),
                isPartial: $projectionLagDetected,
                partialReason: $projectionLagDetected ? 'projection_lag' : null,
                completeTotalAvailable: ! $projectionLagDetected,
                staleFactsExcluded: $staleFactsExcluded,
            );
        }

        $verifiedProcurementIds = array_keys($factsByProcurement);
        $titlesByProcurement = $this->ageltoSource->loadProcurementTitles($verifiedProcurementIds, $scope);

        // Обзорные фразы доступны строго при наличии DocumentPermission::View + AnalysisPermission::View.
        /** @var array<int, list<array{id: string, epoch_month: string, procurement_id: int, subject_id: int, level_id: int, mode_id: int, sentence_ordinal: int, text: string, fact_refs: list<string>, issue_refs: list<string>}>> $sentencesByProcurement */
        $sentencesByProcurement = [];
        if ($criteria->includeReviewSentences && $this->ageltoSource->canViewAnalyses($resolvedActor, $scope)) {
            try {
                $sentences = $this->queryRepository->findReviewSentencesForProcurements(
                    procurementIds: $verifiedProcurementIds,
                    query: $normalizedQuery !== '' ? $normalizedQuery : null,
                );
                foreach ($sentences as $sentence) {
                    if ($sentence['level_id'] === 1 && ! isset($verification['analysis_allowed_versions'][$sentence['subject_id']])) {
                        continue;
                    }
                    $sentencesByProcurement[$sentence['procurement_id']][] = $sentence;
                }
            } catch (QueryException|PDOException) {
                $projectionLagDetected = true;
            }
        }

        // Детерминированная сортировка закупок по наивысшему рангу, затем по procurement_id ASC.
        usort($verifiedProcurementIds, static function (int $a, int $b) use ($topScoreByProcurement): int {
            $scoreCmp = ($topScoreByProcurement[$b] ?? 0.0) <=> ($topScoreByProcurement[$a] ?? 0.0);

            return $scoreCmp !== 0 ? $scoreCmp : ($a <=> $b);
        });

        $hits = [];
        foreach ($verifiedProcurementIds as $procId) {
            if (! isset($titlesByProcurement[$procId])) {
                continue;
            }

            $hits[] = new IntelSearchProcurementHit(
                procurementId: $procId,
                title: $titlesByProcurement[$procId],
                topScore: $topScoreByProcurement[$procId] ?? 0.0,
                facts: $factsByProcurement[$procId],
                reviewSentences: $sentencesByProcurement[$procId] ?? [],
            );
        }

        return new IntelSearchResult(
            engine: $searchOutput['engine'],
            totalProcurements: count($hits),
            totalFacts: $totalVerifiedFacts,
            hits: $hits,
            resolvedAliasTermIds: $queryAliasTermIds,
            expandedFacets: $expandedFacets,
            compiledQuery: $searchOutput['compiled'],
            elapsedMs: self::elapsedMs($startedAt),
            isPartial: $projectionLagDetected,
            partialReason: $projectionLagDetected ? 'projection_lag' : null,
            completeTotalAvailable: ! $projectionLagDetected,
            staleFactsExcluded: $staleFactsExcluded,
        );
    }

    /**
     * @param  list<SourceFamilyCode>  $requestedFamilies
     * @return list<int>
     */
    private function resolveAllowedSourceFamilyIds(
        ?User $actor,
        ?PackageReadScope $scope,
        array $requestedFamilies,
    ): array {
        $allowed = [SourceFamilyCode::CardItem->value];

        if ($this->ageltoSource->canViewEstimates($actor, $scope)) {
            $allowed[] = SourceFamilyCode::Estimate->value;
        }

        if ($this->ageltoSource->canViewAnalyses($actor, $scope)) {
            foreach (self::ANALYSIS_SOURCE_FAMILIES as $family) {
                $allowed[] = $family->value;
            }
        }

        if ($requestedFamilies !== []) {
            $requestedIds = array_map(static fn (SourceFamilyCode $f): int => $f->value, $requestedFamilies);
            $allowed = array_values(array_intersect($allowed, $requestedIds));
        }

        sort($allowed, SORT_NUMERIC);

        return $allowed;
    }

    private static function isAnalysisSourceFamily(SourceFamilyCode $family): bool
    {
        return in_array($family, self::ANALYSIS_SOURCE_FAMILIES, true);
    }

    private static function elapsedMs(int|float $startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1_000_000, 3);
    }
}
