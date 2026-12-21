<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

use App\Dto\Procurement\Intelligence\Demand\DemandLedger;
use App\Dto\Procurement\Intelligence\Demand\DemandLine;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileBindingCode;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileInput;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileRepository;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileReviewUpdate;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionInput;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReconcileInputRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewInput;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewSentenceInput;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewSentenceRepository;
use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Intelligence\Demand\DemandLedgerBuilder;
use App\Services\Procurement\Intelligence\Demand\QuantityNormalizer;
use Carbon\CarbonImmutable;
use ControLlm\Application\Schema\CanonicalJson;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Сервис пакетной сверки закупки `PackageReconcileService` (05.3, S05, S11).
 *
 * Оркестрирует полный цикл без cross-DB JOIN и без 2PC:
 * 1. Проверка неотвратимого 152-ФЗ отзыва закупки (`intel_archive_takedowns`) и исключение
 *    отозванных версий документов (`redacted_at IS NOT NULL / state = 4`).
 * 2. Сбор ведомости `DemandLedger` из `agelto` (сметы/ВОР) и активных синтезов из `agelto_intel`
 *    (ТЗ, спецификации, проекты договоров, графики, `marketplace_offer` / `kac`).
 * 3. Сверка через `ConflictClassifier` без молчаливого усреднения и без закрытия дефицита через `offer_example`,
 *    с сохранением актуальных и маркировкой устаревших операторских overrides.
 * 4. Атомарное сохранение активного `PackageReview` + `intel_link_decisions` (<=500 inline vs >500 S3 zstd).
 * 5. Обновление профилей лотов в `intel_lot_profiles` (многолотовые и однолотовые закупки).
 * 6. Шаблонная генерация и запись package-level предложений Г2 (`level_id = 2`) в `intel_review_sentences`
 *    с обязательной очисткой `PiiRedactor` и проверкой 152-ФЗ takedown.
 *
 * @phpstan-import-type ActiveSynthesisRead from IntelSynthesisRepository
 */
final readonly class PackageReconcileService
{
    public function __construct(
        private DemandLedgerBuilder $demandLedgerBuilder = new DemandLedgerBuilder,
        private PackageReconcileInputRepository $inputs = new PackageReconcileInputRepository,
        private AgeltoFactSourceRepository $ageltoFacts = new AgeltoFactSourceRepository,
        private IntelTakedownRepository $takedowns = new IntelTakedownRepository,
        private PackageReviewRepository $reviews = new PackageReviewRepository,
        private LinkDecisionRepository $linkDecisions = new LinkDecisionRepository,
        private PackageReviewSentenceRepository $reviewSentences = new PackageReviewSentenceRepository,
        private LotProfileRepository $lotProfiles = new LotProfileRepository,
        private ConflictClassifier $classifier = new ConflictClassifier,
        private QuantityNormalizer $quantityNormalizer = new QuantityNormalizer,
        private PiiRedactor $piiRedactor = new PiiRedactor,
    ) {}

    /**
     * Выполняет полную (идемпотентную по `source_package_fingerprint`) сверку пакета закупки.
     */
    public function reconcileProcurement(
        int $procurementId,
        ?User $actor = null,
        bool $forceRebuild = false,
        ?DemandLedger $overrideLedger = null,
        ?DateTimeImmutable $observedAt = null,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
        ?int $subjectId = null,
        ?int $lotId = null,
    ): PackageReconcileResult {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }

        $resolvedSubjectId = $subjectId ?? $procurementId;
        $now = $observedAt ?? CarbonImmutable::now('UTC');

        // 1. Жёсткая проверка 152-ФЗ takedown на всю закупку.
        if ($this->takedowns->isTakedownActive($procurementId)) {
            $this->reviews->deactivateForProcurement($procurementId);
            $this->reviewSentences->deleteForProcurement($procurementId, $resolvedSubjectId);

            return new PackageReconcileResult(
                review: null,
                decisions: [],
                lotProfilesUpdated: 0,
                reviewSentencesWritten: 0,
                reusedExisting: false,
                takedownBlocked: true,
                excludedTakedownVersionsCount: 0,
            );
        }

        $snapshot = $this->ageltoFacts->loadProcurementSnapshot($procurementId);
        $epochMonth = $snapshot !== null
            ? $snapshot['epoch_month']
            : CarbonImmutable::instance($now)->utc()->startOfMonth()->format('Y-m-d');

        // 2. Определяем отозванные по 152-ФЗ версии документов и актуальные документы закупки.
        $redactedVersionIds = $this->inputs->loadRedactedDocumentVersionIds($procurementId);
        $activeDocs = $this->inputs->loadActiveDocumentsForProcurement($procurementId);

        /** @var array<int, array{document_id: int, document_version_id: int, title: ?string, extension: ?string, content_hash: ?string}> $docMetaByVersion */
        $docMetaByVersion = [];
        $activeVersionIds = [];
        $excludedTakedownVersions = 0;

        foreach ($activeDocs as $doc) {
            $verId = $doc['document_version_id'];
            if (isset($redactedVersionIds[$verId])) {
                $excludedTakedownVersions++;

                continue;
            }
            $docMetaByVersion[$verId] = $doc;
            $activeVersionIds[] = $verId;
        }

        // 3. Строим ведомость DemandLedger и очищаем её от любых строк отозванных версий.
        $ledger = $overrideLedger ?? $this->demandLedgerBuilder->buildForProcurement(
            procurementId: $procurementId,
            estimateScope: $actor === null ? $this->inputs->systemEstimateScope() : null,
            documentScope: $actor === null ? $this->inputs->systemDocumentScope() : null,
            actor: $actor,
        );

        $filteredDemandLines = [];
        foreach ($ledger->lines as $line) {
            if ($line->documentVersionId !== null && isset($redactedVersionIds[$line->documentVersionId])) {
                $excludedTakedownVersions++;

                continue;
            }
            $filteredDemandLines[] = $line;
        }

        // 4. Загружаем активные, не отозванные синтезы документов закупки из `agelto_intel`.
        $syntheses = $this->inputs->loadActiveSynthesesForVersions($activeVersionIds, $redactedVersionIds);

        // 5. Извлекаем нормализованные входы для `ConflictClassifier`.
        $requirements = [];
        $estimateItems = [];
        $contractTerms = [];
        $offerExamples = [];
        $scheduleItems = [];

        foreach ($filteredDemandLines as $line) {
            $contentHash = $line->documentVersionId !== null
                ? ($docMetaByVersion[$line->documentVersionId]['content_hash'] ?? null)
                : null;

            if (
                $line->demandKind === DemandKind::OfferExample
                || $line->estimateLevel->isOfferExample()
                || $line->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER
                || $line->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER
            ) {
                $offerExamples[] = $this->evidenceFromDemandLine($line, 'marketplace_offer', 'offer', 'unknown', $contentHash);

                continue;
            }

            if ($line->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_SPECIFICATION) {
                $requirements[] = $this->evidenceFromDemandLine($line, 'specification', 'required', 'unknown', $contentHash);

                continue;
            }

            if ($line->demandKind === DemandKind::SummaryTotal || $line->estimateLevel->isSummaryRollup()) {
                continue;
            }

            $sourceFamily = $line->estimateLevel->isVolumeOnlyDocument() ? 'vor' : 'estimate';
            $actorLabel = $line->demandSubkind->value === 'customer_supplied' ? 'customer' : 'unknown';
            $estimateItems[] = $this->evidenceFromDemandLine($line, $sourceFamily, 'required', $actorLabel, $contentHash);
        }

        foreach ($syntheses as $synthesis) {
            $docVerId = $synthesis['document_version_id'];
            $docTitle = $docMetaByVersion[$docVerId]['title'] ?? null;
            $docHash = $synthesis['content_sha256']->hex;
            $this->extractEvidenceFromSynthesis(
                synthesis: $synthesis,
                docTitle: $docTitle,
                docContentHash: $docHash,
                requirements: $requirements,
                contractTerms: $contractTerms,
                offerExamples: $offerExamples,
                scheduleItems: $scheduleItems,
            );
        }

        // 6. Загружаем сохранённые операторские overrides (для переноса или маркировки stale).
        $currentActiveReview = $this->reviews->findActiveBySubject($subjectKind, $resolvedSubjectId, includeDemandLines: false);
        $existingOverrides = $this->linkDecisions->findOperatorOverridesForProcurement(
            procurementId: $procurementId,
            preferredReviewId: $currentActiveReview?->id,
        );

        // 7. Запускаем детерминированную сверку и классификацию конфликтов.
        $outcome = $this->classifier->classify(
            requirements: $requirements,
            estimateItems: $estimateItems,
            contractTerms: $contractTerms,
            offerExamples: $offerExamples,
            scheduleItems: $scheduleItems,
            duplicateClusters: $ledger->clusters,
            existingOverrides: $existingOverrides,
        );

        // 8. Сериализуем DemandLine и вычисляем детерминированный `source_package_fingerprint`.
        $serializedDemandLines = array_map(
            static fn (DemandLine $line): array => $line->toArray(),
            $filteredDemandLines,
        );

        $fingerprint = $this->computeSourcePackageFingerprint(
            subjectKind: $subjectKind,
            subjectId: $resolvedSubjectId,
            procurementId: $procurementId,
            lotId: $lotId,
            activeDocs: $docMetaByVersion,
            syntheses: $syntheses,
            serializedDemandLines: $serializedDemandLines,
            redactedVersionIds: $redactedVersionIds,
            decisions: $outcome->decisions,
        );

        $coverage = [
            'documents_total' => count($activeDocs),
            'documents_included' => count($docMetaByVersion),
            'syntheses_included' => count($syntheses),
            'estimates_included' => count($ledger->sources),
            'demand_lines_total' => count($serializedDemandLines),
            'offer_examples_isolated' => count($outcome->offerExamples),
            'excluded_takedown_versions_count' => $excludedTakedownVersions,
            'decisions_total' => count($outcome->decisions),
            'linked_count' => $outcome->linkedCount,
            'conflicts_count' => $outcome->conflictsCount,
            'unresolved_count' => $outcome->unresolvedCount,
            'excluded_duplicates_count' => $outcome->excludedDuplicatesCount,
            'stale_overrides_count' => $outcome->staleOverridesCount,
        ];

        $summaryJson = [
            'rules_version' => ConflictClassifier::RULES_VERSION,
            'procurement_id' => $procurementId,
            'reconciled_items' => $outcome->reconciledItems,
            'confirmed_supply_totals' => $outcome->confirmedSupplyTotals,
            'offer_examples' => $outcome->offerExamples,
            'schedule_notes' => $outcome->scheduleNotes,
            'questions' => $outcome->questions,
            'counts' => [
                'linked' => $outcome->linkedCount,
                'conflicts' => $outcome->conflictsCount,
                'unresolved' => $outcome->unresolvedCount,
                'excluded_duplicates' => $outcome->excludedDuplicatesCount,
                'stale_overrides' => $outcome->staleOverridesCount,
            ],
        ];

        // 9. Атомарно сохраняем активный `PackageReview` + `intel_link_decisions` (<=500 inline vs >500 S3 zstd).
        $saveResult = $this->reviews->saveActiveReview(
            input: new PackageReviewInput(
                subjectKind: $subjectKind,
                subjectId: $resolvedSubjectId,
                procurementId: $procurementId,
                lotId: $lotId,
                sourcePackageFingerprint: $fingerprint,
                rulesVersion: ConflictClassifier::RULES_VERSION,
                coverage: $coverage,
                conflictsCount: $outcome->conflictsCount,
                summaryJson: $summaryJson,
                demandLines: $serializedDemandLines,
                observedAt: $now,
                forceRebuild: $forceRebuild,
            ),
            linkDecisions: $outcome->decisions,
        );

        if ($saveResult->takedownBlocked || $saveResult->review === null) {
            $this->reviewSentences->deleteForProcurement($procurementId, $resolvedSubjectId);

            return new PackageReconcileResult(
                review: null,
                decisions: [],
                lotProfilesUpdated: 0,
                reviewSentencesWritten: 0,
                reusedExisting: false,
                takedownBlocked: true,
                excludedTakedownVersionsCount: $excludedTakedownVersions,
            );
        }

        // 10. Обновляем профили лотов в `intel_lot_profiles` (многолотовые и однолотовые закупки).
        $lotProfilesUpdated = $this->syncLotProfiles(
            procurementId: $procurementId,
            review: $saveResult->review,
            outcome: $outcome,
            observedAt: $now,
        );

        // 11. Генерируем и записываем package-level предложения Г2 (`level_id = 2`) в `intel_review_sentences`.
        $sentences = $this->buildPackageReviewSentences($outcome, $saveResult->decisions);
        $sentencesWritten = $this->reviewSentences->replaceForPackageReview(
            epochMonth: $epochMonth,
            procurementId: $procurementId,
            subjectId: $resolvedSubjectId,
            packageReviewId: $saveResult->review->id,
            sentences: $sentences,
        );

        return new PackageReconcileResult(
            review: $saveResult->review,
            decisions: $saveResult->decisions,
            lotProfilesUpdated: $lotProfilesUpdated,
            reviewSentencesWritten: $sentencesWritten,
            reusedExisting: $saveResult->reusedExisting,
            takedownBlocked: false,
            excludedTakedownVersionsCount: $excludedTakedownVersions,
        );
    }

    /**
     * Применяет операторский override к решению сверки активного `PackageReview`.
     */
    public function applyOperatorOverride(
        string $packageReviewId,
        string $linkKey,
        LinkDecisionStatus $overrideStatus,
        int $operatorUserId,
        string $note,
    ): LinkDecisionRecord {
        return $this->linkDecisions->applyOperatorOverride(
            packageReviewId: $packageReviewId,
            linkKey: $linkKey,
            overrideStatus: $overrideStatus,
            operatorUserId: $operatorUserId,
            note: $note,
        );
    }

    private function evidenceFromDemandLine(
        DemandLine $line,
        string $sourceFamily,
        string $role,
        string $actor,
        ?string $contentHash,
    ): ReconcileEvidenceItem {
        $clauseRef = $line->sourcePositionNumber !== null && trim($line->sourcePositionNumber) !== ''
            ? sprintf('%s:%s', $sourceFamily, trim($line->sourcePositionNumber))
            : $line->lineKey;

        return new ReconcileEvidenceItem(
            sourceFamily: $sourceFamily,
            sourceOrigin: $line->sourceOrigin,
            evidenceId: $line->lineKey,
            name: $line->name,
            code: $line->code,
            objectRef: $this->extractObjectRefFromEvidenceRefs($line->evidenceRefs),
            lotId: null,
            documentId: $line->documentId,
            documentVersionId: $line->documentVersionId,
            documentTitle: $line->documentTitle,
            documentContentHash: $contentHash,
            clauseRef: $clauseRef,
            role: $role,
            actor: $actor,
            polarity: 'affirmed',
            demandKind: $line->demandKind,
            quantity: $line->quantity,
            isExecutedFact: true,
            evidenceRefs: $line->evidenceRefs,
        );
    }

    /**
     * @param  ActiveSynthesisRead  $synthesis
     * @param  list<ReconcileEvidenceItem>  $requirements
     * @param  list<ReconcileEvidenceItem>  $contractTerms
     * @param  list<ReconcileEvidenceItem>  $offerExamples
     * @param  list<ReconcileEvidenceItem>  $scheduleItems
     */
    private function extractEvidenceFromSynthesis(
        array $synthesis,
        ?string $docTitle,
        string $docContentHash,
        array &$requirements,
        array &$contractTerms,
        array &$offerExamples,
        array &$scheduleItems,
    ): void {
        $payload = $synthesis['payload'];
        if (! is_array($payload) || ! is_array($payload['sections'] ?? null)) {
            return;
        }

        $docId = $synthesis['document_id'];
        $docVerId = $synthesis['document_version_id'];
        $lotId = $synthesis['lot_id'];
        $synthesisId = $synthesis['synthesis_id']->value;

        foreach ($payload['sections'] as $section) {
            if (! is_array($section)) {
                continue;
            }
            $roleKey = is_string($section['role'] ?? null) ? $section['role'] : '';
            $statusKey = is_string($section['status'] ?? null) ? $section['status'] : '';
            if ($statusKey !== SectionStatusCode::Accepted->key() && $statusKey !== SectionStatusCode::Partial->key()) {
                continue;
            }

            $sectionPayload = is_array($section['payload'] ?? null) ? $section['payload'] : [];

            if ($roleKey === SectionRoleCode::TechSpec->key()) {
                $claims = $sectionPayload['active_claims'] ?? ($sectionPayload['claims'] ?? []);
                if (! is_array($claims)) {
                    continue;
                }
                foreach ($claims as $idx => $claim) {
                    if (! is_array($claim)) {
                        continue;
                    }
                    $item = $this->evidenceFromTechSpecClaim($claim, (int) $idx, $synthesisId, $docId, $docVerId, $lotId, $docTitle, $docContentHash);
                    if ($item === null) {
                        continue;
                    }
                    if ($item->isOfferExample()) {
                        $offerExamples[] = $item;
                    } else {
                        $requirements[] = $item;
                    }
                }

                continue;
            }

            if ($roleKey === SectionRoleCode::ContractDraft->key()) {
                $isExecutedFact = ($sectionPayload['is_executed_fact'] ?? false) === true;
                $terms = is_array($sectionPayload['terms'] ?? null) ? $sectionPayload['terms'] : [];
                foreach ($terms as $idx => $term) {
                    if (! is_array($term)) {
                        continue;
                    }
                    $ev = $this->evidenceFromContractTerm($term, (int) $idx, $isExecutedFact, $synthesisId, $docId, $docVerId, $lotId, $docTitle, $docContentHash);
                    if ($ev !== null) {
                        $contractTerms[] = $ev;
                    }
                }

                continue;
            }

            if ($roleKey === SectionRoleCode::Schedule->key()) {
                $entries = is_array($sectionPayload['schedule'] ?? null)
                    ? $sectionPayload['schedule']
                    : (is_array($sectionPayload['entries'] ?? null) ? $sectionPayload['entries'] : []);
                foreach ($entries as $idx => $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $ev = $this->evidenceFromScheduleEntry($entry, (int) $idx, $synthesisId, $docId, $docVerId, $lotId, $docTitle, $docContentHash);
                    if ($ev !== null) {
                        $scheduleItems[] = $ev;
                    }
                }

                continue;
            }

            if ($roleKey === SectionRoleCode::Kac->key() || $roleKey === SectionRoleCode::MarketplaceOffer->key()) {
                $items = is_array($sectionPayload['items'] ?? null) ? $sectionPayload['items'] : [];
                $existingKeys = [];
                foreach ($offerExamples as $existing) {
                    $existingKeys[$existing->documentVersionId.':'.$existing->name] = true;
                }
                foreach ($items as $idx => $rawOffer) {
                    if (! is_array($rawOffer)) {
                        continue;
                    }
                    $ev = $this->evidenceFromOfferItem($rawOffer, (int) $idx, $roleKey, $synthesisId, $docId, $docVerId, $lotId, $docTitle, $docContentHash);
                    if ($ev === null) {
                        continue;
                    }
                    $dedupeKey = $ev->documentVersionId.':'.$ev->name;
                    if (isset($existingKeys[$dedupeKey])) {
                        continue;
                    }
                    $existingKeys[$dedupeKey] = true;
                    $offerExamples[] = $ev;
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $rawOffer
     */
    private function evidenceFromOfferItem(
        array $rawOffer,
        int $index,
        string $roleKey,
        string $synthesisId,
        int $docId,
        int $docVerId,
        ?int $lotId,
        ?string $docTitle,
        string $docContentHash,
    ): ?ReconcileEvidenceItem {
        $name = is_string($rawOffer['name'] ?? null) ? trim($rawOffer['name']) : '';
        if ($name === '') {
            return null;
        }

        $offerId = is_string($rawOffer['id'] ?? null) && trim($rawOffer['id']) !== '' ? trim($rawOffer['id']) : 'offer_'.($index + 1);
        $itemRole = is_string($rawOffer['role'] ?? null) ? strtolower(trim($rawOffer['role'])) : 'offer';
        if ($itemRole !== 'offer' && $itemRole !== 'example') {
            $itemRole = 'offer';
        }

        $quantity = null;
        $qtyRaw = $rawOffer['quantity'] ?? null;
        $unitRaw = is_string($rawOffer['unit_raw'] ?? null) ? $rawOffer['unit_raw'] : (is_string($rawOffer['unit'] ?? null) ? $rawOffer['unit'] : null);
        if ((is_string($qtyRaw) || is_int($qtyRaw) || is_float($qtyRaw)) && $unitRaw !== null) {
            $quantity = $this->quantityNormalizer->normalize(
                quantity: (string) $qtyRaw,
                unitRaw: $unitRaw,
            );
        }

        return new ReconcileEvidenceItem(
            sourceFamily: $roleKey,
            sourceOrigin: $roleKey === SectionRoleCode::MarketplaceOffer->key()
                ? DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER
                : DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER,
            evidenceId: $offerId,
            name: $name,
            code: is_string($rawOffer['article'] ?? null) ? trim($rawOffer['article']) : null,
            objectRef: null,
            lotId: $lotId,
            documentId: $docId,
            documentVersionId: $docVerId,
            documentTitle: $docTitle,
            documentContentHash: $docContentHash,
            clauseRef: $this->extractClauseRef($rawOffer, $offerId),
            role: $itemRole,
            actor: 'unknown',
            polarity: 'affirmed',
            demandKind: DemandKind::OfferExample,
            quantity: $quantity,
            isExecutedFact: false,
            evidenceRefs: ['synthesis:'.$synthesisId, $offerId],
        );
    }

    /**
     * @param  array<array-key, mixed>  $claim
     */
    private function evidenceFromTechSpecClaim(
        array $claim,
        int $index,
        string $synthesisId,
        int $docId,
        int $docVerId,
        ?int $lotId,
        ?string $docTitle,
        string $docContentHash,
    ): ?ReconcileEvidenceItem {
        $name = is_string($claim['item'] ?? null) ? trim($claim['item']) : (is_string($claim['name'] ?? null) ? trim($claim['name']) : '');
        if ($name === '') {
            return null;
        }

        $role = is_string($claim['role'] ?? null) ? strtolower(trim($claim['role'])) : 'required';
        $actor = is_string($claim['actor'] ?? null) ? strtolower(trim($claim['actor'])) : 'unknown';
        $polarity = is_string($claim['polarity'] ?? null) ? strtolower(trim($claim['polarity'])) : 'affirmed';
        if ($polarity === 'negated') {
            return null;
        }

        $claimId = is_string($claim['id'] ?? null) && trim($claim['id']) !== '' ? trim($claim['id']) : 'claim_'.($index + 1);
        $objectRef = is_string($claim['object_ref'] ?? null) ? trim($claim['object_ref']) : null;
        $claimLotId = is_int($claim['lot_id'] ?? null) ? $claim['lot_id'] : $lotId;
        $clauseRef = $this->extractClauseRef($claim, $claimId);

        $quantity = null;
        $qtyRaw = $claim['quantity'] ?? ($claim['value'] ?? null);
        $unitRaw = is_string($claim['unit'] ?? null) ? $claim['unit'] : (is_string($claim['unit_raw'] ?? null) ? $claim['unit_raw'] : null);
        if ((is_string($qtyRaw) || is_int($qtyRaw) || is_float($qtyRaw)) && $unitRaw !== null) {
            $quantity = $this->quantityNormalizer->normalize(
                quantity: (string) $qtyRaw,
                unitRaw: $unitRaw,
            );
        }

        $demandKind = match (true) {
            $role === 'offer' || $role === 'example' => DemandKind::OfferExample,
            $actor === 'customer' => DemandKind::WorkOnly,
            default => DemandKind::Supply,
        };

        $evidenceRefs = ['synthesis:'.$synthesisId, $claimId];
        if (is_array($claim['evidence'] ?? null)) {
            foreach ($claim['evidence'] as $ev) {
                if (is_array($ev) && is_string($ev['fragment_id'] ?? null)) {
                    $evidenceRefs[] = 'fragment:'.$ev['fragment_id'];
                }
            }
        }

        return new ReconcileEvidenceItem(
            sourceFamily: 'tech_spec',
            sourceOrigin: 'intel_tech_spec',
            evidenceId: $claimId,
            name: $name,
            code: is_string($claim['code'] ?? null) ? trim($claim['code']) : null,
            objectRef: $objectRef,
            lotId: $claimLotId,
            documentId: $docId,
            documentVersionId: $docVerId,
            documentTitle: $docTitle,
            documentContentHash: $docContentHash,
            clauseRef: $clauseRef,
            role: $role,
            actor: $actor,
            polarity: $polarity,
            demandKind: $demandKind,
            quantity: $quantity,
            isExecutedFact: true,
            evidenceRefs: array_values(array_unique($evidenceRefs)),
        );
    }

    /**
     * @param  array<array-key, mixed>  $term
     */
    private function evidenceFromContractTerm(
        array $term,
        int $index,
        bool $isExecutedFact,
        string $synthesisId,
        int $docId,
        int $docVerId,
        ?int $lotId,
        ?string $docTitle,
        string $docContentHash,
    ): ?ReconcileEvidenceItem {
        $termId = is_string($term['id'] ?? null) && trim($term['id']) !== '' ? trim($term['id']) : 'term_'.($index + 1);
        $actor = is_string($term['actor'] ?? null) ? strtolower(trim($term['actor'])) : 'unknown';
        $subject = is_string($term['item'] ?? null)
            ? trim($term['item'])
            : (is_string($term['action'] ?? null) ? trim($term['action']) : (is_string($term['kind'] ?? null) ? trim($term['kind']) : ''));

        if ($subject === '' && $actor === 'unknown') {
            return null;
        }

        $objectRef = is_string($term['object_ref'] ?? null) ? trim($term['object_ref']) : null;
        $termLotId = is_int($term['lot_id'] ?? null) ? $term['lot_id'] : $lotId;
        $clauseRef = $this->extractClauseRef($term, $termId);

        $quantity = null;
        $qtyRaw = $term['quantity'] ?? null;
        $unitRaw = is_string($term['unit'] ?? null) ? $term['unit'] : (is_string($term['unit_raw'] ?? null) ? $term['unit_raw'] : null);
        if ((is_string($qtyRaw) || is_int($qtyRaw) || is_float($qtyRaw)) && $unitRaw !== null) {
            $quantity = $this->quantityNormalizer->normalize(
                quantity: (string) $qtyRaw,
                unitRaw: $unitRaw,
            );
        }

        return new ReconcileEvidenceItem(
            sourceFamily: 'contract_draft',
            sourceOrigin: $isExecutedFact ? 'intel_contract_executed' : 'intel_contract_draft',
            evidenceId: $termId,
            name: $subject !== '' ? $subject : 'поставка оборудования',
            code: null,
            objectRef: $objectRef,
            lotId: $termLotId,
            documentId: $docId,
            documentVersionId: $docVerId,
            documentTitle: $docTitle,
            documentContentHash: $docContentHash,
            clauseRef: $clauseRef,
            role: 'required',
            actor: $actor,
            polarity: 'affirmed',
            demandKind: $actor === 'customer' ? DemandKind::WorkOnly : DemandKind::Supply,
            quantity: $quantity,
            isExecutedFact: $isExecutedFact,
            evidenceRefs: ['synthesis:'.$synthesisId, $termId],
        );
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function evidenceFromScheduleEntry(
        array $entry,
        int $index,
        string $synthesisId,
        int $docId,
        int $docVerId,
        ?int $lotId,
        ?string $docTitle,
        string $docContentHash,
    ): ?ReconcileEvidenceItem {
        $entryId = is_string($entry['id'] ?? null) && trim($entry['id']) !== '' ? trim($entry['id']) : 'sched_'.($index + 1);
        $label = is_string($entry['stage_label'] ?? null)
            ? trim($entry['stage_label'])
            : (is_string($entry['description'] ?? null) ? trim($entry['description']) : (is_string($entry['stage_key'] ?? null) ? trim($entry['stage_key']) : ''));
        if ($label === '') {
            return null;
        }

        $anchorEvent = is_string($entry['anchor_event'] ?? null) ? trim($entry['anchor_event']) : null;
        $endDate = is_string($entry['end_date'] ?? null) ? trim($entry['end_date']) : null;
        $startDate = is_string($entry['start_date'] ?? null) ? trim($entry['start_date']) : null;
        $durationText = is_string($entry['duration_text'] ?? null) ? trim($entry['duration_text']) : null;
        $relativeWithoutAnchor = ($anchorEvent !== null && $startDate === null && $endDate === null);

        return new ReconcileEvidenceItem(
            sourceFamily: 'schedule',
            sourceOrigin: 'intel_schedule',
            evidenceId: $entryId,
            name: $label,
            code: null,
            objectRef: is_string($entry['object_ref'] ?? null) ? trim($entry['object_ref']) : null,
            lotId: is_int($entry['lot_id'] ?? null) ? $entry['lot_id'] : $lotId,
            documentId: $docId,
            documentVersionId: $docVerId,
            documentTitle: $docTitle,
            documentContentHash: $docContentHash,
            clauseRef: $this->extractClauseRef($entry, $entryId),
            role: 'required',
            actor: 'contractor',
            polarity: 'affirmed',
            demandKind: DemandKind::WorkOnly,
            quantity: null,
            isExecutedFact: false,
            evidenceRefs: ['synthesis:'.$synthesisId, $entryId],
            meta: [
                'stage_key' => is_string($entry['stage_key'] ?? null) ? trim($entry['stage_key']) : $entryId,
                'anchor_event' => $anchorEvent,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'duration_text' => $durationText,
                'relative_without_anchor' => $relativeWithoutAnchor,
            ],
        );
    }

    private function syncLotProfiles(
        int $procurementId,
        PackageReviewRecord $review,
        ClassificationOutcome $outcome,
        DateTimeImmutable $observedAt,
    ): int {
        $lots = $this->inputs->loadLotsForProcurement($procurementId);
        $updates = [];

        if ($lots !== []) {
            foreach ($lots as $lot) {
                $lotId = $lot['id'];
                $lotItems = array_values(array_filter(
                    $outcome->reconciledItems,
                    static fn (array $item): bool => ($item['lot_id'] ?? null) === $lotId,
                ));
                $lotConflicts = count(array_filter(
                    $lotItems,
                    static fn (array $item): bool => ($item['status'] ?? null) === LinkDecisionStatus::Conflict->value,
                ));
                $lotLinked = count(array_filter(
                    $lotItems,
                    static fn (array $item): bool => ($item['status'] ?? null) === LinkDecisionStatus::Linked->value,
                ));

                $updates[] = new LotProfileReviewUpdate(
                    procurementId: $procurementId,
                    lotId: $lotId,
                    lotExternalKey: LotProfileInput::externalKeyForLot($lot['lot_number'], $lot['lot_guid']),
                    binding: LotProfileBindingCode::ExplicitLot,
                    coveragePatch: [
                        'package_reconciled' => true,
                        'package_review_id' => $review->id,
                        'lot_items_count' => count($lotItems),
                        'lot_conflicts_count' => $lotConflicts,
                        'procurement_conflicts_count' => $review->conflictsCount,
                    ],
                    packageReviewSummary: [
                        'package_review_id' => $review->id,
                        'source_package_fingerprint' => $review->sourcePackageFingerprint,
                        'rules_version' => $review->rulesVersion,
                        'lot_items_count' => count($lotItems),
                        'lot_linked_count' => $lotLinked,
                        'lot_conflicts_count' => $lotConflicts,
                        'procurement_conflicts_count' => $review->conflictsCount,
                        'demand_lines_count' => $review->demandLinesCount,
                        'has_conflicts' => $lotConflicts > 0 || $review->conflictsCount > 0,
                        'reconciled_at' => CarbonImmutable::instance($observedAt)->utc()->format('Y-m-d\TH:i:s\Z'),
                    ],
                    observedAt: $observedAt,
                    lotNumber: $lot['lot_number'],
                    title: $lot['subject'],
                    initialPrice: $lot['initial_price'],
                    currency: $lot['currency'],
                    status: $lot['status'],
                    okpd2Code: $lot['okpd2_code'],
                );
            }
        } else {
            $updates[] = new LotProfileReviewUpdate(
                procurementId: $procurementId,
                lotId: null,
                lotExternalKey: LotProfileInput::SINGLE_PROCUREMENT_EXTERNAL_KEY,
                binding: LotProfileBindingCode::SingleProcurementScope,
                coveragePatch: [
                    'package_reconciled' => true,
                    'package_review_id' => $review->id,
                    'demand_lines_count' => $review->demandLinesCount,
                    'procurement_conflicts_count' => $review->conflictsCount,
                ],
                packageReviewSummary: [
                    'package_review_id' => $review->id,
                    'source_package_fingerprint' => $review->sourcePackageFingerprint,
                    'rules_version' => $review->rulesVersion,
                    'linked_count' => $outcome->linkedCount,
                    'conflicts_count' => $review->conflictsCount,
                    'unresolved_count' => $outcome->unresolvedCount,
                    'demand_lines_count' => $review->demandLinesCount,
                    'confirmed_supply_totals' => $outcome->confirmedSupplyTotals,
                    'has_conflicts' => $review->conflictsCount > 0,
                    'reconciled_at' => CarbonImmutable::instance($observedAt)->utc()->format('Y-m-d\TH:i:s\Z'),
                ],
                observedAt: $observedAt,
            );
        }

        return $this->lotProfiles->updateFromPackageReview($procurementId, $updates);
    }

    /**
     * Генерирует проверенные предложения уровня пакета Г2 (`level_id = 2`) шаблоном по принятым решениям
     * и прогоняет каждое предложение через `PiiRedactor` (152-ФЗ).
     *
     * @param  list<LinkDecisionRecord>  $savedDecisions
     * @return list<PackageReviewSentenceInput>
     */
    private function buildPackageReviewSentences(
        ClassificationOutcome $outcome,
        array $savedDecisions,
    ): array {
        $sentences = [];
        $ordinal = 0;

        // 1. Факты подтверждённых связанных позиций (`mode_id = 1`).
        foreach ($outcome->reconciledItems as $item) {
            if (($item['status'] ?? null) !== LinkDecisionStatus::Linked->value) {
                continue;
            }
            $name = is_string($item['name'] ?? null) ? $item['name'] : 'Позиция';
            $qty = is_string($item['resolved_quantity'] ?? null) ? $item['resolved_quantity'] : null;
            $unit = is_string($item['resolved_unit'] ?? null) ? $item['resolved_unit'] : '';
            $refs = is_array($item['evidence_refs'] ?? null)
                ? array_values(array_filter($item['evidence_refs'], 'is_string'))
                : [];
            $refBadge = $refs !== [] ? ' ['.implode(', ', array_slice($refs, 0, 4)).']' : '';
            $objectPart = is_string($item['object_ref'] ?? null) && trim($item['object_ref']) !== ''
                ? sprintf(' (%s)', trim($item['object_ref']))
                : '';

            $rawText = sprintf(
                'По позиции «%s»%s подтверждена потребность%s%s.',
                $name,
                $objectPart,
                $qty !== null ? sprintf(' %s %s', $qty, trim($unit)) : '',
                $refBadge,
            );

            if (($item['customer_supplied'] ?? false) === true) {
                $rawText .= ($item['contract_is_draft'] ?? false) === true
                    ? ' По проекту договора передаёт заказчик (исключено из поставки подрядчика).'
                    : ' Передаёт заказчик (исключено из поставки подрядчика).';
            }

            $versionIds = is_array($item['document_version_ids'] ?? null)
                ? array_values(array_filter($item['document_version_ids'], 'is_int'))
                : [];

            $sentences[] = $this->redactSentence(
                ordinal: ++$ordinal,
                modeId: PackageReviewSentenceInput::MODE_FACT,
                rawText: $rawText,
                factRefs: $refs,
                issueRefs: [],
                versionIds: $versionIds,
            );
        }

        // 2. Расчётные итоги подтверждённых поставок (`mode_id = 2`, строго без offer_example и конфликтов).
        foreach ($outcome->confirmedSupplyTotals as $dimTotal) {
            $rawText = sprintf(
                'Подтверждённый объём поставки (%s): %s %s по %d позициям (без справочных КП/маркетплейсов).',
                $dimTotal['dimension'],
                $dimTotal['total_si'],
                $dimTotal['base_si_unit'],
                count($dimTotal['item_keys']),
            );
            $sentences[] = $this->redactSentence(
                ordinal: ++$ordinal,
                modeId: PackageReviewSentenceInput::MODE_CALCULATION,
                rawText: $rawText,
                factRefs: $dimTotal['item_keys'],
                issueRefs: [],
                versionIds: [],
            );
        }

        // 3. Относительные сроки графика (`mode_id = 1` / `mode_id = 3`).
        foreach ($outcome->scheduleNotes as $note) {
            $desc = is_string($note['description'] ?? null) ? $note['description'] : 'Этап';
            $evId = is_string($note['evidence_id'] ?? null) ? $note['evidence_id'] : 'schedule';
            $verIds = is_int($note['document_version_id'] ?? null) ? [$note['document_version_id']] : [];

            if (($note['relative_without_anchor'] ?? false) === true) {
                $duration = is_string($note['duration_text'] ?? null) ? $note['duration_text'] : $desc;
                $anchor = is_string($note['anchor_event'] ?? null) ? $note['anchor_event'] : 'опорного события';
                $rawText = sprintf(
                    'Срок по графику [%s]: %s от «%s»; календарная дата не вычисляется без даты события.',
                    $evId,
                    $duration,
                    $anchor,
                );
                $sentences[] = $this->redactSentence(
                    ordinal: ++$ordinal,
                    modeId: PackageReviewSentenceInput::MODE_QUESTION,
                    rawText: $rawText,
                    factRefs: [$evId],
                    issueRefs: ['relative_term_without_anchor'],
                    versionIds: $verIds,
                );
            }
        }

        // 4. Конфликты (`mode_id = 4`) и вопросы (`mode_id = 3`) из сохранённых решений.
        foreach ($savedDecisions as $decision) {
            $verIds = self::extractVersionIdsFromDecision($decision);

            if ($decision->status === LinkDecisionStatus::Conflict) {
                $conflictText = $decision->questionText ?? sprintf(
                    'Обнаружен конфликт сверки (%s) по связи «%s».',
                    $decision->conflictKind ?? 'conflict',
                    $decision->linkKey,
                );
                $sentences[] = $this->redactSentence(
                    ordinal: ++$ordinal,
                    modeId: PackageReviewSentenceInput::MODE_CONFLICT,
                    rawText: $conflictText,
                    factRefs: [$decision->linkKey],
                    issueRefs: [$decision->conflictKind ?? 'conflict'],
                    versionIds: $verIds,
                );
            } elseif ($decision->status === LinkDecisionStatus::Unresolved && $decision->questionText !== null) {
                $sentences[] = $this->redactSentence(
                    ordinal: ++$ordinal,
                    modeId: PackageReviewSentenceInput::MODE_QUESTION,
                    rawText: $decision->questionText,
                    factRefs: [$decision->linkKey],
                    issueRefs: [$decision->conflictKind ?? 'unresolved'],
                    versionIds: $verIds,
                );
            }
        }

        return $sentences;
    }

    /**
     * @param  list<string>  $factRefs
     * @param  list<string>  $issueRefs
     * @param  list<int>  $versionIds
     */
    private function redactSentence(
        int $ordinal,
        int $modeId,
        string $rawText,
        array $factRefs,
        array $issueRefs,
        array $versionIds,
    ): PackageReviewSentenceInput {
        $redacted = $this->piiRedactor->redactText($rawText);
        $cleanText = $redacted->text ?? $rawText;
        $piiCode = PiiStateCode::fromKey($redacted->piiState->value);

        return new PackageReviewSentenceInput(
            sentenceOrdinal: $ordinal,
            modeId: $modeId,
            text: mb_substr(trim($cleanText), 0, 400, 'UTF-8'),
            piiState: $piiCode,
            factRefs: array_values(array_unique($factRefs)),
            issueRefs: array_values(array_unique($issueRefs)),
            referencedDocumentVersionIds: $versionIds,
        );
    }

    /**
     * @param  array<int, array{document_id: int, document_version_id: int, title: ?string, extension: ?string, content_hash: ?string}>  $activeDocs
     * @param  list<ActiveSynthesisRead>  $syntheses
     * @param  list<array<string, mixed>>  $serializedDemandLines
     * @param  array<int, true>  $redactedVersionIds
     * @param  list<LinkDecisionInput>  $decisions
     */
    private function computeSourcePackageFingerprint(
        SubjectKindCode $subjectKind,
        int $subjectId,
        int $procurementId,
        ?int $lotId,
        array $activeDocs,
        array $syntheses,
        array $serializedDemandLines,
        array $redactedVersionIds,
        array $decisions,
    ): string {
        $docVector = [];
        foreach ($activeDocs as $verId => $doc) {
            $docVector[] = [
                'document_id' => $doc['document_id'],
                'document_version_id' => $verId,
                'content_hash' => $doc['content_hash'],
            ];
        }
        usort($docVector, static fn (array $a, array $b): int => $a['document_version_id'] <=> $b['document_version_id']);

        $synthVector = [];
        foreach ($syntheses as $syn) {
            $synthVector[] = [
                'synthesis_id' => $syn['synthesis_id']->value,
                'document_version_id' => $syn['document_version_id'],
                'payload_sha256' => $syn['payload_sha256']->hex,
            ];
        }
        usort($synthVector, static fn (array $a, array $b): int => strcmp($a['synthesis_id'], $b['synthesis_id']));

        $decisionVector = array_map(
            static fn (LinkDecisionInput $d): array => [
                'link_key' => $d->linkKey,
                'status' => $d->status->value,
                'conflict_kind' => $d->conflictKind,
                'source_versions_hash' => $d->sourceVersionsHash,
                'override_is_stale' => $d->overrideIsStale,
            ],
            $decisions,
        );

        $redactedList = array_keys($redactedVersionIds);
        sort($redactedList, SORT_NUMERIC);

        return hash('sha256', CanonicalJson::encode([
            'rules_version' => ConflictClassifier::RULES_VERSION,
            'subject_kind' => $subjectKind->value,
            'subject_id' => $subjectId,
            'procurement_id' => $procurementId,
            'lot_id' => $lotId,
            'documents' => $docVector,
            'syntheses' => $synthVector,
            'redacted_versions' => $redactedList,
            'demand_lines_sha256' => hash('sha256', CanonicalJson::encode($serializedDemandLines)),
            'decisions' => $decisionVector,
        ]));
    }

    /**
     * @param  list<string>  $evidenceRefs
     */
    private function extractObjectRefFromEvidenceRefs(array $evidenceRefs): ?string
    {
        foreach ($evidenceRefs as $ref) {
            if (str_starts_with($ref, 'zone:') || str_starts_with($ref, 'object:')) {
                $val = trim(substr($ref, strpos($ref, ':') + 1));
                if ($val !== '') {
                    return $val;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $source
     */
    private function extractClauseRef(array $source, string $fallback): string
    {
        if (is_string($source['clause_ref'] ?? null) && trim($source['clause_ref']) !== '') {
            return trim($source['clause_ref']);
        }
        if (is_array($source['evidence'] ?? null)) {
            foreach ($source['evidence'] as $ev) {
                if (is_array($ev) && is_string($ev['fragment_id'] ?? null) && trim($ev['fragment_id']) !== '') {
                    return trim($ev['fragment_id']);
                }
            }
        }

        return $fallback;
    }

    /**
     * @return list<int>
     */
    private static function extractVersionIdsFromDecision(LinkDecisionRecord $decision): array
    {
        $ids = [];
        foreach ([$decision->leftEvidenceRef, $decision->rightEvidenceRef] as $side) {
            if (is_array($side) && is_int($side['document_version_id'] ?? null) && $side['document_version_id'] > 0) {
                $ids[$side['document_version_id']] = true;
            }
        }
        $list = array_keys($ids);
        sort($list, SORT_NUMERIC);

        return $list;
    }
}
