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
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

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

        // Разрешение фасетов таксономии (иерархия parent_id + синонимы aliases).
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

        // Шаг 3 (в agelto, без кросс-БД JOIN): перепроверяем document_version_id и права AzGuard.
        $docVersionIds = [];
        foreach ($candidateRows as $row) {
            if ($row->documentVersionId !== null) {
                $docVersionIds[$row->documentVersionId] = $row->documentVersionId;
            }
        }

        $verification = $this->ageltoSource->verifyDocumentBackedVersions(
            documentVersionIds: array_values($docVersionIds),
            actor: $resolvedActor,
            scope: $scope,
        );

        /** @var array<int, list<IntelSearchHitRow>> $factsByProcurement */
        $factsByProcurement = [];
        /** @var array<int, float> $topScoreByProcurement */
        $topScoreByProcurement = [];
        $totalVerifiedFacts = 0;

        foreach ($candidateRows as $row) {
            if ($row->documentVersionId !== null) {
                $versionId = $row->documentVersionId;
                $versionMeta = $verification['visible_versions'][$versionId] ?? null;
                if ($versionMeta === null || $versionMeta['procurement_id'] !== $row->procurementId) {
                    continue;
                }

                if ($row->sourceFamily === SourceFamilyCode::Estimate) {
                    if (! isset($verification['estimate_allowed_versions'][$versionId])) {
                        continue;
                    }
                } elseif (self::isAnalysisSourceFamily($row->sourceFamily)) {
                    if (! isset($verification['analysis_allowed_versions'][$versionId])) {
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
            );
        }

        $verifiedProcurementIds = array_keys($factsByProcurement);
        $titlesByProcurement = $this->ageltoSource->loadProcurementTitles($verifiedProcurementIds, $scope);

        // Обзорные фразы доступны строго при наличии DocumentPermission::View + AnalysisPermission::View.
        /** @var array<int, list<array{id: string, epoch_month: string, procurement_id: int, subject_id: int, level_id: int, mode_id: int, sentence_ordinal: int, text: string, fact_refs: list<string>, issue_refs: list<string>}>> $sentencesByProcurement */
        $sentencesByProcurement = [];
        if ($criteria->includeReviewSentences && $this->ageltoSource->canViewAnalyses($resolvedActor, $scope)) {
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
