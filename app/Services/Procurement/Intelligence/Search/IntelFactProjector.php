<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Search;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelFactIndexRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelFactInput;
use App\Repositories\Procurement\Intelligence\Search\IntelReviewSentenceInput;
use App\Repositories\Procurement\Intelligence\Search\IntelSearchQueryRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\IntelTaxonomyRepository;
use App\Repositories\Procurement\Intelligence\Taxonomy\TaxonomyAxisCode;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;

/**
 * Проектор поисковой витрины `intel_searchable_facts` и `intel_review_sentences` из трёх
 * источников без кросс-БД JOIN (04.2, S04, S11):
 * 1. `agelto.prc_items` (`source_family = card_item`, `source_result_id = card_item:<id>`);
 * 2. `agelto.prc_estimates*` (`source_family = estimate`, `source_result_id = estimate:<id>`);
 * 3. `intel.intel_document_syntheses` (`source_result_id = synthesis:<uuid>`).
 *
 * Гарантирует прохождение `PiiRedactor` (`pii_state IN (1, 2)`), нормализацию SI через
 * `CanonicalUnitRegistry` и денормализацию дерева таксономии в `effective_term_ids`.
 */
final readonly class IntelFactProjector
{
    private const int MAX_QUOTE_CHARS = 240;

    private const int MAX_SENTENCE_CHARS = 400;

    public function __construct(
        private AgeltoFactSourceRepository $sourceRepository = new AgeltoFactSourceRepository,
        private IntelSynthesisRepository $synthesisRepository = new IntelSynthesisRepository,
        private IntelFactIndexRepository $indexRepository = new IntelFactIndexRepository,
        private IntelSearchQueryRepository $queryRepository = new IntelSearchQueryRepository,
        private IntelTaxonomyRepository $taxonomyRepository = new IntelTaxonomyRepository,
        private PiiRedactor $piiRedactor = new PiiRedactor,
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
        private IntelPartitionManager $partitionManager = new IntelPartitionManager,
        private IntelTakedownRepository $takedownRepository = new IntelTakedownRepository,
    ) {}

    /**
     * Проецирует все три источника закупки (`prc_items`, `prc_estimates`, `intel_document_syntheses`).
     *
     * @param  list<int>  $taxonomyTermIds
     * @param  array<int, list<int>>  $lotTermIdsByLotId
     * @return array{card_items: int, estimates: int, synthesis_facts: int, review_sentences: int}
     */
    public function projectProcurement(
        int $procurementId,
        array $taxonomyTermIds = [],
        array $lotTermIdsByLotId = [],
    ): array {
        if ($this->takedownRepository->isTakedownActive($procurementId)) {
            return [
                'card_items' => 0,
                'estimates' => 0,
                'synthesis_facts' => 0,
                'review_sentences' => 0,
            ];
        }

        $cardItems = $this->projectPurchaseItems($procurementId, $taxonomyTermIds, $lotTermIdsByLotId);
        $estimates = $this->projectEstimates($procurementId, $taxonomyTermIds);
        $syntheses = $this->projectProcurementSyntheses($procurementId, $taxonomyTermIds, $lotTermIdsByLotId);

        return [
            'card_items' => $cardItems,
            'estimates' => $estimates,
            'synthesis_facts' => $syntheses['facts'],
            'review_sentences' => $syntheses['sentences'],
        ];
    }

    /**
     * Синхронно удаляет устаревшие факты, фразы обзора и теги конкретной версии документа
     * при смене `current_version_id`, установке `superseded_at` или `removed_at`.
     *
     * @return array{facts_deleted: int, sentences_deleted: int, tags_deleted: int}
     */
    public function purgeStaleDocumentVersion(int $procurementId, int $documentVersionId): array
    {
        return [
            'facts_deleted' => $this->indexRepository->deleteFactsByDocumentVersion($procurementId, $documentVersionId),
            'sentences_deleted' => $this->indexRepository->deleteReviewSentencesByDocumentVersion($procurementId, $documentVersionId),
            'tags_deleted' => $this->taxonomyRepository->deleteTagsForDocumentVersion($procurementId, $documentVersionId),
        ];
    }

    /**
     * Синхронизирует свежесть индекса закупки: удаляет устаревшие факты/фразы при смене
     * `current_version_id`, `superseded_at` или `removed_at` и перепроецирует актуальные источники
     * (никогда не воскрешая закупку под 152-ФЗ отзывом).
     *
     * @param  list<int>  $taxonomyTermIds
     * @param  array<int, list<int>>  $lotTermIdsByLotId
     * @return array{card_items: int, estimates: int, synthesis_facts: int, review_sentences: int}
     */
    public function syncFreshnessForProcurement(
        int $procurementId,
        array $taxonomyTermIds = [],
        array $lotTermIdsByLotId = [],
    ): array {
        return $this->projectProcurement($procurementId, $taxonomyTermIds, $lotTermIdsByLotId);
    }

    /**
     * Проецирует позиции карточки закупки (`prc_items`) в `intel_searchable_facts`.
     *
     * @param  list<int>  $taxonomyTermIds
     * @param  array<int, list<int>>  $lotTermIdsByLotId
     */
    public function projectPurchaseItems(
        int $procurementId,
        array $taxonomyTermIds = [],
        array $lotTermIdsByLotId = [],
    ): int {
        if ($this->takedownRepository->isTakedownActive($procurementId)) {
            return 0;
        }

        $snapshot = $this->sourceRepository->loadProcurementSnapshot($procurementId);
        if ($snapshot === null) {
            return 0;
        }

        $epochMonth = $snapshot['epoch_month'];
        $this->ensurePartition($epochMonth);

        $items = $this->sourceRepository->loadPurchaseItems($procurementId);
        if ($items === []) {
            $this->indexRepository->pruneSourceResultsForProcurement($procurementId, 'card_item:', []);

            return 0;
        }

        $count = 0;
        $liveSourceIds = [];
        foreach ($items as $item) {
            $lotId = $item['lot_id'];
            $directTermIds = $this->collectDirectTermIds(
                procurementId: $procurementId,
                lotId: $lotId,
                extraTermIds: [...$taxonomyTermIds, ...($lotId !== null ? ($lotTermIdsByLotId[$lotId] ?? []) : [])],
            );
            $effectiveTermIds = $this->taxonomyRepository->computeEffectiveTermIds($directTermIds);

            $parts = array_filter([
                trim($item['name']),
                $item['characteristics'] !== null ? trim($item['characteristics']) : '',
                $item['classifier_code'] !== null ? trim($item['classifier_code']) : '',
                $item['lot_subject'] !== null ? trim($item['lot_subject']) : '',
            ], static fn (string $s): bool => $s !== '');

            $rawSearchText = implode(' ', $parts);
            if ($rawSearchText === '') {
                $rawSearchText = 'Позиция #'.($item['position_number'] ?? $item['id']);
            }

            $redacted = $this->piiRedactor->redactText($rawSearchText);
            $cleanText = $redacted->text ?? $rawSearchText;
            $piiState = self::toPiiStateCode($redacted->piiState);

            $unitId = 0;
            $numMinSi = null;
            $numMaxSi = null;
            $unitRaw = $item['unit'];
            if ($item['quantity'] !== null && $item['quantity'] !== '') {
                $normalized = $this->unitRegistry->normalize($item['quantity'], $item['unit']);
                $unitId = $normalized->unitId;
                $numMinSi = $normalized->valueSi;
                $numMaxSi = $normalized->valueSi;
            } elseif ($item['unit'] !== null && $item['unit'] !== '') {
                $normalized = $this->unitRegistry->normalizeUnit($item['unit']);
                $unitId = $normalized->unitId;
            }

            $evidence = [
                'source' => 'card_item',
                'item_id' => $item['id'],
                'position_number' => $item['position_number'],
                'lot_id' => $lotId,
                'classifier_code' => $item['classifier_code'],
                'quote' => self::truncate($cleanText, self::MAX_QUOTE_CHARS),
            ];

            $fact = new IntelFactInput(
                factOrdinal: 1,
                subjectKind: SubjectKindCode::Procurement,
                subjectId: $procurementId,
                procurementId: $procurementId,
                lotId: $lotId,
                documentVersionId: null,
                regionId: $snapshot['region_id'],
                sourceFamily: SourceFamilyCode::CardItem,
                itemRef: 'card_item:'.$item['id'],
                valueKind: ValueKindCode::Quantity,
                role: RoleCode::Required,
                actor: ActorCode::Contractor,
                polarity: PolarityCode::Affirmed,
                provenanceTier: ProvenanceTierCode::Structured,
                evidenceLocator: $evidence,
                piiState: $piiState,
                redactorVersion: $redacted->redactorVersion,
                snapshotGeneration: $snapshot['head_generation'],
                searchText: $cleanText,
                catTermId: $effectiveTermIds[0] ?? null,
                effectiveTermIds: $effectiveTermIds,
                numMinSi: $numMinSi,
                numMaxSi: $numMaxSi,
                minInclusive: $numMinSi !== null ? true : null,
                maxInclusive: $numMaxSi !== null ? true : null,
                unitId: $unitId,
                unitRaw: $unitRaw,
                sourceObservedAt: $snapshot['source_observed_at'],
            );

            $sourceResultId = 'card_item:'.$item['id'];
            $liveSourceIds[] = $sourceResultId;
            $count += $this->indexRepository->upsertFacts(
                epochMonth: $epochMonth,
                sourceResultId: $sourceResultId,
                facts: [$fact],
            );
        }

        $this->indexRepository->pruneSourceResultsForProcurement($procurementId, 'card_item:', $liveSourceIds);

        return $count;
    }

    /**
     * Проецирует действующие основные сметы закупки (`prc_estimates`, `prc_estimate_items`,
     * `prc_estimate_resources`) в компактные факты `intel_searchable_facts`.
     *
     * @param  list<int>  $taxonomyTermIds
     */
    public function projectEstimates(
        int $procurementId,
        array $taxonomyTermIds = [],
        ?int $lotId = null,
    ): int {
        if ($this->takedownRepository->isTakedownActive($procurementId)) {
            return 0;
        }

        $snapshot = $this->sourceRepository->loadProcurementSnapshot($procurementId);
        if ($snapshot === null) {
            return 0;
        }

        $epochMonth = $snapshot['epoch_month'];
        $this->ensurePartition($epochMonth);

        $estimates = $this->sourceRepository->loadPrimaryEstimates($procurementId);
        if ($estimates === []) {
            $this->indexRepository->pruneSourceResultsForProcurement($procurementId, 'estimate:', []);

            return 0;
        }

        $estimateDocKindIds = array_map(
            static fn ($term): int => $term->id,
            $this->taxonomyRepository->resolveAliases('estimate', TaxonomyAxisCode::DocumentKind),
        );

        $directTermIds = $this->collectDirectTermIds(
            procurementId: $procurementId,
            lotId: $lotId,
            extraTermIds: [...$taxonomyTermIds, ...$estimateDocKindIds],
        );
        $effectiveTermIds = $this->taxonomyRepository->computeEffectiveTermIds($directTermIds);

        $totalUpserted = 0;
        $liveEstimateSourceIds = [];
        foreach ($estimates as $estimate) {
            if ($this->takedownRepository->isTakedownActive($procurementId, $estimate['document_version_id'])) {
                continue;
            }

            $facts = [];
            $ordinal = 0;

            foreach ($estimate['items'] as $item) {
                $ordinal++;
                $rawText = trim(implode(' ', array_filter([
                    $item['code'] ?? '',
                    $item['name'],
                ], static fn (string $v): bool => trim($v) !== '')));
                if ($rawText === '') {
                    continue;
                }

                $redacted = $this->piiRedactor->redactText($rawText);
                $cleanText = $redacted->text ?? $rawText;
                $piiState = self::toPiiStateCode($redacted->piiState);

                $unitId = 0;
                $numSi = null;
                if ($item['quantity'] !== null && $item['quantity'] !== '') {
                    $normalized = $this->unitRegistry->normalize($item['quantity'], $item['unit']);
                    $unitId = $normalized->unitId;
                    $numSi = $normalized->valueSi;
                } elseif ($item['unit'] !== null && $item['unit'] !== '') {
                    $unitId = $this->unitRegistry->normalizeUnit($item['unit'])->unitId;
                }

                $facts[] = new IntelFactInput(
                    factOrdinal: $ordinal,
                    subjectKind: SubjectKindCode::Procurement,
                    subjectId: $procurementId,
                    procurementId: $procurementId,
                    lotId: $lotId,
                    documentVersionId: $estimate['document_version_id'],
                    regionId: $snapshot['region_id'],
                    sourceFamily: SourceFamilyCode::Estimate,
                    itemRef: 'estimate_item:'.$item['id'],
                    valueKind: ValueKindCode::Quantity,
                    role: RoleCode::Required,
                    actor: ActorCode::Contractor,
                    polarity: PolarityCode::Affirmed,
                    provenanceTier: ProvenanceTierCode::Structured,
                    evidenceLocator: [
                        'source' => 'estimate_item',
                        'estimate_id' => $estimate['estimate_id'],
                        'estimate_item_id' => $item['id'],
                        'row_index' => $item['row_index'],
                        'code' => $item['code'],
                        'quote' => self::truncate($cleanText, self::MAX_QUOTE_CHARS),
                    ],
                    piiState: $piiState,
                    redactorVersion: $redacted->redactorVersion,
                    snapshotGeneration: $snapshot['head_generation'],
                    searchText: $cleanText,
                    catTermId: $effectiveTermIds[0] ?? null,
                    effectiveTermIds: $effectiveTermIds,
                    numMinSi: $numSi,
                    numMaxSi: $numSi,
                    minInclusive: $numSi !== null ? true : null,
                    maxInclusive: $numSi !== null ? true : null,
                    unitId: $unitId,
                    unitRaw: $item['unit'],
                    sourceObservedAt: $snapshot['source_observed_at'],
                );

                foreach ($item['resources'] as $resource) {
                    $resRaw = trim(implode(' ', array_filter([
                        $resource['code'] ?? '',
                        $resource['name'],
                    ], static fn (string $v): bool => trim($v) !== '')));
                    if ($resRaw === '') {
                        continue;
                    }

                    $ordinal++;
                    $resRedacted = $this->piiRedactor->redactText($resRaw);
                    $resClean = $resRedacted->text ?? $resRaw;
                    $resPiiState = self::toPiiStateCode($resRedacted->piiState);

                    $resUnitId = 0;
                    $resNumSi = null;
                    if ($resource['quantity'] !== null && $resource['quantity'] !== '') {
                        $resNormalized = $this->unitRegistry->normalize($resource['quantity'], $resource['unit']);
                        $resUnitId = $resNormalized->unitId;
                        $resNumSi = $resNormalized->valueSi;
                    } elseif ($resource['unit'] !== null && $resource['unit'] !== '') {
                        $resUnitId = $this->unitRegistry->normalizeUnit($resource['unit'])->unitId;
                    }

                    $facts[] = new IntelFactInput(
                        factOrdinal: $ordinal,
                        subjectKind: SubjectKindCode::Procurement,
                        subjectId: $procurementId,
                        procurementId: $procurementId,
                        lotId: $lotId,
                        documentVersionId: $estimate['document_version_id'],
                        regionId: $snapshot['region_id'],
                        sourceFamily: SourceFamilyCode::Estimate,
                        itemRef: 'estimate_resource:'.$resource['id'],
                        valueKind: ValueKindCode::Quantity,
                        role: RoleCode::Required,
                        actor: ActorCode::Contractor,
                        polarity: PolarityCode::Affirmed,
                        provenanceTier: ProvenanceTierCode::Structured,
                        evidenceLocator: [
                            'source' => 'estimate_resource',
                            'estimate_id' => $estimate['estimate_id'],
                            'estimate_item_id' => $item['id'],
                            'estimate_resource_id' => $resource['id'],
                            'resource_type' => $resource['resource_type'],
                            'code' => $resource['code'],
                            'quote' => self::truncate($resClean, self::MAX_QUOTE_CHARS),
                        ],
                        piiState: $resPiiState,
                        redactorVersion: $resRedacted->redactorVersion,
                        snapshotGeneration: $snapshot['head_generation'],
                        searchText: $resClean,
                        parentItemRef: 'estimate_item:'.$item['id'],
                        catTermId: $effectiveTermIds[0] ?? null,
                        effectiveTermIds: $effectiveTermIds,
                        numMinSi: $resNumSi,
                        numMaxSi: $resNumSi,
                        minInclusive: $resNumSi !== null ? true : null,
                        maxInclusive: $resNumSi !== null ? true : null,
                        unitId: $resUnitId,
                        unitRaw: $resource['unit'],
                        sourceObservedAt: $snapshot['source_observed_at'],
                    );
                }
            }

            $sourceResultId = 'estimate:'.$estimate['estimate_id'];
            $liveEstimateSourceIds[] = $sourceResultId;
            $totalUpserted += $this->indexRepository->upsertFacts(
                epochMonth: $epochMonth,
                sourceResultId: $sourceResultId,
                facts: $facts,
            );
        }

        $this->indexRepository->pruneSourceResultsForProcurement($procurementId, 'estimate:', $liveEstimateSourceIds);

        return $totalUpserted;
    }

    /**
     * Проецирует все активные синтезы закупки из `intel.intel_document_syntheses`,
     * отсекая устаревшие/удалённые версии и зачищая устаревшие `synthesis:*` и `intel_review_sentences`.
     *
     * @param  list<int>  $taxonomyTermIds
     * @param  array<int, list<int>>  $lotTermIdsByLotId
     * @return array{facts: int, sentences: int}
     */
    public function projectProcurementSyntheses(
        int $procurementId,
        array $taxonomyTermIds = [],
        array $lotTermIdsByLotId = [],
    ): array {
        if ($this->takedownRepository->isTakedownActive($procurementId)) {
            return ['facts' => 0, 'sentences' => 0];
        }

        $liveVersions = $this->sourceRepository->resolveLiveSynthesisDocumentVersionIds($procurementId);
        $syntheses = $this->queryRepository->findActiveSynthesesForProcurement($procurementId);
        $totalFacts = 0;
        $totalSentences = 0;
        $keptSynthesisSourceIds = [];
        $keptSentenceVersionIds = [];

        foreach ($syntheses as $entry) {
            $versionId = $entry['document_version_id'];
            if (! isset($liveVersions[$versionId])) {
                continue;
            }
            $activeSynthIds = $liveVersions[$versionId]['active_synthesis_ids'];
            if ($activeSynthIds !== [] && ! in_array($entry['synthesis_id'], $activeSynthIds, true)) {
                continue;
            }
            if ($this->takedownRepository->isTakedownActive($procurementId, $versionId)) {
                continue;
            }

            $lotId = $entry['lot_id'];
            $extraTerms = [...$taxonomyTermIds, ...($lotId !== null ? ($lotTermIdsByLotId[$lotId] ?? []) : [])];
            $projected = $this->projectSynthesis(
                epochMonth: $entry['epoch_month'],
                documentVersionId: $versionId,
                taxonomyTermIds: $extraTerms,
                lotIdOverride: $lotId,
            );
            $totalFacts += $projected['facts'];
            $totalSentences += $projected['sentences'];
            $keptSynthesisSourceIds[] = 'synthesis:'.$entry['synthesis_id'];
            if ($projected['sentences'] > 0) {
                $keptSentenceVersionIds[] = $versionId;
            }
        }

        $this->indexRepository->pruneSourceResultsForProcurement($procurementId, 'synthesis:', $keptSynthesisSourceIds);
        $this->indexRepository->pruneDocumentReviewSentencesForProcurement($procurementId, $keptSentenceVersionIds);

        return [
            'facts' => $totalFacts,
            'sentences' => $totalSentences,
        ];
    }

    /**
     * Проецирует один активный синтез документа (`intel_document_syntheses`) в
     * `intel_searchable_facts` (`source_result_id = synthesis:<uuid>`) и `intel_review_sentences`.
     *
     * Перед записью обязательно проверяет `!isTakedownActive()` и актуальность версии в `agelto`
     * (`current_version_id`, `removed_at`, `superseded_at`), предотвращая воскрешение старой v1 после v2.
     *
     * @param  list<int>  $taxonomyTermIds
     * @return array{facts: int, sentences: int}
     */
    public function projectSynthesis(
        string $epochMonth,
        int $documentVersionId,
        array $taxonomyTermIds = [],
        ?int $lotIdOverride = null,
    ): array {
        if ($this->takedownRepository->isTakedownActive(documentVersionId: $documentVersionId)) {
            return ['facts' => 0, 'sentences' => 0];
        }

        $active = $this->synthesisRepository->findActiveForVersion(
            documentVersionId: $documentVersionId,
            epochMonth: $epochMonth,
            includePayload: true,
        );

        if ($active === null || $active['payload'] === null) {
            return ['facts' => 0, 'sentences' => 0];
        }

        $procurementId = $active['procurement_id'];
        if ($this->takedownRepository->isTakedownActive($procurementId, $documentVersionId)) {
            return ['facts' => 0, 'sentences' => 0];
        }

        // Гонка индексации старой версии v1 после активации v2 / removed_at / superseded_at:
        // старые факты v1 не воскрешают голову v2 и синхронно удаляются.
        if (
            $procurementId !== null
            && ! $this->sourceRepository->isDocumentVersionLiveForSynthesis(
                procurementId: $procurementId,
                documentVersionId: $documentVersionId,
                synthesisId: $active['synthesis_id']->value,
            )
        ) {
            $this->purgeStaleDocumentVersion($procurementId, $documentVersionId);

            return ['facts' => 0, 'sentences' => 0];
        }

        $resolvedEpoch = $active['epoch_month'];
        $this->ensurePartition($resolvedEpoch);

        $lotId = $lotIdOverride ?? $active['lot_id'];
        $snapshot = $procurementId !== null
            ? $this->sourceRepository->loadProcurementSnapshot($procurementId)
            : null;
        $regionId = $snapshot !== null ? $snapshot['region_id'] : 0;
        $generation = $snapshot !== null ? $snapshot['head_generation'] : 1;

        $payloadSections = $active['payload']['sections'] ?? [];
        if (! is_array($payloadSections)) {
            $payloadSections = [];
        }

        $facts = [];
        $sentences = [];
        $factOrdinal = 0;
        $sentenceOrdinal = 0;

        foreach ($payloadSections as $sectionIndex => $section) {
            if (! is_array($section)) {
                continue;
            }

            $sectionRoleKey = is_string($section['role'] ?? null) ? $section['role'] : 'tech_spec';
            $sectionRole = SectionRoleCode::fromKey($sectionRoleKey);
            $sourceFamily = self::mapSectionRoleToSourceFamily($sectionRole);
            $sectionRecord = $active['sections'][$sectionIndex] ?? null;
            $sectionId = is_array($sectionRecord) ? $sectionRecord['id'] : null;

            $docKindTermIds = array_map(
                static fn ($term): int => $term->id,
                $this->taxonomyRepository->resolveAliases($sectionRoleKey, TaxonomyAxisCode::DocumentKind),
            );
            $directTermIds = $this->collectDirectTermIds(
                procurementId: $procurementId,
                lotId: $lotId,
                extraTermIds: [...$taxonomyTermIds, ...$docKindTermIds],
            );
            $effectiveTermIds = $this->taxonomyRepository->computeEffectiveTermIds($directTermIds);

            $sectionPayload = $section['payload'] ?? null;
            if (! is_array($sectionPayload)) {
                continue;
            }

            // 1. Извлекаем утверждения (`active_claims` из tech-spec-review/2 или `claims`/`facts`).
            $rawClaims = $sectionPayload['active_claims'] ?? $sectionPayload['claims'] ?? $sectionPayload['facts'] ?? [];
            if (is_array($rawClaims)) {
                foreach ($rawClaims as $rawClaim) {
                    if (! is_array($rawClaim)) {
                        continue;
                    }

                    $factOrdinal++;
                    $fact = $this->buildSynthesisFact(
                        factOrdinal: $factOrdinal,
                        rawClaim: $rawClaim,
                        synthesisId: $active['synthesis_id']->value,
                        sectionId: $sectionId,
                        subjectKind: $active['subject_kind'],
                        subjectId: $active['subject_id'],
                        procurementId: $procurementId,
                        lotId: $lotId,
                        documentVersionId: $active['document_version_id'],
                        regionId: $regionId,
                        sourceFamily: $sourceFamily,
                        effectiveTermIds: $effectiveTermIds,
                        snapshotGeneration: $generation,
                        sourceObservedAt: $active['source_observed_at'],
                    );

                    if ($fact !== null) {
                        $facts[] = $fact;
                    }
                }
            }

            // 2. Извлекаем проверенные фразы обзора (`sentences`).
            $rawSentences = $sectionPayload['sentences'] ?? [];
            if (is_array($rawSentences) && $procurementId !== null) {
                foreach ($rawSentences as $rawSentence) {
                    if (! is_array($rawSentence)) {
                        continue;
                    }
                    $rawText = is_string($rawSentence['text'] ?? null) ? trim($rawSentence['text']) : '';
                    if ($rawText === '') {
                        continue;
                    }

                    $sentenceOrdinal++;
                    $redacted = $this->piiRedactor->redactText($rawText);
                    $cleanSentence = self::truncate($redacted->text ?? $rawText, self::MAX_SENTENCE_CHARS);
                    $claimIds = [];
                    if (is_array($rawSentence['claim_ids'] ?? null)) {
                        foreach ($rawSentence['claim_ids'] as $cid) {
                            if (is_string($cid) && $cid !== '') {
                                $claimIds[] = $cid;
                            }
                        }
                    }

                    $sentences[] = new IntelReviewSentenceInput(
                        sentenceOrdinal: $sentenceOrdinal,
                        procurementId: $procurementId,
                        modeId: 1,
                        text: $cleanSentence,
                        piiState: self::toPiiStateCode($redacted->piiState),
                        synthesisId: $active['synthesis_id']->value,
                        factRefs: $claimIds,
                    );
                }
            }
        }

        $factsCount = $this->indexRepository->upsertFacts(
            epochMonth: $resolvedEpoch,
            sourceResultId: 'synthesis:'.$active['synthesis_id']->value,
            facts: $facts,
        );

        $sentencesCount = $sentences !== []
            ? $this->indexRepository->upsertReviewSentences(
                epochMonth: $resolvedEpoch,
                levelId: 1,
                subjectId: $active['document_version_id'],
                sentences: $sentences,
            )
            : 0;

        return [
            'facts' => $factsCount,
            'sentences' => $sentencesCount,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $rawClaim
     * @param  list<int>  $effectiveTermIds
     */
    private function buildSynthesisFact(
        int $factOrdinal,
        array $rawClaim,
        string $synthesisId,
        ?string $sectionId,
        SubjectKindCode $subjectKind,
        int $subjectId,
        ?int $procurementId,
        ?int $lotId,
        int $documentVersionId,
        int $regionId,
        SourceFamilyCode $sourceFamily,
        array $effectiveTermIds,
        int $snapshotGeneration,
        ?string $sourceObservedAt,
    ): ?IntelFactInput {
        $valueKind = self::parseValueKind($rawClaim['value_kind'] ?? null);
        $role = self::parseRole($rawClaim['role'] ?? null);
        // Инвариант S11 §3: marketplace_offer никогда не может быть обязательным требованием.
        if ($sourceFamily === SourceFamilyCode::MarketplaceOffer && $role === RoleCode::Required) {
            $role = RoleCode::Offer;
        }
        $actor = self::parseActor($rawClaim['actor'] ?? null);
        $polarity = self::parsePolarity($rawClaim['polarity'] ?? null);
        $provenanceTier = self::parseProvenanceTier($rawClaim['provenance_tier'] ?? null);

        $itemRef = is_string($rawClaim['item'] ?? null) && trim($rawClaim['item']) !== ''
            ? trim($rawClaim['item'])
            : (is_string($rawClaim['id'] ?? null) && trim($rawClaim['id']) !== '' ? trim($rawClaim['id']) : 'claim:'.$factOrdinal);
        $parentItemRef = is_string($rawClaim['parent_item'] ?? null) && trim($rawClaim['parent_item']) !== ''
            ? trim($rawClaim['parent_item'])
            : null;
        $parameterCode = is_string($rawClaim['parameter'] ?? null) && trim($rawClaim['parameter']) !== ''
            ? trim($rawClaim['parameter'])
            : null;

        $quoteRaw = self::extractFirstEvidenceQuote($rawClaim['evidence'] ?? null);
        $searchParts = array_filter([
            is_string($rawClaim['name'] ?? null) ? trim($rawClaim['name']) : '',
            $itemRef,
            $parameterCode ?? '',
            is_scalar($rawClaim['value'] ?? null) ? (string) $rawClaim['value'] : '',
            is_scalar($rawClaim['quantity'] ?? null) ? (string) $rawClaim['quantity'] : '',
            is_string($rawClaim['unit_raw'] ?? null) ? trim($rawClaim['unit_raw']) : '',
            $quoteRaw ?? '',
        ], static fn (string $s): bool => $s !== '');

        $rawSearchText = implode(' ', $searchParts);
        if ($rawSearchText === '') {
            return null;
        }

        $redacted = $this->piiRedactor->redactText($rawSearchText);
        $cleanSearchText = $redacted->text ?? $rawSearchText;
        $piiState = self::toPiiStateCode($redacted->piiState);

        $cleanQuote = self::truncate(
            $quoteRaw !== null ? ($this->piiRedactor->redactText($quoteRaw)->text ?? $quoteRaw) : $cleanSearchText,
            self::MAX_QUOTE_CHARS,
        );

        // Числовые значения SI: используем уже нормализованные или прогоняем через CanonicalUnitRegistry.
        $unitRaw = is_string($rawClaim['unit_raw'] ?? null) ? $rawClaim['unit_raw'] : null;
        $unitId = is_int($rawClaim['unit_id'] ?? null) ? $rawClaim['unit_id'] : 0;
        $numMinSi = is_scalar($rawClaim['value_si'] ?? null) && (string) $rawClaim['value_si'] !== ''
            ? (string) $rawClaim['value_si']
            : null;
        $numMaxSi = is_scalar($rawClaim['value_max_si'] ?? null) && (string) $rawClaim['value_max_si'] !== ''
            ? (string) $rawClaim['value_max_si']
            : $numMinSi;

        if ($numMinSi === null) {
            $rawVal = $rawClaim['quantity'] ?? $rawClaim['value'] ?? null;
            if (is_scalar($rawVal) && trim((string) $rawVal) !== '') {
                $normalized = $this->unitRegistry->normalize((string) $rawVal, $unitRaw);
                $unitId = $normalized->unitId;
                $numMinSi = $normalized->valueSi;
                $numMaxSi = $normalized->valueSi;
            }
        }

        // Дополнительные term_id из самого claim (если присутствуют).
        $claimTermIds = $effectiveTermIds;
        if (is_array($rawClaim['term_ids'] ?? null)) {
            $extra = [];
            foreach ($rawClaim['term_ids'] as $tid) {
                if (is_int($tid) && $tid > 0) {
                    $extra[] = $tid;
                }
            }
            if ($extra !== []) {
                $claimTermIds = $this->taxonomyRepository->computeEffectiveTermIds([...$effectiveTermIds, ...$extra]);
            }
        }

        $evidenceLocator = [
            'source' => $sourceFamily->key(),
            'claim_id' => is_string($rawClaim['id'] ?? null) ? $rawClaim['id'] : null,
            'synthesis_id' => $synthesisId,
            'section_id' => $sectionId,
            'quote' => $cleanQuote,
        ];

        return new IntelFactInput(
            factOrdinal: $factOrdinal,
            subjectKind: $subjectKind,
            subjectId: $subjectId,
            procurementId: $procurementId,
            lotId: $lotId,
            documentVersionId: $documentVersionId,
            regionId: $regionId,
            sourceFamily: $sourceFamily,
            itemRef: $itemRef,
            valueKind: $valueKind,
            role: $role,
            actor: $actor,
            polarity: $polarity,
            provenanceTier: $provenanceTier,
            evidenceLocator: $evidenceLocator,
            piiState: $piiState,
            redactorVersion: $redacted->redactorVersion,
            snapshotGeneration: $snapshotGeneration,
            searchText: $cleanSearchText,
            synthesisId: $synthesisId,
            sectionId: $sectionId,
            parentItemRef: $parentItemRef,
            parameterCode: $parameterCode,
            catTermId: $claimTermIds[0] ?? null,
            effectiveTermIds: $claimTermIds,
            numMinSi: $numMinSi,
            numMaxSi: $numMaxSi,
            minInclusive: $numMinSi !== null ? true : null,
            maxInclusive: $numMaxSi !== null ? true : null,
            unitId: $unitId,
            unitRaw: $unitRaw,
            sourceObservedAt: $sourceObservedAt,
        );
    }

    /**
     * @param  list<int>  $extraTermIds
     * @return list<int>
     */
    private function collectDirectTermIds(?int $procurementId, ?int $lotId, array $extraTermIds): array
    {
        $entityTermIds = $procurementId !== null
            ? $this->taxonomyRepository->listActiveTermIdsForProcurement($procurementId, $lotId)
            : [];

        $merged = [];
        foreach ([...$entityTermIds, ...$extraTermIds] as $termId) {
            if ($termId > 0) {
                $merged[$termId] = true;
            }
        }

        $ids = array_keys($merged);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function ensurePartition(string $epochMonth): void
    {
        $month = CarbonImmutable::createFromFormat('!Y-m-d', $epochMonth, 'UTC');
        if ($month !== null) {
            $this->partitionManager->ensure($month, premakeMonths: 0, ginFreezeAfterMonths: 24);
        }
    }

    private static function toPiiStateCode(PiiState $state): PiiStateCode
    {
        return match ($state) {
            PiiState::Clean => PiiStateCode::Clean,
            PiiState::Redacted => PiiStateCode::Redacted,
            PiiState::Unchecked => PiiStateCode::Unchecked,
        };
    }

    private static function mapSectionRoleToSourceFamily(SectionRoleCode $role): SourceFamilyCode
    {
        return match ($role) {
            SectionRoleCode::TechSpec => SourceFamilyCode::TechSpec,
            SectionRoleCode::Specification => SourceFamilyCode::Specification,
            SectionRoleCode::Vor => SourceFamilyCode::Vor,
            SectionRoleCode::ContractDraft => SourceFamilyCode::ContractDraft,
            SectionRoleCode::Schedule => SourceFamilyCode::Schedule,
            SectionRoleCode::Kac => SourceFamilyCode::Kac,
            SectionRoleCode::MarketplaceOffer => SourceFamilyCode::MarketplaceOffer,
            SectionRoleCode::EstimateRef => SourceFamilyCode::Estimate,
            SectionRoleCode::PsdStamp, SectionRoleCode::Other => SourceFamilyCode::TechSpec,
        };
    }

    private static function parseValueKind(mixed $value): ValueKindCode
    {
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'quantity' => ValueKindCode::Quantity,
                'numeric_range' => ValueKindCode::NumericRange,
                'categorical' => ValueKindCode::Categorical,
                'dimension_tuple' => ValueKindCode::DimensionTuple,
                'schedule' => ValueKindCode::Schedule,
                'money_price' => ValueKindCode::MoneyPrice,
                'regulatory' => ValueKindCode::Regulatory,
                default => ValueKindCode::Categorical,
            };
        }

        return ValueKindCode::Categorical;
    }

    private static function parseRole(mixed $value): RoleCode
    {
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'required' => RoleCode::Required,
                'example' => RoleCode::Example,
                'offer' => RoleCode::Offer,
                'context' => RoleCode::Context,
                'uncertain' => RoleCode::Uncertain,
                default => RoleCode::Context,
            };
        }

        return RoleCode::Context;
    }

    private static function parseActor(mixed $value): ActorCode
    {
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'contractor' => ActorCode::Contractor,
                'customer' => ActorCode::Customer,
                'other' => ActorCode::Other,
                default => ActorCode::Unknown,
            };
        }

        return ActorCode::Unknown;
    }

    private static function parsePolarity(mixed $value): PolarityCode
    {
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'affirmed' => PolarityCode::Affirmed,
                'negated' => PolarityCode::Negated,
                'conditional' => PolarityCode::Conditional,
                'uncertain' => PolarityCode::Uncertain,
                default => PolarityCode::Affirmed,
            };
        }

        return PolarityCode::Affirmed;
    }

    private static function parseProvenanceTier(mixed $value): ProvenanceTierCode
    {
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'structured' => ProvenanceTierCode::Structured,
                'text' => ProvenanceTierCode::Text,
                'ocr' => ProvenanceTierCode::Ocr,
                'inferred' => ProvenanceTierCode::Inferred,
                'rule' => ProvenanceTierCode::Rule,
                'human_verified' => ProvenanceTierCode::HumanVerified,
                default => ProvenanceTierCode::Text,
            };
        }

        return ProvenanceTierCode::Text;
    }

    private static function extractFirstEvidenceQuote(mixed $evidence): ?string
    {
        if (! is_array($evidence)) {
            return null;
        }

        foreach ($evidence as $entry) {
            if (is_array($entry) && is_string($entry['quote'] ?? null) && trim($entry['quote']) !== '') {
                return trim($entry['quote']);
            }
        }

        return null;
    }

    private static function truncate(string $text, int $maxChars): string
    {
        $trimmed = trim($text);

        return mb_strlen($trimmed, 'UTF-8') > $maxChars
            ? mb_substr($trimmed, 0, $maxChars, 'UTF-8')
            : $trimmed;
    }
}
