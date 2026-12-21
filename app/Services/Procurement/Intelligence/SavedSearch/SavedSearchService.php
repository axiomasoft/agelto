<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

use App\Models\User;
use App\Repositories\Procurement\Intelligence\SavedSearch\SavedSearchRecord;
use App\Repositories\Procurement\Intelligence\SavedSearch\SavedSearchRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Agent\AgentCapabilities;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use App\Services\Procurement\Intelligence\Agent\Operations\SearchOperation;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;
use Throwable;

/**
 * Сервис сохранённых поисков поверх `AuthorizedIntelligenceReadGate` (06.2, S06, S11, I9).
 *
 * Гарантии:
 * - строгая изоляция владельца (`owner_user_id`) и v1-инвариант `tenant_id IS NULL`;
 * - на каждом `reopen()` заново проверяет живые права AzGuard, `prc_documents.removed_at`,
 *   `prc_procurement_documents.removed_at` и 152-ФЗ `intel_archive_takedowns`;
 * - вычисляет diff относительно `last_snapshot_refs`, различая отзыв прав / `removed_at` / 152-ФЗ
 *   takedown (`retraction`) от обычного снятия требования (`requirement_removed`);
 * - фиксирует `retracted_count` и обновляет `last_snapshot_refs` атомарно под блокировкой
 *   без гонок, без утечки скрытых заголовков/фрагментов и без использования Ops-канала инцидентов.
 */
final readonly class SavedSearchService
{
    private const int MAX_SNAPSHOT_PAGES = 25;

    private const int MAX_TITLE_LENGTH = 255;

    /** @var list<string> */
    private const array ALLOWED_SAVE_KEYS = [
        'query',
        'filters',
        'mode',
        'timezone',
        'limit',
        'tenant_id',
        'change_policy',
    ];

    /** @var list<string> */
    private const array ANALYSIS_FAMILY_KEYS = [
        'tech_spec',
        'specification',
        'vor',
        'contract_draft',
        'schedule',
        'kac',
        'marketplace_offer',
    ];

    public function __construct(
        private SavedSearchRepository $repository = new SavedSearchRepository,
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private ?SearchOperation $searchOperation = null,
        private IntelTakedownRepository $takedowns = new IntelTakedownRepository,
    ) {}

    /**
     * Сохраняет поисковый запрос владельца в `intel.intel_saved_searches` с фиксацией
     * начального снимка, версии словаря `intel_taxonomy_terms` и политики изменений.
     *
     * @param  array<string, mixed>  $querySpecInput
     *
     * @throws AuthorizationException
     * @throws AgentInvalidRequestException
     */
    public function save(
        User $actor,
        string $title,
        array $querySpecInput = [],
        SavedSearchChangePolicy|string $changePolicy = SavedSearchChangePolicy::NotifyOnChange,
        ?CarbonImmutable $now = null,
    ): SavedSearchExecutionResult {
        $this->gate->assertNoMutationOrRawSql($querySpecInput);
        $this->gate->assertAllowedKeys($querySpecInput, self::ALLOWED_SAVE_KEYS, 'saved_search');

        $cleanTitle = trim($title);
        if ($cleanTitle === '' || mb_strlen($cleanTitle) > self::MAX_TITLE_LENGTH) {
            throw new AgentInvalidRequestException(
                sprintf('Saved search title must be between 1 and %d characters.', self::MAX_TITLE_LENGTH),
                'invalid_title',
            );
        }

        $actorId = $this->gate->requireActorId($actor);
        $capabilities = $this->gate->capabilitiesFor($actor);
        if (! $capabilities->canViewProcurements) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        // Проверяем инвариант tenant_id IS NULL.
        $this->gate->scopeFor($actor, $querySpecInput['tenant_id'] ?? null);

        $rawPolicy = $querySpecInput['change_policy'] ?? $changePolicy;
        $policy = is_string($rawPolicy) || $rawPolicy instanceof SavedSearchChangePolicy
            ? SavedSearchChangePolicy::fromInput($rawPolicy)
            : throw new AgentInvalidRequestException('Parameter change_policy must be a valid policy string.', 'invalid_change_policy');

        $normalizedInput = $this->normalizeSearchInput($querySpecInput);
        $displayLimit = $normalizedInput['limit'];

        $searchRun = $this->executeAuthorizedSearch($actor, $normalizedInput);
        $dictionaryVersion = $this->repository->currentTaxonomyDictionaryVersion();
        $executedAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        $storedQuerySpec = [
            'version' => 1,
            'query' => $normalizedInput['query'],
            'mode' => $normalizedInput['mode'],
            'filters' => $normalizedInput['filters'],
            'timezone' => $normalizedInput['timezone'],
            'limit' => $displayLimit,
            'dictionary_version' => $dictionaryVersion,
            'change_policy' => $policy->value,
            'visibility_version' => $capabilities->visibilityVersion,
            'saved_capabilities' => $capabilities->toArray(),
        ];

        $isUnavailable = $searchRun['status'] === AgentOperationStatus::Unavailable;
        $snapshotRefs = $isUnavailable ? [] : $this->buildSnapshotRefs($searchRun['cards']);

        $record = $this->repository->create(
            ownerUserId: $actorId,
            title: $cleanTitle,
            querySpec: $storedQuerySpec,
            lastSnapshotRefs: $snapshotRefs,
            retractedCount: 0,
            lastExecutedAt: $isUnavailable ? null : $executedAt,
        );

        $needsReview = $this->extractNeedsReviewProcurementIds($snapshotRefs);
        $diff = new SavedSearchDiff(
            appeared: [],
            changed: [],
            excluded: [],
            needsReview: $needsReview,
            retractedCount: 0,
            dictionaryVersionChanged: false,
        );
        $retraction = new SavedSearchRetractionSummary(
            newlyRetractedCount: 0,
            totalRetractedCount: 0,
            reasons: [],
            countsByReason: [],
            permissionsChanged: false,
            notice: null,
        );

        $status = match ($searchRun['status']) {
            AgentOperationStatus::Unavailable => SavedSearchExecutionStatus::Unavailable,
            AgentOperationStatus::Partial => SavedSearchExecutionStatus::Partial,
            default => SavedSearchExecutionStatus::Ok,
        };

        return new SavedSearchExecutionResult(
            savedSearch: $record,
            status: $status,
            cards: array_slice($searchRun['cards'], 0, $displayLimit),
            totalProcurements: $searchRun['total_procurements'],
            totalFacts: $searchRun['total_facts'],
            diff: $diff,
            retraction: $retraction,
            capabilities: $capabilities->toArray(),
            dictionaryVersion: $dictionaryVersion,
            warnings: $searchRun['warnings'],
            notifications: [],
        );
    }

    /**
     * Повторно открывает сохранённый поиск строго для его владельца:
     * перепроверяет живые права AzGuard, `removed_at` и 152-ФЗ `intel_archive_takedowns`,
     * вычисляет diff с `last_snapshot_refs`, фиксирует retraction без утечки скрытых деталей
     * и атомарно обновляет снимок.
     *
     * @throws AuthorizationException
     * @throws AgentInvalidRequestException
     */
    public function reopen(
        User $actor,
        string $savedSearchId,
        ?int $limit = null,
        ?CarbonImmutable $now = null,
    ): SavedSearchExecutionResult {
        $actorId = $this->gate->requireActorId($actor);
        $record = $this->repository->requireOwned($savedSearchId, $actorId);

        $this->gate->assertNoMutationOrRawSql($record->querySpec);
        $scope = $this->gate->scopeFor($actor, $record->querySpec['tenant_id'] ?? null);

        $capabilities = $this->gate->capabilitiesFor($actor);
        $displayLimit = $this->resolveDisplayLimit($limit, $record->querySpec);
        $currentDictionaryVersion = $this->repository->currentTaxonomyDictionaryVersion();
        $executedAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        // Случай 1: у владельца полностью отозвано право просмотра закупок (ProcurementPermission::View / removeRole).
        if (! $capabilities->canViewProcurements) {
            $prevProcIds = $record->snapshotProcurementIds();
            $takedownProcIds = $this->buildIntSet(
                $this->takedowns->filterActiveTakedownProcurementIds($prevProcIds),
            );
            $redactedVersionIds = $this->gate->redactedVersionIdsForProcurements($prevProcIds);

            $signals = [
                'takedown_proc_ids' => $takedownProcIds,
                'redacted_version_ids' => $redactedVersionIds,
                'removed_versions_by_proc' => [],
                'still_visible_proc' => [],
            ];

            /** @var SavedSearchDiff|null $computedDiff */
            $computedDiff = null;
            /** @var SavedSearchRetractionSummary|null $computedRetraction */
            $computedRetraction = null;

            $updatedRecord = $this->repository->applyExecutionSnapshotAtomic(
                id: $record->id,
                userId: $actorId,
                reconcile: function (SavedSearchRecord $locked) use (
                    $capabilities,
                    $currentDictionaryVersion,
                    $signals,
                    &$computedDiff,
                    &$computedRetraction,
                ): array {
                    $analysis = $this->computeDiffAndRetraction(
                        lockedRecord: $locked,
                        freshSnapshotRefs: [],
                        currentCapabilities: $capabilities,
                        currentDictionaryVersion: $currentDictionaryVersion,
                        signals: $signals,
                    );

                    $computedDiff = $analysis['diff'];
                    $computedRetraction = $analysis['retraction'];

                    return [
                        'last_snapshot_refs' => [],
                        'retracted_count' => $analysis['retraction']->totalRetractedCount,
                        'query_spec' => $this->mergeUpdatedQuerySpecMetadata(
                            $locked->querySpec,
                            $capabilities,
                            $currentDictionaryVersion,
                        ),
                    ];
                },
                lastExecutedAt: $executedAt,
            );

            if ($computedDiff === null || $computedRetraction === null) {
                throw new RuntimeException('Failed to reconcile saved search snapshot.');
            }

            $notifications = $this->buildProductNotifications(
                policy: SavedSearchChangePolicy::fromInput($updatedRecord->changePolicy()),
                diff: $computedDiff,
                retraction: $computedRetraction,
            );

            return new SavedSearchExecutionResult(
                savedSearch: $updatedRecord,
                status: SavedSearchExecutionStatus::Retracted,
                cards: [],
                totalProcurements: 0,
                totalFacts: 0,
                diff: $computedDiff,
                retraction: $computedRetraction,
                capabilities: $capabilities->toArray(),
                dictionaryVersion: $currentDictionaryVersion,
                warnings: ['access_revoked'],
                notifications: $notifications,
            );
        }

        // Случай 2: живой пересчёт через SearchOperation поверх AuthorizedIntelligenceReadGate.
        $normalizedInput = $this->normalizeSearchInput([
            'query' => $record->querySpec['query'] ?? null,
            'mode' => $record->querySpec['mode'] ?? 'requirements',
            'filters' => $record->querySpec['filters'] ?? [],
            'timezone' => $record->querySpec['timezone'] ?? 'UTC',
            'limit' => $displayLimit,
        ]);

        $searchRun = $this->executeAuthorizedSearch($actor, $normalizedInput);
        if ($searchRun['status'] === AgentOperationStatus::Unavailable) {
            return new SavedSearchExecutionResult(
                savedSearch: $record,
                status: SavedSearchExecutionStatus::Unavailable,
                cards: [],
                totalProcurements: 0,
                totalFacts: 0,
                diff: new SavedSearchDiff(
                    dictionaryVersionChanged: $record->dictionaryVersion() !== null
                        && $record->dictionaryVersion() !== $currentDictionaryVersion,
                ),
                retraction: new SavedSearchRetractionSummary(
                    newlyRetractedCount: 0,
                    totalRetractedCount: $record->retractedCount,
                    reasons: [],
                    countsByReason: [],
                    permissionsChanged: $this->hasVisibilityChanged($record, $capabilities),
                    notice: null,
                ),
                capabilities: $capabilities->toArray(),
                dictionaryVersion: $currentDictionaryVersion,
                warnings: $searchRun['warnings'],
                notifications: [],
            );
        }

        $freshSnapshotRefs = $this->buildSnapshotRefs($searchRun['cards']);
        $freshByProc = $this->indexSnapshotRefsByProcurement($freshSnapshotRefs);
        $prevProcIds = $record->snapshotProcurementIds();

        $takedownProcIds = $this->buildIntSet(
            $this->takedowns->filterActiveTakedownProcurementIds($prevProcIds),
        );
        $redactedVersionIds = $this->gate->redactedVersionIdsForProcurements($prevProcIds);

        /** @var array<int, array<int, true>> $removedVersionsByProc */
        $removedVersionsByProc = [];
        /** @var array<int, bool> $stillVisibleProc */
        $stillVisibleProc = [];

        foreach ($record->lastSnapshotRefs as $prevRef) {
            $procId = self::extractProcurementId($prevRef);
            if ($procId === null) {
                continue;
            }

            $prevDocVerIds = self::extractPositiveIntList($prevRef['document_version_ids'] ?? []);
            $currRef = $freshByProc[$procId] ?? null;
            $currDocVerIds = $currRef !== null ? self::extractPositiveIntList($currRef['document_version_ids'] ?? []) : [];
            $lostDocVersions = array_values(array_diff($prevDocVerIds, $currDocVerIds));

            if ($currRef === null || $lostDocVersions !== []) {
                $removedVersionsByProc[$procId] = $this->gate->removedDocumentAndVersionIds($procId)['version_ids'];
            }

            if ($currRef === null && ! isset($takedownProcIds[$procId])) {
                $stillVisibleProc[$procId] = $this->gate->isProcurementVisible($actor, $procId, $scope);
            }
        }

        $signals = [
            'takedown_proc_ids' => $takedownProcIds,
            'redacted_version_ids' => $redactedVersionIds,
            'removed_versions_by_proc' => $removedVersionsByProc,
            'still_visible_proc' => $stillVisibleProc,
        ];

        /** @var SavedSearchDiff|null $computedDiff */
        $computedDiff = null;
        /** @var SavedSearchRetractionSummary|null $computedRetraction */
        $computedRetraction = null;

        $updatedRecord = $this->repository->applyExecutionSnapshotAtomic(
            id: $record->id,
            userId: $actorId,
            reconcile: function (SavedSearchRecord $locked) use (
                $freshSnapshotRefs,
                $capabilities,
                $currentDictionaryVersion,
                $signals,
                &$computedDiff,
                &$computedRetraction,
            ): array {
                $analysis = $this->computeDiffAndRetraction(
                    lockedRecord: $locked,
                    freshSnapshotRefs: $freshSnapshotRefs,
                    currentCapabilities: $capabilities,
                    currentDictionaryVersion: $currentDictionaryVersion,
                    signals: $signals,
                );

                $computedDiff = $analysis['diff'];
                $computedRetraction = $analysis['retraction'];

                return [
                    'last_snapshot_refs' => $freshSnapshotRefs,
                    'retracted_count' => $analysis['retraction']->totalRetractedCount,
                    'query_spec' => $this->mergeUpdatedQuerySpecMetadata(
                        $locked->querySpec,
                        $capabilities,
                        $currentDictionaryVersion,
                    ),
                ];
            },
            lastExecutedAt: $executedAt,
        );

        if ($computedDiff === null || $computedRetraction === null) {
            throw new RuntimeException('Failed to reconcile saved search snapshot.');
        }

        $warnings = $searchRun['warnings'];
        if ($computedRetraction->hasNewRetractions()) {
            $warnings[] = 'items_retracted';
        }
        $warnings = array_values(array_unique($warnings));

        $status = $computedRetraction->hasNewRetractions()
            ? SavedSearchExecutionStatus::Retracted
            : ($searchRun['status'] === AgentOperationStatus::Partial
                ? SavedSearchExecutionStatus::Partial
                : SavedSearchExecutionStatus::Ok);

        $notifications = $this->buildProductNotifications(
            policy: SavedSearchChangePolicy::fromInput($updatedRecord->changePolicy()),
            diff: $computedDiff,
            retraction: $computedRetraction,
        );

        return new SavedSearchExecutionResult(
            savedSearch: $updatedRecord,
            status: $status,
            cards: array_slice($searchRun['cards'], 0, $displayLimit),
            totalProcurements: $searchRun['total_procurements'],
            totalFacts: $searchRun['total_facts'],
            diff: $computedDiff,
            retraction: $computedRetraction,
            capabilities: $capabilities->toArray(),
            dictionaryVersion: $currentDictionaryVersion,
            warnings: $warnings,
            notifications: $notifications,
        );
    }

    /**
     * Возвращает сохранённый поиск строго его владельцу.
     *
     * @throws AuthorizationException
     */
    public function findOwned(User $actor, string $savedSearchId): SavedSearchRecord
    {
        return $this->repository->requireOwned($savedSearchId, $this->gate->requireActorId($actor));
    }

    /**
     * @return list<SavedSearchRecord>
     *
     * @throws AuthorizationException
     */
    public function listOwned(User $actor, int $limit = 50): array
    {
        return $this->repository->listOwned($this->gate->requireActorId($actor), $limit);
    }

    /**
     * Удаляет сохранённый поиск строго его владельцем; чужому пользователю — жёсткий отказ.
     *
     * @throws AuthorizationException
     */
    public function delete(User $actor, string $savedSearchId): void
    {
        $deleted = $this->repository->deleteOwned($savedSearchId, $this->gate->requireActorId($actor));
        if (! $deleted) {
            throw new AuthorizationException('Saved search is not accessible.');
        }
    }

    /**
     * Прогоняет поиск через `SearchOperation` (поверх `AuthorizedIntelligenceReadGate`) без создания
     * записей в `intel_agent_selections`, собирая все страницы для целостного снимка.
     *
     * @param  array{
     *     query: ?string,
     *     mode: string,
     *     filters: array<string, mixed>,
     *     timezone: string,
     *     limit: int
     * }  $normalizedInput
     * @return array{
     *     status: AgentOperationStatus,
     *     cards: list<array<string, mixed>>,
     *     total_procurements: int,
     *     total_facts: int,
     *     warnings: list<string>
     * }
     */
    private function executeAuthorizedSearch(User $actor, array $normalizedInput): array
    {
        $searchOp = $this->searchOp();
        $cursor = null;
        $pages = 0;

        /** @var list<array<string, mixed>> $allCards */
        $allCards = [];
        $seenProcIds = [];
        $totalProcurements = 0;
        $totalFacts = 0;
        $status = AgentOperationStatus::Ok;
        /** @var list<string> $warnings */
        $warnings = [];

        do {
            $payload = [
                'query' => $normalizedInput['query'],
                'mode' => $normalizedInput['mode'],
                'filters' => $normalizedInput['filters'],
                'timezone' => $normalizedInput['timezone'],
                'limit' => SearchOperation::MAX_CARDS_PER_PAGE,
                'persist_selection' => false,
                'tenant_id' => null,
            ];
            if ($cursor !== null) {
                $payload['cursor'] = $cursor;
            }

            $response = $searchOp->execute($actor, $payload);
            if ($response->status === AgentOperationStatus::Unavailable) {
                return [
                    'status' => AgentOperationStatus::Unavailable,
                    'cards' => [],
                    'total_procurements' => 0,
                    'total_facts' => 0,
                    'warnings' => $response->warnings !== [] ? $response->warnings : ['intel_unavailable'],
                ];
            }

            if ($response->status === AgentOperationStatus::Partial) {
                $status = AgentOperationStatus::Partial;
            }
            foreach ($response->warnings as $warning) {
                $warnings[] = $warning;
            }

            if ($pages === 0) {
                $rawTotalProc = $response->data['total_procurements'] ?? 0;
                $rawTotalFacts = $response->data['total_facts'] ?? 0;
                $totalProcurements = is_int($rawTotalProc) ? $rawTotalProc : 0;
                $totalFacts = is_int($rawTotalFacts) ? $rawTotalFacts : 0;
            }

            $rawCards = $response->data['cards'] ?? [];
            if (is_array($rawCards)) {
                foreach ($rawCards as $card) {
                    if (! is_array($card)) {
                        continue;
                    }
                    $typedCard = self::stringifyKeys($card);
                    $procId = self::extractProcurementId($typedCard);
                    if ($procId === null || isset($seenProcIds[$procId])) {
                        continue;
                    }
                    $seenProcIds[$procId] = true;
                    $allCards[] = $typedCard;
                }
            }

            $cursor = $response->cursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAX_SNAPSHOT_PAGES);

        $warnings = array_values(array_unique($warnings));

        return [
            'status' => $status,
            'cards' => $allCards,
            'total_procurements' => $totalProcurements,
            'total_facts' => $totalFacts,
            'warnings' => $warnings,
        ];
    }

    /**
     * Строит компактные непрозрачные ссылки снимка `last_snapshot_refs`.
     * Не сохраняет заголовки закупок, имена документов, цитаты и фрагменты текста.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private function buildSnapshotRefs(array $cards): array
    {
        /** @var array<int, array<string, mixed>> $refsByProc */
        $refsByProc = [];

        foreach ($cards as $card) {
            $procId = self::extractProcurementId($card);
            if ($procId === null) {
                continue;
            }

            $headGeneration = is_int($card['head_generation'] ?? null)
                ? max(1, $card['head_generation'])
                : 1;
            $totalMatchedFacts = is_int($card['total_matched_facts'] ?? null)
                ? max(0, $card['total_matched_facts'])
                : 0;

            $factIds = [];
            $documentVersionIds = [];
            $sourceFamilies = [];
            $factSignatures = [];
            $needsReview = false;

            $rawMatches = $card['matches'] ?? [];
            if (is_array($rawMatches)) {
                foreach ($rawMatches as $match) {
                    if (! is_array($match)) {
                        continue;
                    }
                    $factId = $match['fact_id'] ?? null;
                    if (is_int($factId) && $factId > 0) {
                        $factIds[$factId] = $factId;
                    }
                    $docVerId = $match['document_version_id'] ?? null;
                    if (is_int($docVerId) && $docVerId > 0) {
                        $documentVersionIds[$docVerId] = $docVerId;
                    }
                    $family = $match['source_family'] ?? null;
                    if (is_string($family) && $family !== '') {
                        $sourceFamilies[$family] = $family;
                    }
                    $role = is_string($match['role'] ?? null) ? $match['role'] : '';
                    $polarity = is_string($match['polarity'] ?? null) ? $match['polarity'] : '';
                    if ($role === 'uncertain' || $polarity === 'uncertain' || $polarity === 'conditional') {
                        $needsReview = true;
                    }

                    $factSignatures[] = implode('|', [
                        is_int($factId) ? (string) $factId : '0',
                        is_string($family) ? $family : '',
                        $role,
                        $polarity,
                        is_scalar($match['num_min_si'] ?? null) ? (string) $match['num_min_si'] : '',
                        is_scalar($match['num_max_si'] ?? null) ? (string) $match['num_max_si'] : '',
                        is_int($match['unit_id'] ?? null) ? (string) $match['unit_id'] : '0',
                    ]);
                }
            }

            $reviewSentenceIds = [];
            $rawSentences = $card['review_sentences'] ?? [];
            if (is_array($rawSentences)) {
                foreach ($rawSentences as $sentence) {
                    if (! is_array($sentence)) {
                        continue;
                    }
                    $sid = $sentence['id'] ?? null;
                    if (is_string($sid) && $sid !== '') {
                        $reviewSentenceIds[$sid] = $sid;
                    }
                }
            }

            $factIdList = array_values($factIds);
            sort($factIdList, SORT_NUMERIC);

            $docVerIdList = array_values($documentVersionIds);
            sort($docVerIdList, SORT_NUMERIC);

            $familyList = array_values($sourceFamilies);
            sort($familyList, SORT_STRING);

            $sentenceIdList = array_values($reviewSentenceIds);
            sort($sentenceIdList, SORT_STRING);

            sort($factSignatures, SORT_STRING);

            $contentHash = hash('sha256', json_encode([
                'procurement_id' => $procId,
                'head_generation' => $headGeneration,
                'total_matched_facts' => $totalMatchedFacts,
                'fact_signatures' => $factSignatures,
                'document_version_ids' => $docVerIdList,
                'review_sentence_ids' => $sentenceIdList,
            ], JSON_THROW_ON_ERROR));

            $refsByProc[$procId] = [
                'procurement_id' => $procId,
                'head_generation' => $headGeneration,
                'total_matched_facts' => $totalMatchedFacts,
                'fact_ids' => $factIdList,
                'document_version_ids' => $docVerIdList,
                'source_families' => $familyList,
                'review_sentence_ids' => $sentenceIdList,
                'needs_review' => $needsReview,
                'content_hash' => $contentHash,
            ];
        }

        ksort($refsByProc, SORT_NUMERIC);

        return array_values($refsByProc);
    }

    /**
     * Чистое in-memory вычисление diff и retraction относительно заблокированной строки `intel_saved_searches`.
     *
     * @param  list<array<string, mixed>>  $freshSnapshotRefs
     * @param  array{
     *     takedown_proc_ids: array<int, true>,
     *     redacted_version_ids: array<int, true>,
     *     removed_versions_by_proc: array<int, array<int, true>>,
     *     still_visible_proc: array<int, bool>
     * }  $signals
     * @return array{diff: SavedSearchDiff, retraction: SavedSearchRetractionSummary}
     */
    private function computeDiffAndRetraction(
        SavedSearchRecord $lockedRecord,
        array $freshSnapshotRefs,
        AgentCapabilities $currentCapabilities,
        string $currentDictionaryVersion,
        array $signals,
    ): array {
        $prevByProc = $this->indexSnapshotRefsByProcurement($lockedRecord->lastSnapshotRefs);
        $freshByProc = $this->indexSnapshotRefsByProcurement($freshSnapshotRefs);

        $permissionsChanged = $this->hasVisibilityChanged($lockedRecord, $currentCapabilities);
        $prevCaps = $this->extractSavedCapabilities($lockedRecord->querySpec);

        $procPermDropped = $prevCaps['can_view_procurements'] && ! $currentCapabilities->canViewProcurements;
        $docPermDropped = $prevCaps['can_view_documents'] && ! $currentCapabilities->canViewDocuments;
        $analysisPermDropped = $prevCaps['can_view_analyses'] && ! $currentCapabilities->canViewAnalyses;
        $estimatePermDropped = $prevCaps['can_view_estimates'] && ! $currentCapabilities->canViewEstimates;

        $appeared = [];
        $changed = [];
        /** @var list<array{procurement_id: int, reason: string}> $excluded */
        $excluded = [];
        /** @var array<string, int> $retractedCountsByReason */
        $retractedCountsByReason = [];
        $newlyRetractedCount = 0;

        // 1. Новые и изменившиеся среди доступных совпадений.
        foreach ($freshByProc as $procId => $freshRef) {
            if (! isset($prevByProc[$procId])) {
                $appeared[] = $procId;

                continue;
            }

            $prevRef = $prevByProc[$procId];
            $partialRetractions = $this->detectPartialRetractionsForVisibleProcurement(
                procId: $procId,
                prevRef: $prevRef,
                freshRef: $freshRef,
                currentCapabilities: $currentCapabilities,
                docPermDropped: $docPermDropped,
                analysisPermDropped: $analysisPermDropped,
                estimatePermDropped: $estimatePermDropped,
                signals: $signals,
            );

            foreach ($partialRetractions as $reasonKey => $count) {
                if ($count > 0) {
                    $retractedCountsByReason[$reasonKey] = ($retractedCountsByReason[$reasonKey] ?? 0) + $count;
                    $newlyRetractedCount += $count;
                }
            }

            $prevHash = is_string($prevRef['content_hash'] ?? null) ? $prevRef['content_hash'] : '';
            $currHash = is_string($freshRef['content_hash'] ?? null) ? $freshRef['content_hash'] : '';
            if ($prevHash !== $currHash && $partialRetractions === []) {
                $changed[] = $procId;
            }
        }

        // 2. Исчезнувшие из выдачи закупки: классифицируем retraction vs снятие требования.
        foreach ($prevByProc as $procId => $prevRef) {
            if (isset($freshByProc[$procId])) {
                continue;
            }

            $retractionReason = $this->classifyMissingProcurementRetraction(
                procId: $procId,
                prevRef: $prevRef,
                currentCapabilities: $currentCapabilities,
                procPermDropped: $procPermDropped,
                docPermDropped: $docPermDropped,
                analysisPermDropped: $analysisPermDropped,
                estimatePermDropped: $estimatePermDropped,
                signals: $signals,
            );

            if ($retractionReason !== null) {
                $reasonKey = $retractionReason->value;
                $retractedCountsByReason[$reasonKey] = ($retractedCountsByReason[$reasonKey] ?? 0) + 1;
                $newlyRetractedCount++;
            } else {
                $excluded[] = [
                    'procurement_id' => $procId,
                    'reason' => 'requirement_removed',
                ];
            }
        }

        sort($appeared, SORT_NUMERIC);
        sort($changed, SORT_NUMERIC);
        usort($excluded, static fn (array $a, array $b): int => $a['procurement_id'] <=> $b['procurement_id']);
        ksort($retractedCountsByReason, SORT_STRING);

        $reasons = [];
        foreach (array_keys($retractedCountsByReason) as $reasonKey) {
            $enum = SavedSearchRetractionReason::tryFrom($reasonKey);
            if ($enum !== null) {
                $reasons[] = $enum;
            }
        }

        $needsReview = $this->extractNeedsReviewProcurementIds($freshSnapshotRefs);
        $dictionaryChanged = $lockedRecord->dictionaryVersion() !== null
            && $lockedRecord->dictionaryVersion() !== $currentDictionaryVersion;

        $totalRetracted = $lockedRecord->retractedCount + $newlyRetractedCount;
        $notice = $this->buildRetractionNotice($newlyRetractedCount, $reasons, $currentCapabilities->canViewProcurements);

        return [
            'diff' => new SavedSearchDiff(
                appeared: $appeared,
                changed: $changed,
                excluded: $excluded,
                needsReview: $needsReview,
                retractedCount: $newlyRetractedCount,
                dictionaryVersionChanged: $dictionaryChanged,
            ),
            'retraction' => new SavedSearchRetractionSummary(
                newlyRetractedCount: $newlyRetractedCount,
                totalRetractedCount: $totalRetracted,
                reasons: $reasons,
                countsByReason: $retractedCountsByReason,
                permissionsChanged: $permissionsChanged,
                notice: $notice,
            ),
        ];
    }

    /**
     * Классифицирует причину исчезновения закупки из выдачи:
     * 152-ФЗ takedown -> `LegalTakedown`, отзыв прав AzGuard -> `PermissionRevoked`,
     * снятие документа/связи `removed_at` -> `SourceRemoved`, иначе `null` (`requirement_removed`).
     *
     * @param  array<string, mixed>  $prevRef
     * @param  array{
     *     takedown_proc_ids: array<int, true>,
     *     redacted_version_ids: array<int, true>,
     *     removed_versions_by_proc: array<int, array<int, true>>,
     *     still_visible_proc: array<int, bool>
     * }  $signals
     */
    private function classifyMissingProcurementRetraction(
        int $procId,
        array $prevRef,
        AgentCapabilities $currentCapabilities,
        bool $procPermDropped,
        bool $docPermDropped,
        bool $analysisPermDropped,
        bool $estimatePermDropped,
        array $signals,
    ): ?SavedSearchRetractionReason {
        $prevDocVersionIds = self::extractPositiveIntList($prevRef['document_version_ids'] ?? []);
        $prevFamilies = self::extractStringList($prevRef['source_families'] ?? []);

        // 1. Приоритет 152-ФЗ takedown (закупка или любая её версия в снимке).
        if (isset($signals['takedown_proc_ids'][$procId])) {
            return SavedSearchRetractionReason::LegalTakedown;
        }
        foreach ($prevDocVersionIds as $vid) {
            if (isset($signals['redacted_version_ids'][$vid])) {
                return SavedSearchRetractionReason::LegalTakedown;
            }
        }

        // 2. Отзыв прав AzGuard (роль, Procurement/Document/Analysis/Estimate или область видимости).
        if (! $currentCapabilities->canViewProcurements || $procPermDropped) {
            return SavedSearchRetractionReason::PermissionRevoked;
        }

        $hadAnalysisFamily = $this->hasAnyAnalysisFamily($prevFamilies);
        $hadEstimateFamily = in_array('estimate', $prevFamilies, true);
        if (($analysisPermDropped || $docPermDropped) && $hadAnalysisFamily) {
            return SavedSearchRetractionReason::PermissionRevoked;
        }
        if ($estimatePermDropped && $hadEstimateFamily) {
            return SavedSearchRetractionReason::PermissionRevoked;
        }

        if (array_key_exists($procId, $signals['still_visible_proc']) && ! $signals['still_visible_proc'][$procId]) {
            return SavedSearchRetractionReason::PermissionRevoked;
        }

        // 3. Снятие документа или связи закупка-документ (`removed_at`).
        $removedVersions = $signals['removed_versions_by_proc'][$procId] ?? [];
        foreach ($prevDocVersionIds as $vid) {
            if (isset($removedVersions[$vid])) {
                return SavedSearchRetractionReason::SourceRemoved;
            }
        }

        return null;
    }

    /**
     * Обнаруживает частичный retraction внутри закупки, оставшейся видимой (например, пропали факты ТЗ
     * или метаданные документа из-за отзыва `DocumentPermission::View`, `removed_at` или 152-ФЗ takedown версии).
     *
     * @param  array<string, mixed>  $prevRef
     * @param  array<string, mixed>  $freshRef
     * @param  array{
     *     takedown_proc_ids: array<int, true>,
     *     redacted_version_ids: array<int, true>,
     *     removed_versions_by_proc: array<int, array<int, true>>,
     *     still_visible_proc: array<int, bool>
     * }  $signals
     * @return array<string, int>
     */
    private function detectPartialRetractionsForVisibleProcurement(
        int $procId,
        array $prevRef,
        array $freshRef,
        AgentCapabilities $currentCapabilities,
        bool $docPermDropped,
        bool $analysisPermDropped,
        bool $estimatePermDropped,
        array $signals,
    ): array {
        /** @var array<string, int> $counts */
        $counts = [];

        $prevDocVersions = self::extractPositiveIntList($prevRef['document_version_ids'] ?? []);
        $currDocVersions = self::extractPositiveIntList($freshRef['document_version_ids'] ?? []);
        $lostDocVersions = array_values(array_diff($prevDocVersions, $currDocVersions));

        $prevFamilies = self::extractStringList($prevRef['source_families'] ?? []);
        $currFamilies = self::extractStringList($freshRef['source_families'] ?? []);
        $removedVersions = $signals['removed_versions_by_proc'][$procId] ?? [];

        $countedPermissionViaDocVersion = false;

        foreach ($lostDocVersions as $vid) {
            if (isset($signals['redacted_version_ids'][$vid])) {
                $key = SavedSearchRetractionReason::LegalTakedown->value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;

                continue;
            }
            if (isset($removedVersions[$vid])) {
                $key = SavedSearchRetractionReason::SourceRemoved->value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;

                continue;
            }
            if ($docPermDropped || ! $currentCapabilities->canViewDocuments || $analysisPermDropped || $estimatePermDropped) {
                $key = SavedSearchRetractionReason::PermissionRevoked->value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $countedPermissionViaDocVersion = true;
            }
        }

        // Случай, когда `document_version_ids` был пуст (например, ранее не было DocumentPermission::View,
        // но было EstimatePermission::View, а затем отозвали и EstimatePermission::View).
        if (! $countedPermissionViaDocVersion) {
            $lostEstimateFamily = in_array('estimate', $prevFamilies, true) && ! in_array('estimate', $currFamilies, true);
            if ($lostEstimateFamily && ($estimatePermDropped || ! $currentCapabilities->canViewEstimates)) {
                $key = SavedSearchRetractionReason::PermissionRevoked->value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }

            $lostAnalysisFamily = $this->hasAnyAnalysisFamily($prevFamilies) && ! $this->hasAnyAnalysisFamily($currFamilies);
            if ($lostAnalysisFamily && ($analysisPermDropped || ! $currentCapabilities->canViewAnalyses)) {
                $key = SavedSearchRetractionReason::PermissionRevoked->value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Формирует внутренние продуктовые уведомления (`channel = 'product_inbox'`).
     * Никогда не использует Ops-канал инцидентов и не раскрывает заголовки/цитаты скрытых сущностей.
     *
     * @return list<array{channel: string, kind: string, count: int, reasons: list<string>, message: string}>
     */
    private function buildProductNotifications(
        SavedSearchChangePolicy $policy,
        SavedSearchDiff $diff,
        SavedSearchRetractionSummary $retraction,
    ): array {
        $notifications = [];

        if ($retraction->hasNewRetractions()) {
            $notifications[] = [
                'channel' => 'product_inbox',
                'kind' => 'retraction',
                'count' => $retraction->newlyRetractedCount,
                'reasons' => array_map(
                    static fn (SavedSearchRetractionReason $r): string => $r->value,
                    $retraction->reasons,
                ),
                'message' => $retraction->notice ?? 'Часть ранее найденных материалов скрыта после повторной проверки прав и статуса данных.',
            ];
        }

        if ($policy === SavedSearchChangePolicy::Silent) {
            return $notifications;
        }

        if ($diff->appeared !== []) {
            $notifications[] = [
                'channel' => 'product_inbox',
                'kind' => 'appeared',
                'count' => count($diff->appeared),
                'reasons' => [],
                'message' => sprintf('Появились новые совпадения: %d.', count($diff->appeared)),
            ];
        }

        if ($diff->changed !== []) {
            $notifications[] = [
                'channel' => 'product_inbox',
                'kind' => 'changed',
                'count' => count($diff->changed),
                'reasons' => [],
                'message' => sprintf('Изменились совпадения: %d.', count($diff->changed)),
            ];
        }

        if ($diff->excluded !== []) {
            $notifications[] = [
                'channel' => 'product_inbox',
                'kind' => 'excluded',
                'count' => count($diff->excluded),
                'reasons' => ['requirement_removed'],
                'message' => sprintf('Исключены после снятия требования: %d.', count($diff->excluded)),
            ];
        }

        return $notifications;
    }

    /**
     * @param  list<SavedSearchRetractionReason>  $reasons
     */
    private function buildRetractionNotice(
        int $newlyRetractedCount,
        array $reasons,
        bool $canViewProcurements,
    ): ?string {
        if (! $canViewProcurements) {
            return $newlyRetractedCount > 0
                ? sprintf('Доступ к закупкам отозван; скрыто ранее сохранённых элементов: %d.', $newlyRetractedCount)
                : 'Доступ к закупкам отозван; результаты сохранённого поиска скрыты.';
        }

        if ($newlyRetractedCount <= 0) {
            return null;
        }

        $reasonCodes = array_map(static fn (SavedSearchRetractionReason $r): string => $r->value, $reasons);

        return sprintf(
            'Скрыто ранее показанных элементов: %d (причины: %s).',
            $newlyRetractedCount,
            implode(', ', $reasonCodes),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     query: ?string,
     *     mode: string,
     *     filters: array<string, mixed>,
     *     timezone: string,
     *     limit: int
     * }
     */
    private function normalizeSearchInput(array $input): array
    {
        $query = $input['query'] ?? null;
        if ($query !== null && ! is_string($query)) {
            throw new AgentInvalidRequestException('Parameter query must be a string or null.', 'invalid_query');
        }
        $normalizedQuery = $query !== null ? trim($query) : null;
        if ($normalizedQuery === '') {
            $normalizedQuery = null;
        }

        $mode = $input['mode'] ?? 'requirements';
        if (! is_string($mode) || ! in_array($mode, ['requirements', 'all_mentions', 'needs_review'], true)) {
            throw new AgentInvalidRequestException("Invalid search mode; expected 'requirements', 'all_mentions' or 'needs_review'.", 'invalid_mode');
        }

        $rawFilters = $input['filters'] ?? [];
        if (! is_array($rawFilters)) {
            throw new AgentInvalidRequestException('Parameter filters must be an associative array.', 'invalid_filters');
        }
        $filters = self::stringifyKeys($rawFilters);

        $timezone = $input['timezone'] ?? 'UTC';
        if (! is_string($timezone) || trim($timezone) === '') {
            throw new AgentInvalidRequestException('Parameter timezone must be a non-empty timezone identifier.', 'invalid_timezone');
        }
        $cleanTz = trim($timezone);
        try {
            new \DateTimeZone($cleanTz);
        } catch (Throwable) {
            throw new AgentInvalidRequestException("Unsupported timezone '{$cleanTz}'.", 'invalid_timezone');
        }

        $limit = $input['limit'] ?? SearchOperation::MAX_CARDS_PER_PAGE;
        if (! is_int($limit) || $limit < 1 || $limit > SearchOperation::MAX_CARDS_PER_PAGE) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter limit must be an integer between 1 and %d.', SearchOperation::MAX_CARDS_PER_PAGE),
                'invalid_limit',
            );
        }

        return [
            'query' => $normalizedQuery,
            'mode' => $mode,
            'filters' => $filters,
            'timezone' => $cleanTz,
            'limit' => $limit,
        ];
    }

    /**
     * @param  array<string, mixed>  $querySpec
     */
    private function resolveDisplayLimit(?int $overrideLimit, array $querySpec): int
    {
        if ($overrideLimit !== null) {
            if ($overrideLimit < 1 || $overrideLimit > SearchOperation::MAX_CARDS_PER_PAGE) {
                throw new AgentInvalidRequestException(
                    sprintf('Parameter limit must be an integer between 1 and %d.', SearchOperation::MAX_CARDS_PER_PAGE),
                    'invalid_limit',
                );
            }

            return $overrideLimit;
        }

        $stored = $querySpec['limit'] ?? SearchOperation::MAX_CARDS_PER_PAGE;
        if (is_int($stored) && $stored >= 1 && $stored <= SearchOperation::MAX_CARDS_PER_PAGE) {
            return $stored;
        }

        return SearchOperation::MAX_CARDS_PER_PAGE;
    }

    /**
     * @param  array<string, mixed>  $querySpec
     * @return array<string, mixed>
     */
    private function mergeUpdatedQuerySpecMetadata(
        array $querySpec,
        AgentCapabilities $capabilities,
        string $dictionaryVersion,
    ): array {
        $querySpec['visibility_version'] = $capabilities->visibilityVersion;
        $querySpec['saved_capabilities'] = $capabilities->toArray();
        $querySpec['dictionary_version'] = $dictionaryVersion;

        return $querySpec;
    }

    private function hasVisibilityChanged(SavedSearchRecord $record, AgentCapabilities $capabilities): bool
    {
        $savedVersion = $record->visibilityVersion();

        return $savedVersion !== null && ! hash_equals($savedVersion, $capabilities->visibilityVersion);
    }

    /**
     * @param  array<string, mixed>  $querySpec
     * @return array{
     *     can_view_procurements: bool,
     *     can_view_documents: bool,
     *     can_view_analyses: bool,
     *     can_view_estimates: bool
     * }
     */
    private function extractSavedCapabilities(array $querySpec): array
    {
        $raw = $querySpec['saved_capabilities'] ?? null;
        if (! is_array($raw)) {
            return [
                'can_view_procurements' => true,
                'can_view_documents' => true,
                'can_view_analyses' => true,
                'can_view_estimates' => true,
            ];
        }

        return [
            'can_view_procurements' => ($raw['can_view_procurements'] ?? true) === true,
            'can_view_documents' => ($raw['can_view_documents'] ?? true) === true,
            'can_view_analyses' => ($raw['can_view_analyses'] ?? true) === true,
            'can_view_estimates' => ($raw['can_view_estimates'] ?? true) === true,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $snapshotRefs
     * @return array<int, array<string, mixed>>
     */
    private function indexSnapshotRefsByProcurement(array $snapshotRefs): array
    {
        $indexed = [];
        foreach ($snapshotRefs as $ref) {
            $procId = self::extractProcurementId($ref);
            if ($procId !== null) {
                $indexed[$procId] = $ref;
            }
        }

        return $indexed;
    }

    /**
     * @param  list<array<string, mixed>>  $snapshotRefs
     * @return list<int>
     */
    private function extractNeedsReviewProcurementIds(array $snapshotRefs): array
    {
        $ids = [];
        foreach ($snapshotRefs as $ref) {
            $procId = self::extractProcurementId($ref);
            if ($procId !== null && ($ref['needs_review'] ?? false) === true) {
                $ids[$procId] = $procId;
            }
        }

        $result = array_values($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @param  list<string>  $families
     */
    private function hasAnyAnalysisFamily(array $families): bool
    {
        foreach ($families as $family) {
            if (in_array($family, self::ANALYSIS_FAMILY_KEYS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function buildIntSet(array $ids): array
    {
        $set = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $set[$id] = true;
            }
        }

        return $set;
    }

    private function searchOp(): SearchOperation
    {
        return $this->searchOperation ?? new SearchOperation(gate: $this->gate);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function extractProcurementId(array $entry): ?int
    {
        $raw = $entry['procurement_id'] ?? null;
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private static function extractPositiveIntList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_int($item) && $item > 0) {
                $out[$item] = $item;
            } elseif (is_string($item) && ctype_digit($item) && (int) $item > 0) {
                $intVal = (int) $item;
                $out[$intVal] = $intVal;
            }
        }

        $list = array_values($out);
        sort($list, SORT_NUMERIC);

        return $list;
    }

    /**
     * @return list<string>
     */
    private static function extractStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $val = trim($item);
                $out[$val] = $val;
            }
        }

        $list = array_values($out);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stringifyKeys(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
