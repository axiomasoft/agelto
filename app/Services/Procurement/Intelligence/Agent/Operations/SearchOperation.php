<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchCriteria;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchHitRow;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchQueryRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationName;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * Read-only операция `search`: структурированный и полнотекстовый поиск по `agelto_intel`
 * с единой двухшаговой авторизацией AzGuard, 152-ФЗ takedown и сохранением приватной выборки
 * `intel_agent_selections` (06.1a, S06, S11).
 */
final readonly class SearchOperation implements AgentOperationInterface
{
    public const int MAX_CARDS_PER_PAGE = 20;

    public const int MAX_MATCHES_PER_CARD = 3;

    public const int DEFAULT_TTL_SECONDS = 3600;

    public const int MAX_TTL_SECONDS = 86400;

    /** @var list<string> */
    private const array ALLOWED_TOP_KEYS = [
        'query',
        'filters',
        'mode',
        'as_of',
        'timezone',
        'cursor',
        'limit',
        'persist_selection',
        'ttl_seconds',
        'tenant_id',
    ];

    /** @var list<string> */
    private const array ALLOWED_FILTER_KEYS = [
        'lot_id',
        'facets',
        'term_ids',
        'roles',
        'actors',
        'polarities',
        'value_kinds',
        'source_families',
        'parameter_code',
        'unit_id',
        'unit_raw',
        'min_value_si',
        'max_value_si',
        'region_id',
        'epoch_month_from',
        'epoch_month_to',
        'exclude_terms',
        'include_review_sentences',
        'resolve_query_aliases',
    ];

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
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private IntelSearchQueryRepository $queryRepository = new IntelSearchQueryRepository,
        private IntelTaxonomyRepository $taxonomyRepository = new IntelTaxonomyRepository,
        private AgeltoFactSourceRepository $ageltoSource = new AgeltoFactSourceRepository,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Search->value;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     */
    public function execute(User $actor, array $input): AgentOperationResponse
    {
        $callId = (string) Str::uuid7();
        $this->gate->assertNoMutationOrRawSql($input);
        $this->gate->assertAllowedKeys($input, self::ALLOWED_TOP_KEYS, 'search');

        $capabilities = $this->gate->capabilitiesFor($actor);
        if (! $capabilities->canViewProcurements) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $scope = $this->gate->scopeFor($actor, $input['tenant_id'] ?? null);
        $actorId = $this->gate->requireActorId($actor);

        $mode = $this->parseMode($input['mode'] ?? 'requirements');
        $timezone = $this->parseTimezone($input['timezone'] ?? 'UTC');
        $asOf = $this->parseAsOf($input['as_of'] ?? null, $timezone);
        $limit = $this->parseLimit($input['limit'] ?? self::MAX_CARDS_PER_PAGE);
        $offset = $this->parseCursorOffset($input['cursor'] ?? null, $capabilities->visibilityVersion);
        $persistSelection = $this->parseBool($input['persist_selection'] ?? true, 'persist_selection');
        $ttlSeconds = $this->parseTtlSeconds($input['ttl_seconds'] ?? self::DEFAULT_TTL_SECONDS);

        $rawFiltersInput = $input['filters'] ?? [];
        if (! is_array($rawFiltersInput)) {
            throw new AgentInvalidRequestException('Parameter filters must be an associative array.', 'invalid_filters');
        }
        $this->gate->assertAllowedKeys($rawFiltersInput, self::ALLOWED_FILTER_KEYS, 'search.filters');
        /** @var array<string, mixed> $rawFilters */
        $rawFilters = $rawFiltersInput;

        $queryString = $input['query'] ?? null;
        if ($queryString !== null && ! is_string($queryString)) {
            throw new AgentInvalidRequestException('Parameter query must be a string or null.', 'invalid_query');
        }

        $criteria = $this->buildCriteria($queryString, $rawFilters, $mode);
        $normalizedFilters = $this->serializeNormalizedFilters($queryString, $rawFilters, $mode);

        // Шаг 1 (в agelto + исключение 152-ФЗ takedowns): разрешённые закупки и семейства источников.
        $allowedProcurementIds = $this->gate->visibleProcurementIds(
            actor: $actor,
            lotId: $criteria->lotId,
            scope: $scope,
        );
        $allowedSourceFamilyIds = $this->resolveAllowedSourceFamilyIds(
            canViewEstimates: $capabilities->canViewEstimates,
            canViewAnalyses: $capabilities->canViewAnalyses,
            requestedFamilies: $criteria->sourceFamilies,
        );

        $snapshotId = (string) Str::uuid7();
        $asOfIso = $asOf->setTimezone($timezone)->toIso8601String();

        if ($allowedProcurementIds === [] || $allowedSourceFamilyIds === []) {
            $selectionId = $persistSelection
                ? $this->gate->selectionRepository()->createSelection(
                    createdBy: $actorId,
                    querySpec: $this->buildQuerySpec($normalizedFilters, $mode, $asOfIso, $timezone, $capabilities->visibilityVersion, $this->queryRepository->activeEngine()),
                    subjectRefs: [],
                    expiresAt: $asOf->utc()->addSeconds($ttlSeconds),
                )->id
                : null;

            return new AgentOperationResponse(
                callId: $callId,
                operation: $this->operationName(),
                status: AgentOperationStatus::Ok,
                snapshotId: $snapshotId,
                selectionId: $selectionId,
                asOf: $asOfIso,
                filters: $normalizedFilters,
                coverage: [
                    'base_procurements' => count($allowedProcurementIds),
                    'matched_procurements' => 0,
                    'matched_facts' => 0,
                    'stale_facts_excluded' => 0,
                ],
                data: [
                    'engine' => $this->queryRepository->activeEngine(),
                    'total_procurements' => 0,
                    'total_facts' => 0,
                    'cards' => [],
                    'capabilities' => $capabilities->toArray(),
                ],
            );
        }

        // Шаг 2 (в agelto_intel): разрешение фасетов таксономии и поиск по витрине фактов.
        try {
            $facetTermIdGroups = [];
            $expandedFacets = [];
            foreach ($criteria->facets as $axisKey => $rawValues) {
                if ($rawValues === []) {
                    continue;
                }
                $axis = TaxonomyAxisCode::fromKey($axisKey);
                $rootIds = [];
                foreach ($rawValues as $rawVal) {
                    if (is_int($rawVal)) {
                        if ($rawVal > 0) {
                            $rootIds[] = $rawVal;
                        }

                        continue;
                    }
                    foreach ($this->taxonomyRepository->resolveAliases($rawVal, $axis) as $term) {
                        $rootIds[] = $term->id;
                    }
                }
                $expanded = $this->taxonomyRepository->expandHierarchy($rootIds);
                if ($expanded === []) {
                    $selectionId = $persistSelection
                        ? $this->gate->selectionRepository()->createSelection(
                            createdBy: $actorId,
                            querySpec: $this->buildQuerySpec($normalizedFilters, $mode, $asOfIso, $timezone, $capabilities->visibilityVersion, $this->queryRepository->activeEngine()),
                            subjectRefs: [],
                            expiresAt: $asOf->utc()->addSeconds($ttlSeconds),
                        )->id
                        : null;

                    return new AgentOperationResponse(
                        callId: $callId,
                        operation: $this->operationName(),
                        status: AgentOperationStatus::Ok,
                        snapshotId: $snapshotId,
                        selectionId: $selectionId,
                        asOf: $asOfIso,
                        filters: $normalizedFilters,
                        coverage: [
                            'base_procurements' => count($allowedProcurementIds),
                            'matched_procurements' => 0,
                            'matched_facts' => 0,
                            'stale_facts_excluded' => 0,
                        ],
                        data: [
                            'engine' => $this->queryRepository->activeEngine(),
                            'total_procurements' => 0,
                            'total_facts' => 0,
                            'cards' => [],
                            'expanded_facets' => $expandedFacets,
                            'capabilities' => $capabilities->toArray(),
                        ],
                    );
                }
                $expandedFacets[$axis->key()] = $expanded;
                $facetTermIdGroups[] = $expanded;
            }

            if ($criteria->termIds !== []) {
                $expandedTerms = $this->taxonomyRepository->expandHierarchy($criteria->termIds);
                if ($expandedTerms === []) {
                    $selectionId = $persistSelection
                        ? $this->gate->selectionRepository()->createSelection(
                            createdBy: $actorId,
                            querySpec: $this->buildQuerySpec($normalizedFilters, $mode, $asOfIso, $timezone, $capabilities->visibilityVersion, $this->queryRepository->activeEngine()),
                            subjectRefs: [],
                            expiresAt: $asOf->utc()->addSeconds($ttlSeconds),
                        )->id
                        : null;

                    return new AgentOperationResponse(
                        callId: $callId,
                        operation: $this->operationName(),
                        status: AgentOperationStatus::Ok,
                        snapshotId: $snapshotId,
                        selectionId: $selectionId,
                        asOf: $asOfIso,
                        filters: $normalizedFilters,
                        coverage: [
                            'base_procurements' => count($allowedProcurementIds),
                            'matched_procurements' => 0,
                            'matched_facts' => 0,
                            'stale_facts_excluded' => 0,
                        ],
                        data: [
                            'engine' => $this->queryRepository->activeEngine(),
                            'total_procurements' => 0,
                            'total_facts' => 0,
                            'cards' => [],
                            'expanded_facets' => $expandedFacets,
                            'capabilities' => $capabilities->toArray(),
                        ],
                    );
                }
                $expandedFacets['terms'] = $expandedTerms;
                $facetTermIdGroups[] = $expandedTerms;
            }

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

            $searchOutput = $this->queryRepository->searchFacts(
                criteria: $criteria,
                allowedProcurementIds: $allowedProcurementIds,
                allowedSourceFamilyIds: $allowedSourceFamilyIds,
                facetTermIdGroups: $facetTermIdGroups,
                queryAliasTermIds: $queryAliasTermIds,
            );
        } catch (QueryException|PDOException) {
            return new AgentOperationResponse(
                callId: $callId,
                operation: $this->operationName(),
                status: AgentOperationStatus::Unavailable,
                snapshotId: $snapshotId,
                selectionId: null,
                asOf: $asOfIso,
                filters: $normalizedFilters,
                coverage: [
                    'base_procurements' => count($allowedProcurementIds),
                    'matched_procurements' => 0,
                    'matched_facts' => 0,
                    'stale_facts_excluded' => 0,
                ],
                data: [
                    'engine' => 'fallback',
                    'total_procurements' => 0,
                    'total_facts' => 0,
                    'cards' => [],
                    'capabilities' => $capabilities->toArray(),
                ],
                warnings: ['intel_unavailable'],
                errorCode: 'intel_unavailable',
                errorMessage: 'Intelligence search store is temporarily unavailable.',
            );
        }

        $candidateRows = $searchOutput['rows'];
        if ($mode === 'needs_review') {
            $candidateRows = array_values(array_filter(
                $candidateRows,
                static fn (IntelSearchHitRow $row): bool => $row->role === RoleCode::Uncertain
                    || $row->polarity === PolarityCode::Uncertain
                    || $row->polarity === PolarityCode::Conditional,
            ));
        }

        // Шаг 3 (в agelto, ZERO cross-DB JOIN): повторная проверка прав, актуальности, removed_at и 152-ФЗ.
        $candidateProcIds = [];
        $estimateVersionIds = [];
        $analysisVersionIds = [];
        foreach ($candidateRows as $row) {
            $candidateProcIds[$row->procurementId] = $row->procurementId;
            if ($row->documentVersionId !== null) {
                if ($row->sourceFamily === SourceFamilyCode::Estimate) {
                    $estimateVersionIds[$row->documentVersionId] = $row->documentVersionId;
                } elseif (self::isAnalysisSourceFamily($row->sourceFamily)) {
                    $analysisVersionIds[$row->documentVersionId] = $row->documentVersionId;
                }
            }
        }

        $candidateProcIdList = array_values($candidateProcIds);
        $procMeta = $this->gate->visibilityRepository()->loadVisibleProcurementsMeta($actor, $candidateProcIdList, $scope);
        $redactedVersions = $this->gate->redactedVersionIdsForProcurements($candidateProcIdList);

        $visibleEstimateVersions = ($capabilities->canViewEstimates && $estimateVersionIds !== [])
            ? $this->gate->visibilityRepository()->loadVisibleEstimateVersions(
                actor: $actor,
                versionIds: array_values($estimateVersionIds),
                includeDocumentTitle: $capabilities->canViewDocuments,
                scope: $scope,
            )
            : [];

        $analysisVerification = ($capabilities->canViewAnalyses && $analysisVersionIds !== [])
            ? $this->ageltoSource->verifyDocumentBackedVersions(
                documentVersionIds: array_values($analysisVersionIds),
                actor: $actor,
                scope: $scope,
            )
            : [
                'visible_versions' => [],
                'analysis_allowed_versions' => [],
                'active_synthesis_ids_by_version' => [],
                'estimate_allowed_versions' => [],
                'stale_versions' => [],
            ];

        /** @var array<int, list<array<string, mixed>>> $factsByProcurement */
        $factsByProcurement = [];
        /** @var array<int, float> $topScoreByProcurement */
        $topScoreByProcurement = [];
        $totalVerifiedFacts = 0;
        $staleFactsExcluded = 0;
        $projectionLagDetected = false;

        foreach ($candidateRows as $row) {
            if (! isset($procMeta[$row->procurementId])) {
                continue;
            }

            if ($row->snapshotGeneration < $procMeta[$row->procurementId]['head_generation']) {
                $projectionLagDetected = true;
            }

            $documentTitle = null;
            $evidenceLocator = $row->evidenceLocator;

            if ($row->sourceFamily === SourceFamilyCode::CardItem) {
                // Доступно при ProcurementPermission::View.
            } elseif ($row->sourceFamily === SourceFamilyCode::Estimate) {
                if (! $capabilities->canViewEstimates || $row->documentVersionId === null) {
                    continue;
                }
                if (isset($redactedVersions[$row->documentVersionId])) {
                    continue;
                }
                $estMeta = $visibleEstimateVersions[$row->documentVersionId] ?? null;
                if ($estMeta === null || $estMeta['procurement_id'] !== $row->procurementId) {
                    $staleFactsExcluded++;
                    $projectionLagDetected = true;

                    continue;
                }
                $documentTitle = $capabilities->canViewDocuments ? $estMeta['document_title'] : null;
                if (! $capabilities->canViewDocuments) {
                    $evidenceLocator = self::stripDocumentMetadata($evidenceLocator);
                }
            } elseif (self::isAnalysisSourceFamily($row->sourceFamily)) {
                if (! $capabilities->canViewAnalyses || $row->documentVersionId === null) {
                    continue;
                }
                $versionId = $row->documentVersionId;
                if (isset($redactedVersions[$versionId])) {
                    continue;
                }
                $verMeta = $analysisVerification['visible_versions'][$versionId] ?? null;
                if (
                    $verMeta === null
                    || $verMeta['procurement_id'] !== $row->procurementId
                    || ! isset($analysisVerification['analysis_allowed_versions'][$versionId])
                ) {
                    if (isset($analysisVerification['stale_versions'][$versionId])) {
                        $staleFactsExcluded++;
                        $projectionLagDetected = true;
                    }

                    continue;
                }
                $activeSynthIds = $analysisVerification['active_synthesis_ids_by_version'][$versionId] ?? [];
                if (
                    $row->synthesisId !== null
                    && $activeSynthIds !== []
                    && ! in_array($row->synthesisId, $activeSynthIds, true)
                ) {
                    $staleFactsExcluded++;
                    $projectionLagDetected = true;

                    continue;
                }
                $documentTitle = $verMeta['title'];
            } else {
                continue;
            }

            $procId = $row->procurementId;
            $factsByProcurement[$procId][] = [
                'fact_id' => $row->id,
                'evidence_id' => 'fact:'.$row->id,
                'source_family' => $row->sourceFamily->key(),
                'source_result_id' => $row->sourceResultId,
                'item_ref' => $row->itemRef,
                'object_ref' => $row->objectRef,
                'value_kind' => $row->valueKind->key(),
                'role' => $row->role->key(),
                'actor' => $row->actor->key(),
                'polarity' => $row->polarity->key(),
                'provenance_tier' => $row->provenanceTier->key(),
                'parameter_code' => $row->parameterCode,
                'num_min_si' => $row->numMinSi,
                'num_max_si' => $row->numMaxSi,
                'unit_id' => $row->unitId,
                'unit_raw' => $row->unitRaw,
                'document_version_id' => $capabilities->canViewDocuments ? $row->documentVersionId : null,
                'document_title' => $documentTitle,
                'evidence_locator' => $evidenceLocator,
                'search_text' => $row->searchText,
                'rank_score' => $row->rankScore,
            ];

            if (! isset($topScoreByProcurement[$procId]) || $row->rankScore > $topScoreByProcurement[$procId]) {
                $topScoreByProcurement[$procId] = $row->rankScore;
            }
            $totalVerifiedFacts++;
        }

        $verifiedProcIds = array_keys($factsByProcurement);
        usort($verifiedProcIds, static function (int $a, int $b) use ($topScoreByProcurement): int {
            $cmp = ($topScoreByProcurement[$b] ?? 0.0) <=> ($topScoreByProcurement[$a] ?? 0.0);

            return $cmp !== 0 ? $cmp : ($a <=> $b);
        });

        /** @var array<int, list<array<string, mixed>>> $sentencesByProcurement */
        $sentencesByProcurement = [];
        if ($criteria->includeReviewSentences && $capabilities->canViewAnalyses && $verifiedProcIds !== []) {
            try {
                $sentences = $this->queryRepository->findReviewSentencesForProcurements(
                    procurementIds: $verifiedProcIds,
                    query: $normalizedQuery !== '' ? $normalizedQuery : null,
                );
                foreach ($sentences as $sentence) {
                    if ($sentence['level_id'] === 1) {
                        if (isset($redactedVersions[$sentence['subject_id']])) {
                            continue;
                        }
                        if (! isset($analysisVerification['analysis_allowed_versions'][$sentence['subject_id']])) {
                            continue;
                        }
                    }
                    $sentencesByProcurement[$sentence['procurement_id']][] = [
                        'id' => $sentence['id'],
                        'evidence_id' => 'review_sentence:'.$sentence['id'],
                        'level_id' => $sentence['level_id'],
                        'mode_id' => $sentence['mode_id'],
                        'text' => $sentence['text'],
                        'fact_refs' => $sentence['fact_refs'],
                        'issue_refs' => $sentence['issue_refs'],
                    ];
                }
            } catch (QueryException|PDOException) {
                $projectionLagDetected = true;
            }
        }

        // Формируем полный список subject_refs для intel_agent_selections (не зависит от длины страницы!).
        $subjectRefs = [];
        foreach ($verifiedProcIds as $procId) {
            $matchedFactIds = [];
            foreach ($factsByProcurement[$procId] as $f) {
                $factId = $f['fact_id'] ?? null;
                if (is_int($factId)) {
                    $matchedFactIds[] = $factId;
                }
            }
            $subjectRefs[] = [
                'subject_kind' => 'procurement',
                'subject_id' => $procId,
                'procurement_id' => $procId,
                'head_generation' => $procMeta[$procId]['head_generation'],
                'epoch_month' => $procMeta[$procId]['epoch_month'],
                'top_score' => $topScoreByProcurement[$procId] ?? 0.0,
                'matched_fact_ids' => $matchedFactIds,
            ];
        }

        $selectionId = null;
        if ($persistSelection) {
            $selectionRecord = $this->gate->selectionRepository()->createSelection(
                createdBy: $actorId,
                querySpec: $this->buildQuerySpec($normalizedFilters, $mode, $asOfIso, $timezone, $capabilities->visibilityVersion, $searchOutput['engine']),
                subjectRefs: $subjectRefs,
                expiresAt: $asOf->utc()->addSeconds($ttlSeconds),
            );
            $selectionId = $selectionRecord->id;
        }

        // Пагинация выдачи карточек (до 20 на страницу, до 3 совпадений на карточку по 05-search.md).
        $pageProcIds = array_slice($verifiedProcIds, $offset, $limit);
        $nextOffset = $offset + count($pageProcIds);
        $nextCursor = $nextOffset < count($verifiedProcIds)
            ? self::encodeCursor($nextOffset, $capabilities->visibilityVersion)
            : null;

        $cards = [];
        foreach ($pageProcIds as $procId) {
            $allMatches = $factsByProcurement[$procId];
            $cards[] = [
                'procurement_id' => $procId,
                'title' => $procMeta[$procId]['title'],
                'head_generation' => $procMeta[$procId]['head_generation'],
                'top_score' => $topScoreByProcurement[$procId] ?? 0.0,
                'total_matched_facts' => count($allMatches),
                'matches' => array_slice($allMatches, 0, self::MAX_MATCHES_PER_CARD),
                'review_sentences' => $capabilities->canViewAnalyses ? ($sentencesByProcurement[$procId] ?? []) : [],
            ];
        }

        $warnings = [];
        if ($projectionLagDetected) {
            $warnings[] = 'projection_lag';
        }

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: $projectionLagDetected ? AgentOperationStatus::Partial : AgentOperationStatus::Ok,
            snapshotId: $snapshotId,
            selectionId: $selectionId,
            asOf: $asOfIso,
            filters: $normalizedFilters,
            coverage: [
                'base_procurements' => count($allowedProcurementIds),
                'matched_procurements' => count($verifiedProcIds),
                'matched_facts' => $totalVerifiedFacts,
                'stale_facts_excluded' => $staleFactsExcluded,
                'complete_total_available' => ! $projectionLagDetected,
            ],
            data: [
                'engine' => $searchOutput['engine'],
                'total_procurements' => count($verifiedProcIds),
                'total_facts' => $totalVerifiedFacts,
                'cards' => $cards,
                'expanded_facets' => $expandedFacets,
                'capabilities' => $capabilities->toArray(),
            ],
            warnings: $warnings,
            cursor: $nextCursor,
        );
    }

    /**
     * @param  array<string, mixed>  $rawFilters
     */
    private function buildCriteria(?string $query, array $rawFilters, string $mode): IntelSearchCriteria
    {
        $lotId = self::optionalPositiveInt($rawFilters['lot_id'] ?? null, 'filters.lot_id');
        $regionId = self::optionalNonNegativeInt($rawFilters['region_id'] ?? null, 'filters.region_id');
        $unitId = self::optionalNonNegativeInt($rawFilters['unit_id'] ?? null, 'filters.unit_id');

        $roles = $this->parseRoleList($rawFilters['roles'] ?? []);
        if ($roles === [] && $mode === 'requirements') {
            $roles = [RoleCode::Required];
        }

        $actors = $this->parseActorList($rawFilters['actors'] ?? []);
        $polarities = $this->parsePolarityList($rawFilters['polarities'] ?? []);
        $valueKinds = $this->parseValueKindList($rawFilters['value_kinds'] ?? []);
        $sourceFamilies = $this->parseSourceFamilyList($rawFilters['source_families'] ?? []);

        $facets = $this->parseFacets($rawFilters['facets'] ?? []);
        $termIds = $this->parsePositiveIntList($rawFilters['term_ids'] ?? [], 'filters.term_ids');
        $excludeTerms = $this->parseStringList($rawFilters['exclude_terms'] ?? [], 'filters.exclude_terms');

        $parameterCode = self::optionalString($rawFilters['parameter_code'] ?? null, 'filters.parameter_code');
        $unitRaw = self::optionalString($rawFilters['unit_raw'] ?? null, 'filters.unit_raw');
        $minValueSi = self::optionalNumericString($rawFilters['min_value_si'] ?? null, 'filters.min_value_si');
        $maxValueSi = self::optionalNumericString($rawFilters['max_value_si'] ?? null, 'filters.max_value_si');
        $epochMonthFrom = self::optionalEpochMonth($rawFilters['epoch_month_from'] ?? null, 'filters.epoch_month_from');
        $epochMonthTo = self::optionalEpochMonth($rawFilters['epoch_month_to'] ?? null, 'filters.epoch_month_to');
        $includeReviewSentences = $this->parseBool($rawFilters['include_review_sentences'] ?? false, 'filters.include_review_sentences');
        $resolveQueryAliases = $this->parseBool($rawFilters['resolve_query_aliases'] ?? true, 'filters.resolve_query_aliases');

        return new IntelSearchCriteria(
            query: $query,
            lotId: $lotId,
            facets: $facets,
            termIds: $termIds,
            roles: $roles,
            actors: $actors,
            polarities: $polarities,
            valueKinds: $valueKinds,
            sourceFamilies: $sourceFamilies,
            parameterCode: $parameterCode,
            unitId: $unitId,
            unitRaw: $unitRaw,
            minValueSi: $minValueSi,
            maxValueSi: $maxValueSi,
            regionId: $regionId,
            epochMonthFrom: $epochMonthFrom,
            epochMonthTo: $epochMonthTo,
            excludeTerms: $excludeTerms,
            includeReviewSentences: $includeReviewSentences,
            resolveQueryAliases: $resolveQueryAliases,
            limit: 500,
        );
    }

    /**
     * @param  list<SourceFamilyCode>  $requestedFamilies
     * @return list<int>
     */
    private function resolveAllowedSourceFamilyIds(
        bool $canViewEstimates,
        bool $canViewAnalyses,
        array $requestedFamilies,
    ): array {
        $allowed = [SourceFamilyCode::CardItem->value];

        if ($canViewEstimates) {
            $allowed[] = SourceFamilyCode::Estimate->value;
        }

        if ($canViewAnalyses) {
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

    /**
     * @param  array<string, mixed>  $evidenceLocator
     * @return array<string, mixed>
     */
    private static function stripDocumentMetadata(array $evidenceLocator): array
    {
        unset(
            $evidenceLocator['document_title'],
            $evidenceLocator['document_id'],
            $evidenceLocator['filename'],
            $evidenceLocator['file_name'],
            $evidenceLocator['title'],
        );

        return $evidenceLocator;
    }

    private static function isAnalysisSourceFamily(SourceFamilyCode $family): bool
    {
        return in_array($family, self::ANALYSIS_SOURCE_FAMILIES, true);
    }

    /**
     * @param  array<string, mixed>  $rawFilters
     * @return array<string, mixed>
     */
    private function serializeNormalizedFilters(?string $query, array $rawFilters, string $mode): array
    {
        return [
            'query' => $query !== null ? trim($query) : null,
            'mode' => $mode,
            'filters' => $rawFilters,
        ];
    }

    /**
     * @param  array<string, mixed>  $normalizedFilters
     * @return array<string, mixed>
     */
    private function buildQuerySpec(
        array $normalizedFilters,
        string $mode,
        string $asOfIso,
        string $timezone,
        string $visibilityVersion,
        string $engine,
    ): array {
        return [
            'version' => 1,
            'query' => $normalizedFilters['query'] ?? null,
            'mode' => $mode,
            'filters' => $normalizedFilters['filters'] ?? [],
            'as_of' => $asOfIso,
            'timezone' => $timezone,
            'visibility_version' => $visibilityVersion,
            'engine' => $engine,
        ];
    }

    private function parseMode(mixed $value): string
    {
        if (! is_string($value) || ! in_array($value, ['requirements', 'all_mentions', 'needs_review'], true)) {
            throw new AgentInvalidRequestException("Invalid search mode; expected 'requirements', 'all_mentions' or 'needs_review'.", 'invalid_mode');
        }

        return $value;
    }

    private function parseTimezone(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new AgentInvalidRequestException('Parameter timezone must be a non-empty timezone identifier.', 'invalid_timezone');
        }

        $tz = trim($value);
        try {
            new \DateTimeZone($tz);
        } catch (Throwable) {
            throw new AgentInvalidRequestException("Unsupported timezone '{$tz}'.", 'invalid_timezone');
        }

        return $tz;
    }

    private function parseAsOf(mixed $value, string $timezone): CarbonImmutable
    {
        if ($value === null || $value === '') {
            return CarbonImmutable::now($timezone);
        }
        if (! is_string($value)) {
            throw new AgentInvalidRequestException('Parameter as_of must be an ISO-8601 timestamp string.', 'invalid_as_of');
        }

        try {
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            throw new AgentInvalidRequestException("Invalid as_of timestamp '{$value}'.", 'invalid_as_of');
        }
    }

    private function parseLimit(mixed $value): int
    {
        if (! is_int($value) || $value < 1 || $value > self::MAX_CARDS_PER_PAGE) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter limit must be an integer between 1 and %d.', self::MAX_CARDS_PER_PAGE),
                'invalid_limit',
            );
        }

        return $value;
    }

    private function parseTtlSeconds(mixed $value): int
    {
        if (! is_int($value) || $value < 1 || $value > self::MAX_TTL_SECONDS) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter ttl_seconds must be an integer between 1 and %d.', self::MAX_TTL_SECONDS),
                'invalid_ttl',
            );
        }

        return $value;
    }

    private function parseBool(mixed $value, string $name): bool
    {
        if (! is_bool($value)) {
            throw new AgentInvalidRequestException("Parameter {$name} must be boolean.", 'invalid_boolean');
        }

        return $value;
    }

    private function parseCursorOffset(mixed $cursor, string $visibilityVersion): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }
        if (! is_string($cursor)) {
            throw new AgentInvalidRequestException('Cursor must be a string.', 'invalid_cursor');
        }

        $decoded = base64_decode($cursor, true);
        if (! is_string($decoded)) {
            throw new AgentInvalidRequestException('Malformed search cursor.', 'invalid_cursor');
        }

        try {
            $payload = json_decode($decoded, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new AgentInvalidRequestException('Malformed search cursor payload.', 'invalid_cursor');
        }

        if (! is_array($payload) || ! is_int($payload['offset'] ?? null) || $payload['offset'] < 0) {
            throw new AgentInvalidRequestException('Invalid cursor offset.', 'invalid_cursor');
        }

        $cursorVis = $payload['v'] ?? null;
        if (! is_string($cursorVis) || ! hash_equals($visibilityVersion, $cursorVis)) {
            throw new AgentInvalidRequestException('Cursor does not match current visibility scope.', 'invalid_cursor');
        }

        return $payload['offset'];
    }

    private static function encodeCursor(int $offset, string $visibilityVersion): string
    {
        return base64_encode(json_encode([
            'offset' => $offset,
            'v' => $visibilityVersion,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<RoleCode> */
    private function parseRoleList(mixed $raw): array
    {
        return $this->parseCodedList($raw, RoleCode::cases(), static fn (int $v): ?RoleCode => RoleCode::tryFrom($v), RoleCode::class, 'filters.roles');
    }

    /** @return list<ActorCode> */
    private function parseActorList(mixed $raw): array
    {
        return $this->parseCodedList($raw, ActorCode::cases(), static fn (int $v): ?ActorCode => ActorCode::tryFrom($v), ActorCode::class, 'filters.actors');
    }

    /** @return list<PolarityCode> */
    private function parsePolarityList(mixed $raw): array
    {
        return $this->parseCodedList($raw, PolarityCode::cases(), static fn (int $v): ?PolarityCode => PolarityCode::tryFrom($v), PolarityCode::class, 'filters.polarities');
    }

    /** @return list<ValueKindCode> */
    private function parseValueKindList(mixed $raw): array
    {
        return $this->parseCodedList($raw, ValueKindCode::cases(), static fn (int $v): ?ValueKindCode => ValueKindCode::tryFrom($v), ValueKindCode::class, 'filters.value_kinds');
    }

    /** @return list<SourceFamilyCode> */
    private function parseSourceFamilyList(mixed $raw): array
    {
        return $this->parseCodedList($raw, SourceFamilyCode::cases(), static fn (int $v): ?SourceFamilyCode => SourceFamilyCode::tryFrom($v), SourceFamilyCode::class, 'filters.source_families');
    }

    /**
     * @template TEnum of RoleCode|ActorCode|PolarityCode|ValueKindCode|SourceFamilyCode
     *
     * @param  list<TEnum>  $cases
     * @param  callable(int): ?TEnum  $tryFrom
     * @param  class-string<TEnum>  $enumClass
     * @return list<TEnum>
     */
    private function parseCodedList(mixed $raw, array $cases, callable $tryFrom, string $enumClass, string $field): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw)) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a list.", 'invalid_filter_value');
        }

        $out = [];
        foreach ($raw as $item) {
            if ($item instanceof $enumClass) {
                $out[] = $item;

                continue;
            }
            if (is_int($item)) {
                $resolved = $tryFrom($item);
                if ($resolved === null) {
                    throw new AgentInvalidRequestException("Unknown code '{$item}' in {$field}.", 'invalid_filter_value');
                }
                $out[] = $resolved;

                continue;
            }
            if (is_string($item)) {
                $normalized = strtolower(trim($item));
                $matched = null;
                foreach ($cases as $case) {
                    if ($case->key() === $normalized) {
                        $matched = $case;
                        break;
                    }
                }
                if ($matched === null) {
                    throw new AgentInvalidRequestException("Unknown key '{$item}' in {$field}.", 'invalid_filter_value');
                }
                $out[] = $matched;

                continue;
            }

            throw new AgentInvalidRequestException("Unsupported item type in {$field}.", 'invalid_filter_value');
        }

        return $out;
    }

    /**
     * @return array<string, list<int|string>>
     */
    private function parseFacets(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw)) {
            throw new AgentInvalidRequestException('Parameter filters.facets must be an associative array.', 'invalid_facets');
        }

        $facets = [];
        foreach ($raw as $axisKey => $values) {
            if (! is_string($axisKey)) {
                throw new AgentInvalidRequestException('Facet axis key must be a string.', 'invalid_facets');
            }
            try {
                TaxonomyAxisCode::fromKey($axisKey);
            } catch (Throwable) {
                throw new AgentInvalidRequestException("Unknown taxonomy axis '{$axisKey}'.", 'invalid_facets');
            }
            if (! is_array($values)) {
                throw new AgentInvalidRequestException("Facet values for '{$axisKey}' must be a list.", 'invalid_facets');
            }
            $typedValues = [];
            foreach ($values as $v) {
                if (is_int($v) && $v > 0) {
                    $typedValues[] = $v;
                } elseif (is_string($v) && trim($v) !== '') {
                    $typedValues[] = trim($v);
                } else {
                    throw new AgentInvalidRequestException("Invalid facet value in '{$axisKey}'.", 'invalid_facets');
                }
            }
            $facets[$axisKey] = $typedValues;
        }

        return $facets;
    }

    /**
     * @return list<int>
     */
    private function parsePositiveIntList(mixed $raw, string $field): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw)) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a list of positive integers.", 'invalid_filter_value');
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_int($item) || $item <= 0) {
                throw new AgentInvalidRequestException("Every item in {$field} must be a positive integer.", 'invalid_filter_value');
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function parseStringList(mixed $raw, string $field): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw)) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a list of strings.", 'invalid_filter_value');
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                throw new AgentInvalidRequestException("Every item in {$field} must be a string.", 'invalid_filter_value');
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    private static function optionalPositiveInt(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_int($value) || $value <= 0) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a positive integer.", 'invalid_filter_value');
        }

        return $value;
    }

    private static function optionalNonNegativeInt(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_int($value) || $value < 0) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a non-negative integer.", 'invalid_filter_value');
        }

        return $value;
    }

    private static function optionalString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a string.", 'invalid_filter_value');
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function optionalNumericString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return trim($value);
        }

        throw new AgentInvalidRequestException("Parameter {$field} must be numeric.", 'invalid_filter_value');
    }

    private static function optionalEpochMonth(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-01$/D', $value) !== 1) {
            throw new AgentInvalidRequestException("Parameter {$field} must match YYYY-MM-01.", 'invalid_filter_value');
        }

        return $value;
    }
}
