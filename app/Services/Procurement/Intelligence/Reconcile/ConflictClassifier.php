<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Reconcile;

use App\Dto\Procurement\Intelligence\Demand\EstimateDuplicateCluster;
use App\Dto\Procurement\Intelligence\Demand\NormalizedQuantity;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionInput;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkRelationCode;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Demand\QuantityNormalizer;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Детерминированный классификатор сверки пакета закупки (05.3, S05).
 *
 * Инварианты:
 * - ТЗ / спецификация требует позицию X, в смете её нет -> `conflict` / `missing_in_estimate`;
 * - расхождение количества между действующими документами (например, 10 шт vs 12 шт) -> `conflict` / `quantity_mismatch`
 *   с сохранением обеих сторон, вопросом и `resolved_quantity = null` (НИКОГДА не усредняется молча!);
 * - `marketplace_offer` / `kac` (`offer_example`) НИКОГДА не закрывает дефицит сметы и НИКОГДА не суммируется с `supply`;
 * - позиции на разных объектах/этажах или в разных лотах никогда не склеиваются;
 * - условия `contract_draft` (`customer_supplied`, неисполненный проект) применяются строго в пределах своей области;
 * - ручной операторский override сохраняется активным при совпадении `source_versions_hash` и помечается
 *   устаревшим (`override_is_stale = true`, `override_stale_reason = 'source_version_changed'`) при смене версии источника.
 */
final readonly class ConflictClassifier
{
    public const string RULES_VERSION = 'reconcile/1';

    /** @var list<string> */
    private const array OPERATION_STOP_WORDS = [
        'поставка',
        'поставить',
        'монтаж',
        'установка',
        'установить',
        'замена',
        'заменить',
        'демонтаж',
        'демонтировать',
        'прокладка',
        'проложить',
        'устройство',
        'выполнить',
        'выполнение',
        'приобретение',
        'оборудования',
        'оборудование',
        'материалов',
        'материалы',
        'работы',
        'работ',
        'на',
        'для',
        'в',
        'по',
        'с',
        'из',
        'и',
        'от',
        'до',
    ];

    /**
     * Выполняет полную классификацию связей и конфликтов по нормализованным входам пакета.
     *
     * @param  list<ReconcileEvidenceItem>  $requirements  Обязательные/заявленные требования ТЗ и спецификаций
     * @param  list<ReconcileEvidenceItem>  $estimateItems  Канонические строки ЛСР/ВОР (БЕЗ `offer_example` и `SummaryTotal`)
     * @param  list<ReconcileEvidenceItem>  $contractTerms  Условия проекта договора / действующего договора (`actor`, `quantity`, etc.)
     * @param  list<ReconcileEvidenceItem>  $offerExamples  Предложения `marketplace_offer` / `kac` (изолированы от supply и покрытия!)
     * @param  list<ReconcileEvidenceItem>  $scheduleItems  Записи графика поставок/работ
     * @param  list<EstimateDuplicateCluster>  $duplicateClusters  Кластеры дублей форматов ЛСР
     * @param  array<string, LinkDecisionRecord>  $existingOverrides  Сохранённые операторские overrides по `link_key`
     */
    public function classify(
        array $requirements,
        array $estimateItems,
        array $contractTerms = [],
        array $offerExamples = [],
        array $scheduleItems = [],
        array $duplicateClusters = [],
        array $existingOverrides = [],
    ): ClassificationOutcome {
        // Жёсткая санитизация: даже если вызывающий код по ошибке передал offer_example в estimateItems/requirements,
        // они немедленно изолируются и НИКОГДА не закрывают дефицит и не суммируются с supply.
        $cleanRequirements = [];
        $isolatedOffers = [];
        foreach ($requirements as $req) {
            if ($req->isOfferExample()) {
                $isolatedOffers[] = $req;

                continue;
            }
            $cleanRequirements[] = $req;
        }

        $cleanEstimates = [];
        foreach ($estimateItems as $est) {
            if ($est->isOfferExample()) {
                $isolatedOffers[] = $est;

                continue;
            }
            $cleanEstimates[] = $est;
        }
        foreach ($offerExamples as $offer) {
            $isolatedOffers[] = $offer;
        }

        /** @var array<string, LinkDecisionInput> $decisionsByKey */
        $decisionsByKey = [];
        /** @var list<array<string, mixed>> $reconciledItems */
        $reconciledItems = [];
        /** @var array<int, true> $matchedEstimateIndices */
        $matchedEstimateIndices = [];
        /** @var array<string, array{dimension: string, base_si_unit: string, total_si: numeric-string, item_keys: list<string>}> $confirmedSupplyTotals */
        $confirmedSupplyTotals = [];
        /** @var list<string> $questions */
        $questions = [];

        // 1. Группируем требования (ТЗ + спецификация) по нормализованному предмету + объекту + лоту.
        $requirementGroups = $this->groupRequirements($cleanRequirements);

        foreach ($requirementGroups as $group) {
            $primaryReq = $group[0];
            $coreKey = self::buildItemCoreKey($primaryReq->name, $primaryReq->code);
            $linkKey = self::buildLinkKey('req', $coreKey, $primaryReq->objectRef, $primaryReq->lotId);

            // Сначала проверяем внутреннее расхождение между двумя действующими требованиями одной позиции
            // (например, ТЗ 5 шт vs Спецификация 6 шт или договор 5 шт vs предшествующий проект 6 шт).
            $internalConflict = $this->evaluateMultipleRequirements($linkKey, $group, $existingOverrides);
            if ($internalConflict !== null) {
                $decisionsByKey[$linkKey] = $internalConflict['decision'];
                $reconciledItems[] = $internalConflict['item_summary'];
                if ($internalConflict['decision']->questionText !== null) {
                    $questions[] = $internalConflict['decision']->questionText;
                }

                continue;
            }

            // Ищем совпадающие сметные строки (СТРОГО среди cleanEstimates, НЕ offer_example!).
            $matchedIndices = $this->findMatchingEstimateIndices($primaryReq, $cleanEstimates);
            $matchedEstimates = [];
            foreach ($matchedIndices as $idx) {
                if (isset($cleanEstimates[$idx])) {
                    $matchedEstimateIndices[$idx] = true;
                    $matchedEstimates[] = $cleanEstimates[$idx];
                }
            }

            // Ищем релевантные условия проекта договора / контракта для этой области.
            $matchingContractTerm = $this->findMatchingContractTerm($primaryReq, $contractTerms);

            $evaluated = $this->evaluateRequirementAgainstEstimates(
                linkKey: $linkKey,
                requirement: $primaryReq,
                allRequirementsInGroup: $group,
                matchedEstimates: $matchedEstimates,
                contractTerm: $matchingContractTerm,
                existingOverride: $existingOverrides[$linkKey] ?? null,
            );

            $decisionsByKey[$linkKey] = $evaluated['decision'];
            $reconciledItems[] = $evaluated['item_summary'];
            if ($evaluated['decision']->questionText !== null) {
                $questions[] = $evaluated['decision']->questionText;
            }

            if ($evaluated['confirmed_supply'] !== null) {
                $this->accumulateSupplyTotal(
                    $confirmedSupplyTotals,
                    $evaluated['confirmed_supply']['quantity'],
                    $linkKey,
                );
            }
        }

        // 2. Непривязанные к ТЗ канонические сметные позиции (ЛСР-поставки) учитываем в сводке без конфликта,
        // если они не являются customer_supplied и не противоречат договору.
        foreach ($cleanEstimates as $idx => $est) {
            if (isset($matchedEstimateIndices[$idx])) {
                continue;
            }

            $matchingContractTerm = $this->findMatchingContractTerm($est, $contractTerms);
            $effectiveActor = $this->resolveEffectiveActor($est->actor, $matchingContractTerm?->actor);
            $isCustomerSupplied = $effectiveActor === 'customer' || $est->isCustomerSupplied();

            $coreKey = self::buildItemCoreKey($est->name, $est->code);
            $itemKey = self::buildLinkKey('est', $coreKey, $est->objectRef, $est->lotId);

            if ($matchingContractTerm !== null) {
                $versionsHash = self::computeVersionsHash([$est, $matchingContractTerm]);
                $baseDecision = new LinkDecisionInput(
                    linkKey: $itemKey,
                    status: $this->hasActorConflict($est->actor, $matchingContractTerm->actor)
                        ? LinkDecisionStatus::Conflict
                        : LinkDecisionStatus::Linked,
                    conflictKind: $this->hasActorConflict($est->actor, $matchingContractTerm->actor)
                        ? ConflictKind::ActorConflict->value
                        : null,
                    relation: $this->hasActorConflict($est->actor, $matchingContractTerm->actor)
                        ? LinkRelationCode::Contradicts
                        : LinkRelationCode::Clarifies,
                    leftEvidenceRef: $est->toEvidenceRefArray(),
                    rightEvidenceRef: $matchingContractTerm->toEvidenceRefArray(),
                    sourceVersionsHash: $versionsHash,
                    ruleVersion: self::RULES_VERSION,
                    questionText: $this->hasActorConflict($est->actor, $matchingContractTerm->actor)
                        ? sprintf(
                            'Конфликт стороны поставки по позиции «%s»: смета [%s] (%s) vs договор [%s] (%s). Требуется уточнить сторону поставки.',
                            $est->name,
                            $est->clauseRef ?? $est->evidenceId,
                            $est->actor,
                            $matchingContractTerm->clauseRef ?? $matchingContractTerm->evidenceId,
                            $matchingContractTerm->actor,
                        )
                        : null,
                    note: $isCustomerSupplied
                        ? ($matchingContractTerm->isExecutedFact ? 'Поставка заказчика по договору.' : 'По проекту договора передаёт заказчик (не факт исполнения).')
                        : null,
                );

                $finalDecision = $this->applyExistingOverride($baseDecision, $existingOverrides[$itemKey] ?? null);
                $decisionsByKey[$itemKey] = $finalDecision;
                if ($finalDecision->questionText !== null) {
                    $questions[] = $finalDecision->questionText;
                }
            }

            $reconciledItems[] = [
                'link_key' => $itemKey,
                'name' => $est->name,
                'object_ref' => $est->objectRef,
                'lot_id' => $est->lotId,
                'status' => isset($decisionsByKey[$itemKey]) ? $decisionsByKey[$itemKey]->status->value : LinkDecisionStatus::Linked->value,
                'conflict_kind' => isset($decisionsByKey[$itemKey]) ? $decisionsByKey[$itemKey]->conflictKind : null,
                'effective_actor' => $effectiveActor,
                'customer_supplied' => $isCustomerSupplied,
                'contract_is_draft' => $matchingContractTerm !== null ? ! $matchingContractTerm->isExecutedFact : null,
                'resolved_quantity' => $est->quantity?->valueSi,
                'resolved_unit' => $est->quantity !== null ? ($est->quantity->unitBase ?? $est->quantity->unitRaw) : null,
                'demand_kind' => $isCustomerSupplied ? DemandKind::WorkOnly->value : $est->demandKind->value,
                'evidence_refs' => array_values(array_unique([
                    $est->evidenceId,
                    ...($matchingContractTerm !== null ? [$matchingContractTerm->evidenceId] : []),
                ])),
                'document_version_ids' => self::collectVersionIds([$est, $matchingContractTerm]),
            ];

            if (
                ! $isCustomerSupplied
                && $est->demandKind === DemandKind::Supply
                && $est->quantity !== null
                && $est->quantity->isSummable
                && ! $est->quantity->isDeductible
                && (! isset($decisionsByKey[$itemKey]) || $decisionsByKey[$itemKey]->status !== LinkDecisionStatus::Conflict)
            ) {
                $this->accumulateSupplyTotal($confirmedSupplyTotals, $est->quantity, $itemKey);
            }
        }

        // 3. Кластеры дублей форматов ЛСР (`excluded_duplicate` vs `unresolved` для спорных дублей).
        foreach ($duplicateClusters as $cluster) {
            if ($cluster->status === DuplicateClusterStatus::Canonical && $cluster->duplicateEstimateIds === []) {
                continue;
            }

            if ($cluster->status === DuplicateClusterStatus::Disputed) {
                $linkKey = 'dup:'.$cluster->clusterKey;
                $leftRef = [
                    'cluster_key' => $cluster->clusterKey,
                    'member_estimate_ids' => $cluster->memberEstimateIds,
                    'dispute_reason' => $cluster->disputeReason,
                ];
                $versionsHash = hash('sha256', CanonicalJson::encode($leftRef));
                $question = sprintf(
                    'Спорный кластер дублей смет (%s, причина: %s): требуется подтверждение канонического источника.',
                    $cluster->clusterKey,
                    $cluster->disputeReason ?? 'disputed_duplicate',
                );
                $base = new LinkDecisionInput(
                    linkKey: $linkKey,
                    status: LinkDecisionStatus::Unresolved,
                    conflictKind: ConflictKind::DisputedDuplicate->value,
                    relation: LinkRelationCode::DuplicateFormat,
                    leftEvidenceRef: $leftRef,
                    rightEvidenceRef: null,
                    sourceVersionsHash: $versionsHash,
                    ruleVersion: self::RULES_VERSION,
                    questionText: $question,
                    note: $cluster->disputeReason,
                );
                $final = $this->applyExistingOverride($base, $existingOverrides[$linkKey] ?? null);
                $decisionsByKey[$linkKey] = $final;
                $questions[] = $question;

                continue;
            }

            foreach ($cluster->duplicateEstimateIds as $dupEstimateId) {
                $linkKey = sprintf('dup:%s:est:%d', $cluster->clusterKey, $dupEstimateId);
                $leftRef = [
                    'cluster_key' => $cluster->clusterKey,
                    'canonical_estimate_id' => $cluster->canonicalEstimateId,
                ];
                $rightRef = [
                    'duplicate_estimate_id' => $dupEstimateId,
                    'cluster_key' => $cluster->clusterKey,
                ];
                $versionsHash = hash('sha256', CanonicalJson::encode(['left' => $leftRef, 'right' => $rightRef]));

                $base = new LinkDecisionInput(
                    linkKey: $linkKey,
                    status: LinkDecisionStatus::ExcludedDuplicate,
                    conflictKind: null,
                    relation: LinkRelationCode::DuplicateFormat,
                    leftEvidenceRef: $leftRef,
                    rightEvidenceRef: $rightRef,
                    sourceVersionsHash: $versionsHash,
                    ruleVersion: self::RULES_VERSION,
                    note: 'Вторичный формат дубликата ЛСР исключён из суммирования по приоритету форматов.',
                );
                $decisionsByKey[$linkKey] = $this->applyExistingOverride($base, $existingOverrides[$linkKey] ?? null);
            }
        }

        // 4. Секции графика (`schedule`): относительный срок без даты передачи -> заметка/вопрос, конфликт дат -> conflict.
        $scheduleNotes = [];
        $scheduleByStage = [];
        foreach ($scheduleItems as $sched) {
            $stageKey = is_string($sched->meta['stage_key'] ?? null) && trim($sched->meta['stage_key']) !== ''
                ? mb_strtolower(trim($sched->meta['stage_key']), 'UTF-8')
                : self::buildItemCoreKey($sched->name, $sched->code);
            $scheduleByStage[$stageKey][] = $sched;
        }

        foreach ($scheduleByStage as $stageKey => $entries) {
            if (count($entries) >= 2) {
                $left = $entries[0];
                $right = $entries[1];
                $leftDate = is_string($left->meta['end_date'] ?? null)
                    ? $left->meta['end_date']
                    : (is_string($left->meta['duration_text'] ?? null) ? $left->meta['duration_text'] : null);
                $rightDate = is_string($right->meta['end_date'] ?? null)
                    ? $right->meta['end_date']
                    : (is_string($right->meta['duration_text'] ?? null) ? $right->meta['duration_text'] : null);
                if ($leftDate !== null && $rightDate !== null && $leftDate !== $rightDate) {
                    $linkKey = 'sched:'.$stageKey;
                    $question = sprintf(
                        'Конфликт сроков по этапу «%s»: [%s] (%s) vs [%s] (%s). Требуется уточнить действующий срок.',
                        $left->name,
                        $left->clauseRef ?? $left->evidenceId,
                        $leftDate,
                        $right->clauseRef ?? $right->evidenceId,
                        $rightDate,
                    );
                    $base = new LinkDecisionInput(
                        linkKey: $linkKey,
                        status: LinkDecisionStatus::Conflict,
                        conflictKind: ConflictKind::ScheduleConflict->value,
                        relation: LinkRelationCode::Contradicts,
                        leftEvidenceRef: $left->toEvidenceRefArray(),
                        rightEvidenceRef: $right->toEvidenceRefArray(),
                        sourceVersionsHash: self::computeVersionsHash([$left, $right]),
                        ruleVersion: self::RULES_VERSION,
                        questionText: $question,
                    );
                    $final = $this->applyExistingOverride($base, $existingOverrides[$linkKey] ?? null);
                    $decisionsByKey[$linkKey] = $final;
                    $questions[] = $question;
                }
            }

            foreach ($entries as $entry) {
                $isRelativeWithoutAnchor = ($entry->meta['relative_without_anchor'] ?? false) === true;
                $scheduleNotes[] = [
                    'stage_key' => $stageKey,
                    'evidence_id' => $entry->evidenceId,
                    'clause_ref' => $entry->clauseRef,
                    'description' => $entry->name,
                    'relative_without_anchor' => $isRelativeWithoutAnchor,
                    'anchor_event' => $entry->meta['anchor_event'] ?? null,
                    'duration_text' => $entry->meta['duration_text'] ?? null,
                    'calendar_date_computed' => false,
                    'document_version_id' => $entry->documentVersionId,
                ];
                if ($isRelativeWithoutAnchor) {
                    $questions[] = sprintf(
                        'Для срока «%s» [%s] отсутствует календарная дата опорного события (%s); календарная дата не вычислена.',
                        $entry->name,
                        $entry->clauseRef ?? $entry->evidenceId,
                        is_string($entry->meta['anchor_event'] ?? null) ? $entry->meta['anchor_event'] : 'передача/событие',
                    );
                }
            }
        }

        // 5. Изолированный реестр `offer_example` (НИКОГДА не влияет на конфликты и supply_totals!).
        $offerSummaries = [];
        foreach ($isolatedOffers as $offer) {
            $offerSummaries[] = [
                'evidence_id' => $offer->evidenceId,
                'source_family' => $offer->sourceFamily,
                'source_origin' => $offer->sourceOrigin,
                'name' => $offer->name,
                'code' => $offer->code,
                'role' => $offer->role,
                'demand_kind' => DemandKind::OfferExample->value,
                'quantity_si' => $offer->quantity?->valueSi,
                'unit_raw' => $offer->quantity?->unitRaw,
                'document_version_id' => $offer->documentVersionId,
                'excluded_from_supply' => true,
            ];
        }

        ksort($decisionsByKey, SORT_STRING);
        $decisionsList = array_values($decisionsByKey);

        $conflictsCount = 0;
        $linkedCount = 0;
        $unresolvedCount = 0;
        $excludedDuplicatesCount = 0;
        $staleOverridesCount = 0;

        foreach ($decisionsList as $decision) {
            match ($decision->status) {
                LinkDecisionStatus::Conflict => $conflictsCount++,
                LinkDecisionStatus::Linked => $linkedCount++,
                LinkDecisionStatus::Unresolved => $unresolvedCount++,
                LinkDecisionStatus::ExcludedDuplicate => $excludedDuplicatesCount++,
            };
            if ($decision->overrideIsStale) {
                $staleOverridesCount++;
            }
        }

        ksort($confirmedSupplyTotals, SORT_STRING);

        return new ClassificationOutcome(
            decisions: $decisionsList,
            reconciledItems: $reconciledItems,
            offerExamples: $offerSummaries,
            scheduleNotes: $scheduleNotes,
            confirmedSupplyTotals: $confirmedSupplyTotals,
            questions: array_values(array_unique($questions)),
            conflictsCount: $conflictsCount,
            linkedCount: $linkedCount,
            unresolvedCount: $unresolvedCount,
            excludedDuplicatesCount: $excludedDuplicatesCount,
            staleOverridesCount: $staleOverridesCount,
        );
    }

    /**
     * @param  list<ReconcileEvidenceItem>  $requirements
     * @return list<non-empty-list<ReconcileEvidenceItem>>
     */
    private function groupRequirements(array $requirements): array
    {
        /** @var list<non-empty-list<ReconcileEvidenceItem>> $groups */
        $groups = [];

        foreach ($requirements as $req) {
            $placed = false;
            foreach ($groups as $idx => $group) {
                if ($this->itemsReferToSameScopeAndEntity($group[0], $req)) {
                    $groups[$idx][] = $req;
                    $placed = true;
                    break;
                }
            }
            if (! $placed) {
                $groups[] = [$req];
            }
        }

        return $groups;
    }

    /**
     * Проверяет расхождение между двумя требованиями внутри одной логической позиции
     * (например, два действующих приложения 5 шт vs 6 шт или действующий договор vs предшествующий проект).
     *
     * @param  list<ReconcileEvidenceItem>  $group
     * @param  array<string, LinkDecisionRecord>  $existingOverrides
     * @return array{decision: LinkDecisionInput, item_summary: array<string, mixed>}|null
     */
    private function evaluateMultipleRequirements(
        string $linkKey,
        array $group,
        array $existingOverrides,
    ): ?array {
        if (count($group) < 2) {
            return null;
        }

        $left = $group[0];
        $right = $group[1];

        // Если один документ — действующий договор (isExecutedFact=true), а второй — предшествующий проект (isExecutedFact=false):
        // S05: «Не объявлять конфликт двух действующих требований — показать изменение между стадиями».
        if ($left->isExecutedFact !== $right->isExecutedFact) {
            $executed = $left->isExecutedFact ? $left : $right;
            $draft = $left->isExecutedFact ? $right : $left;
            $delta = self::computeQuantityDelta($draft->quantity, $executed->quantity);

            $base = new LinkDecisionInput(
                linkKey: $linkKey,
                status: LinkDecisionStatus::Linked,
                conflictKind: null,
                relation: LinkRelationCode::Supersedes,
                leftEvidenceRef: $executed->toEvidenceRefArray(),
                rightEvidenceRef: $draft->toEvidenceRefArray(),
                sourceVersionsHash: self::computeVersionsHash([$executed, $draft]),
                ruleVersion: self::RULES_VERSION,
                note: $delta !== null
                    ? sprintf('Действующий договор замещает проект (изменение: %s).', $delta)
                    : 'Действующий договор замещает предшествующий проект.',
            );
            $final = $this->applyExistingOverride($base, $existingOverrides[$linkKey] ?? null);

            return [
                'decision' => $final,
                'item_summary' => [
                    'link_key' => $linkKey,
                    'name' => $executed->name,
                    'object_ref' => $executed->objectRef,
                    'lot_id' => $executed->lotId,
                    'status' => $final->status->value,
                    'conflict_kind' => $final->conflictKind,
                    'resolved_quantity' => $executed->quantity?->valueSi,
                    'resolved_unit' => $executed->quantity !== null ? ($executed->quantity->unitBase ?? $executed->quantity->unitRaw) : null,
                    'stage_delta_si' => $delta,
                    'effective_actor' => $executed->actor,
                    'customer_supplied' => $executed->isCustomerSupplied(),
                    'evidence_refs' => [$executed->evidenceId, $draft->evidenceId],
                    'document_version_ids' => self::collectVersionIds([$executed, $draft]),
                ],
            ];
        }

        // Два действующих требования с различающимся количеством -> conflict без усреднения!
        if ($left->quantity !== null && $right->quantity !== null) {
            $comparison = self::compareQuantities($left->quantity, $right->quantity);
            if ($comparison['kind'] === 'mismatch' || $comparison['kind'] === 'unit_mismatch') {
                $conflictKind = $comparison['kind'] === 'mismatch'
                    ? ConflictKind::QuantityMismatch
                    : ConflictKind::UnitMismatch;

                $question = sprintf(
                    'Расхождение количества по позиции «%s»: [%s] указывает %s %s, а [%s] указывает %s %s. Усреднение запрещено; требуется уточнить верный объём.',
                    $left->name,
                    $left->clauseRef ?? $left->evidenceId,
                    $left->quantity->valueInCanonicalUnit ?? $left->quantity->rawQuantity ?? '?',
                    $left->quantity->unitBase ?? $left->quantity->unitRaw,
                    $right->clauseRef ?? $right->evidenceId,
                    $right->quantity->valueInCanonicalUnit ?? $right->quantity->rawQuantity ?? '?',
                    $right->quantity->unitBase ?? $right->quantity->unitRaw,
                );

                $base = new LinkDecisionInput(
                    linkKey: $linkKey,
                    status: LinkDecisionStatus::Conflict,
                    conflictKind: $conflictKind->value,
                    relation: LinkRelationCode::Contradicts,
                    leftEvidenceRef: $left->toEvidenceRefArray(),
                    rightEvidenceRef: $right->toEvidenceRefArray(),
                    sourceVersionsHash: self::computeVersionsHash([$left, $right]),
                    ruleVersion: self::RULES_VERSION,
                    questionText: $question,
                    note: 'Расхождение между двумя действующими документами; количество не усредняется.',
                );
                $final = $this->applyExistingOverride($base, $existingOverrides[$linkKey] ?? null);

                return [
                    'decision' => $final,
                    'item_summary' => [
                        'link_key' => $linkKey,
                        'name' => $left->name,
                        'object_ref' => $left->objectRef,
                        'lot_id' => $left->lotId,
                        'status' => $final->status->value,
                        'conflict_kind' => $final->conflictKind,
                        'resolved_quantity' => null,
                        'left_quantity' => $left->quantity->toArray(),
                        'right_quantity' => $right->quantity->toArray(),
                        'delta_si' => $comparison['delta_si'],
                        'effective_actor' => $this->resolveEffectiveActor($left->actor, $right->actor),
                        'customer_supplied' => false,
                        'evidence_refs' => [$left->evidenceId, $right->evidenceId],
                        'document_version_ids' => self::collectVersionIds([$left, $right]),
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<ReconcileEvidenceItem>  $allRequirementsInGroup
     * @param  list<ReconcileEvidenceItem>  $matchedEstimates
     * @return array{
     *     decision: LinkDecisionInput,
     *     item_summary: array<string, mixed>,
     *     confirmed_supply: ?array{quantity: NormalizedQuantity}
     * }
     */
    private function evaluateRequirementAgainstEstimates(
        string $linkKey,
        ReconcileEvidenceItem $requirement,
        array $allRequirementsInGroup,
        array $matchedEstimates,
        ?ReconcileEvidenceItem $contractTerm,
        ?LinkDecisionRecord $existingOverride,
    ): array {
        $effectiveActor = $this->resolveEffectiveActor($requirement->actor, $contractTerm?->actor);
        $isCustomerSupplied = $effectiveActor === 'customer' || $requirement->isCustomerSupplied();

        // Случай 1: Требование ТЗ/спецификации отсутствует в сметной документации -> missing_in_estimate!
        if ($matchedEstimates === []) {
            $versionsHash = self::computeVersionsHash([$requirement, $contractTerm]);
            $qtyStr = $requirement->quantity !== null && ($requirement->quantity->valueInCanonicalUnit ?? $requirement->quantity->rawQuantity) !== null
                ? sprintf(
                    ' (%s %s)',
                    $requirement->quantity->valueInCanonicalUnit ?? $requirement->quantity->rawQuantity,
                    $requirement->quantity->unitBase ?? $requirement->quantity->unitRaw,
                )
                : '';

            $question = sprintf(
                'Позиция «%s»%s требуется по [%s], но отсутствует в сметной документации (missing_in_estimate). Требуется уточнить включение в смету.',
                $requirement->name,
                $qtyStr,
                $requirement->clauseRef ?? $requirement->evidenceId,
            );

            $base = new LinkDecisionInput(
                linkKey: $linkKey,
                status: LinkDecisionStatus::Conflict,
                conflictKind: ConflictKind::MissingInEstimate->value,
                relation: LinkRelationCode::Contradicts,
                leftEvidenceRef: $requirement->toEvidenceRefArray(),
                rightEvidenceRef: null,
                sourceVersionsHash: $versionsHash,
                ruleVersion: self::RULES_VERSION,
                questionText: $question,
                note: 'Требуемая позиция не найдена в канонических сметах.',
            );
            $final = $this->applyExistingOverride($base, $existingOverride);

            return [
                'decision' => $final,
                'item_summary' => [
                    'link_key' => $linkKey,
                    'name' => $requirement->name,
                    'object_ref' => $requirement->objectRef,
                    'lot_id' => $requirement->lotId,
                    'status' => $final->status->value,
                    'conflict_kind' => $final->conflictKind,
                    'resolved_quantity' => null,
                    'left_quantity' => $requirement->quantity?->toArray(),
                    'right_quantity' => null,
                    'effective_actor' => $effectiveActor,
                    'customer_supplied' => $isCustomerSupplied,
                    'contract_is_draft' => $contractTerm !== null ? ! $contractTerm->isExecutedFact : null,
                    'evidence_refs' => array_values(array_unique([
                        ...array_map(static fn (ReconcileEvidenceItem $r): string => $r->evidenceId, $allRequirementsInGroup),
                        ...($contractTerm !== null ? [$contractTerm->evidenceId] : []),
                    ])),
                    'document_version_ids' => self::collectVersionIds([...$allRequirementsInGroup, $contractTerm]),
                ],
                'confirmed_supply' => null,
            ];
        }

        // Берём первую сопоставленную каноническую сметную строку (или агрегат однотипных сметных строк той же области).
        $estimateSide = $matchedEstimates[0];
        $estimateQty = $this->aggregateCompatibleQuantities($matchedEstimates);
        $effectiveActor = $this->resolveEffectiveActor($effectiveActor, $estimateSide->actor);
        $isCustomerSupplied = $effectiveActor === 'customer'
            || $requirement->isCustomerSupplied()
            || $estimateSide->isCustomerSupplied();

        $actorConflict = $this->hasActorConflict($requirement->actor, $contractTerm?->actor)
            || $this->hasActorConflict($requirement->actor, $estimateSide->actor);

        $versionsHash = self::computeVersionsHash([$requirement, ...$matchedEstimates, $contractTerm]);

        // Проверяем конфликт стороны поставки.
        if ($actorConflict) {
            $conflictOther = $contractTerm !== null && $this->hasActorConflict($requirement->actor, $contractTerm->actor)
                ? $contractTerm
                : $estimateSide;
            $question = sprintf(
                'Конфликт стороны поставки по позиции «%s»: [%s] (%s) vs [%s] (%s). Требуется уточнить ответственную сторону.',
                $requirement->name,
                $requirement->clauseRef ?? $requirement->evidenceId,
                $requirement->actor,
                $conflictOther->clauseRef ?? $conflictOther->evidenceId,
                $conflictOther->actor,
            );
            $base = new LinkDecisionInput(
                linkKey: $linkKey,
                status: LinkDecisionStatus::Conflict,
                conflictKind: ConflictKind::ActorConflict->value,
                relation: LinkRelationCode::Contradicts,
                leftEvidenceRef: $requirement->toEvidenceRefArray(),
                rightEvidenceRef: $conflictOther->toEvidenceRefArray(),
                sourceVersionsHash: $versionsHash,
                ruleVersion: self::RULES_VERSION,
                questionText: $question,
                note: 'Противоречие стороны поставки между документами пакета.',
            );
            $final = $this->applyExistingOverride($base, $existingOverride);

            return [
                'decision' => $final,
                'item_summary' => [
                    'link_key' => $linkKey,
                    'name' => $requirement->name,
                    'object_ref' => $requirement->objectRef,
                    'lot_id' => $requirement->lotId,
                    'status' => $final->status->value,
                    'conflict_kind' => $final->conflictKind,
                    'resolved_quantity' => null,
                    'left_quantity' => $requirement->quantity?->toArray(),
                    'right_quantity' => $estimateQty?->toArray(),
                    'effective_actor' => 'unknown',
                    'customer_supplied' => false,
                    'contract_is_draft' => $contractTerm !== null ? ! $contractTerm->isExecutedFact : null,
                    'evidence_refs' => array_values(array_unique([
                        $requirement->evidenceId,
                        $estimateSide->evidenceId,
                        ...($contractTerm !== null ? [$contractTerm->evidenceId] : []),
                    ])),
                    'document_version_ids' => self::collectVersionIds([$requirement, ...$matchedEstimates, $contractTerm]),
                ],
                'confirmed_supply' => null,
            ];
        }

        // Сравниваем количества (строго BCMath, НИКАКОГО усреднения!).
        $comparison = ($requirement->quantity !== null && $estimateQty !== null)
            ? self::compareQuantities($requirement->quantity, $estimateQty)
            : ['kind' => 'unknown', 'delta_si' => null];

        if ($comparison['kind'] === 'mismatch' || $comparison['kind'] === 'unit_mismatch') {
            $conflictKind = $comparison['kind'] === 'mismatch'
                ? ConflictKind::QuantityMismatch
                : ConflictKind::UnitMismatch;

            $leftDisplay = $requirement->quantity !== null
                ? sprintf(
                    '%s %s',
                    $requirement->quantity->valueInCanonicalUnit ?? $requirement->quantity->rawQuantity ?? '?',
                    $requirement->quantity->unitBase ?? $requirement->quantity->unitRaw,
                )
                : '?';
            $rightDisplay = $estimateQty !== null
                ? sprintf(
                    '%s %s',
                    $estimateQty->valueInCanonicalUnit ?? $estimateQty->rawQuantity ?? '?',
                    $estimateQty->unitBase ?? $estimateQty->unitRaw,
                )
                : '?';

            $question = sprintf(
                'Расхождение количества по позиции «%s»: [%s] — %s, смета [%s] — %s%s. Количество не усредняется; требуется уточнить верное значение.',
                $requirement->name,
                $requirement->clauseRef ?? $requirement->evidenceId,
                trim($leftDisplay),
                $estimateSide->clauseRef ?? $estimateSide->evidenceId,
                trim($rightDisplay),
                $comparison['delta_si'] !== null ? sprintf(' (разница: %s)', $comparison['delta_si']) : '',
            );

            $base = new LinkDecisionInput(
                linkKey: $linkKey,
                status: LinkDecisionStatus::Conflict,
                conflictKind: $conflictKind->value,
                relation: LinkRelationCode::Contradicts,
                leftEvidenceRef: $requirement->toEvidenceRefArray(),
                rightEvidenceRef: $estimateSide->toEvidenceRefArray(),
                sourceVersionsHash: $versionsHash,
                ruleVersion: self::RULES_VERSION,
                questionText: $question,
                note: 'Расхождение количества/единиц между требованием и сметой; усреднение запрещено.',
            );
            $final = $this->applyExistingOverride($base, $existingOverride);

            return [
                'decision' => $final,
                'item_summary' => [
                    'link_key' => $linkKey,
                    'name' => $requirement->name,
                    'object_ref' => $requirement->objectRef,
                    'lot_id' => $requirement->lotId,
                    'status' => $final->status->value,
                    'conflict_kind' => $final->conflictKind,
                    'resolved_quantity' => null,
                    'left_quantity' => $requirement->quantity?->toArray(),
                    'right_quantity' => $estimateQty?->toArray(),
                    'delta_si' => $comparison['delta_si'],
                    'effective_actor' => $effectiveActor,
                    'customer_supplied' => $isCustomerSupplied,
                    'contract_is_draft' => $contractTerm !== null ? ! $contractTerm->isExecutedFact : null,
                    'evidence_refs' => array_values(array_unique([
                        $requirement->evidenceId,
                        $estimateSide->evidenceId,
                        ...($contractTerm !== null ? [$contractTerm->evidenceId] : []),
                    ])),
                    'document_version_ids' => self::collectVersionIds([$requirement, ...$matchedEstimates, $contractTerm]),
                ],
                'confirmed_supply' => null,
            ];
        }

        // Количества совпали (или уточнены без конфликта) -> linked!
        $resolvedQty = $estimateQty ?? $requirement->quantity;
        $note = null;
        if ($isCustomerSupplied) {
            $note = $contractTerm !== null && ! $contractTerm->isExecutedFact
                ? 'По проекту договора передаёт заказчик (исключено из обязательной поставки подрядчика).'
                : 'Оборудование/материалы передаёт заказчик (customer_supplied).';
        }

        $base = new LinkDecisionInput(
            linkKey: $linkKey,
            status: LinkDecisionStatus::Linked,
            conflictKind: null,
            relation: $contractTerm !== null ? LinkRelationCode::Clarifies : LinkRelationCode::Confirms,
            leftEvidenceRef: $requirement->toEvidenceRefArray(),
            rightEvidenceRef: $estimateSide->toEvidenceRefArray(),
            sourceVersionsHash: $versionsHash,
            ruleVersion: self::RULES_VERSION,
            note: $note,
        );
        $final = $this->applyExistingOverride($base, $existingOverride);

        $confirmedSupply = null;
        if (
            $final->status === LinkDecisionStatus::Linked
            && ! $isCustomerSupplied
            && $resolvedQty !== null
            && $resolvedQty->isSummable
            && ! $resolvedQty->isDeductible
            && ($requirement->demandKind === DemandKind::Supply || $estimateSide->demandKind === DemandKind::Supply)
        ) {
            $confirmedSupply = ['quantity' => $resolvedQty];
        }

        return [
            'decision' => $final,
            'item_summary' => [
                'link_key' => $linkKey,
                'name' => $requirement->name,
                'object_ref' => $requirement->objectRef,
                'lot_id' => $requirement->lotId,
                'status' => $final->status->value,
                'conflict_kind' => $final->conflictKind,
                'resolved_quantity' => $resolvedQty?->valueSi,
                'resolved_unit' => $resolvedQty !== null ? ($resolvedQty->unitBase ?? $resolvedQty->unitRaw) : null,
                'effective_actor' => $effectiveActor,
                'customer_supplied' => $isCustomerSupplied,
                'contract_is_draft' => $contractTerm !== null ? ! $contractTerm->isExecutedFact : null,
                'contract_clause_ref' => $contractTerm?->clauseRef,
                'evidence_refs' => array_values(array_unique([
                    $requirement->evidenceId,
                    $estimateSide->evidenceId,
                    ...($contractTerm !== null ? [$contractTerm->evidenceId] : []),
                ])),
                'document_version_ids' => self::collectVersionIds([$requirement, ...$matchedEstimates, $contractTerm]),
            ],
            'confirmed_supply' => $confirmedSupply,
        ];
    }

    /**
     * Переносит сохранённый операторский override:
     * - если `source_versions_hash` НЕ изменился — override остаётся активным;
     * - если версия источника изменилась — override помечается устаревшим (`override_is_stale = true`)
     *   и рабочий статус возвращается к вычисленному правилами (требует повторной проверки оператора!).
     */
    private function applyExistingOverride(
        LinkDecisionInput $computed,
        ?LinkDecisionRecord $existingOverride,
    ): LinkDecisionInput {
        if ($existingOverride === null || ! $existingOverride->hasOperatorOverride()) {
            return $computed;
        }

        $overrideVersionsHash = $existingOverride->operatorOverrideVersionsHash ?? $existingOverride->sourceVersionsHash;
        $versionsUnchanged = hash_equals($overrideVersionsHash, $computed->sourceVersionsHash);

        if ($versionsUnchanged) {
            $conflictKind = $existingOverride->operatorOverrideStatus === LinkDecisionStatus::Conflict
                ? $computed->conflictKind
                : null;
            $questionText = $existingOverride->operatorOverrideStatus === LinkDecisionStatus::Linked
                ? null
                : $computed->questionText;

            return new LinkDecisionInput(
                linkKey: $computed->linkKey,
                status: $existingOverride->operatorOverrideStatus ?? $computed->status,
                conflictKind: $conflictKind,
                relation: $computed->relation,
                leftEvidenceRef: $computed->leftEvidenceRef,
                rightEvidenceRef: $computed->rightEvidenceRef,
                sourceVersionsHash: $computed->sourceVersionsHash,
                ruleVersion: $computed->ruleVersion,
                operatorOverrideStatus: $existingOverride->operatorOverrideStatus,
                operatorOverrideBy: $existingOverride->operatorOverrideBy,
                operatorOverrideAt: $existingOverride->operatorOverrideAt,
                operatorOverrideVersionsHash: $overrideVersionsHash,
                overrideIsStale: false,
                overrideStaleReason: null,
                questionText: $questionText,
                note: $existingOverride->note ?? $computed->note,
            );
        }

        // Версия хотя бы одного источника изменилась -> override устарел (stale)!
        $staleQuestion = $computed->questionText !== null
            ? $computed->questionText.' Предыдущее решение оператора устарело из-за смены версии источника.'
            : sprintf('Предыдущее решение оператора по связи «%s» устарело после смены версии документа; требуется повторная проверка.', $computed->linkKey);

        return new LinkDecisionInput(
            linkKey: $computed->linkKey,
            status: $computed->status,
            conflictKind: $computed->conflictKind,
            relation: $computed->relation,
            leftEvidenceRef: $computed->leftEvidenceRef,
            rightEvidenceRef: $computed->rightEvidenceRef,
            sourceVersionsHash: $computed->sourceVersionsHash,
            ruleVersion: $computed->ruleVersion,
            operatorOverrideStatus: $existingOverride->operatorOverrideStatus,
            operatorOverrideBy: $existingOverride->operatorOverrideBy,
            operatorOverrideAt: $existingOverride->operatorOverrideAt,
            operatorOverrideVersionsHash: $overrideVersionsHash,
            overrideIsStale: true,
            overrideStaleReason: 'source_version_changed',
            questionText: $staleQuestion,
            note: $existingOverride->note,
        );
    }

    /**
     * @param  list<ReconcileEvidenceItem>  $estimates
     * @return list<int>
     */
    private function findMatchingEstimateIndices(ReconcileEvidenceItem $requirement, array $estimates): array
    {
        $matched = [];
        foreach ($estimates as $idx => $est) {
            if ($this->itemsReferToSameScopeAndEntity($requirement, $est)) {
                $matched[] = $idx;
            }
        }

        return $matched;
    }

    /**
     * @param  list<ReconcileEvidenceItem>  $contractTerms
     */
    private function findMatchingContractTerm(ReconcileEvidenceItem $item, array $contractTerms): ?ReconcileEvidenceItem
    {
        foreach ($contractTerms as $term) {
            if (! $this->scopesCompatible($item->objectRef, $term->objectRef, $item->lotId, $term->lotId)) {
                continue;
            }

            // Если условие договора относится ко всему объекту/закупке (пустой или общий предмет) — применимо в рамках своей области.
            $termCoreTokens = self::tokenizeCore($term->name);
            if ($termCoreTokens === [] || self::isGenericContractScope($term->name)) {
                return $term;
            }

            if ($this->namesMatch($item->name, $item->code, $term->name, $term->code)) {
                return $term;
            }
        }

        return null;
    }

    private function itemsReferToSameScopeAndEntity(ReconcileEvidenceItem $left, ReconcileEvidenceItem $right): bool
    {
        if (! $this->scopesCompatible($left->objectRef, $right->objectRef, $left->lotId, $right->lotId)) {
            return false;
        }

        return $this->namesMatch($left->name, $left->code, $right->name, $right->code);
    }

    private function scopesCompatible(?string $leftObject, ?string $rightObject, ?int $leftLot, ?int $rightLot): bool
    {
        if ($leftLot !== null && $rightLot !== null && $leftLot !== $rightLot) {
            return false;
        }

        $normLeftObj = self::normalizeScopeToken($leftObject);
        $normRightObj = self::normalizeScopeToken($rightObject);
        if ($normLeftObj !== null && $normRightObj !== null && $normLeftObj !== $normRightObj) {
            return false;
        }

        return true;
    }

    private function namesMatch(string $leftName, ?string $leftCode, string $rightName, ?string $rightCode): bool
    {
        $cleanLeftCode = self::normalizeCode($leftCode);
        $cleanRightCode = self::normalizeCode($rightCode);
        if ($cleanLeftCode !== null && $cleanRightCode !== null && $cleanLeftCode === $cleanRightCode) {
            return true;
        }

        $leftTokens = self::tokenizeCore($leftName);
        $rightTokens = self::tokenizeCore($rightName);
        if ($leftTokens === [] || $rightTokens === []) {
            return false;
        }

        if ($leftTokens === $rightTokens) {
            return true;
        }

        $leftStems = array_values(array_unique(array_map(self::stemToken(...), $leftTokens)));
        $rightStems = array_values(array_unique(array_map(self::stemToken(...), $rightTokens)));

        $intersection = array_intersect($leftStems, $rightStems);
        $union = array_unique(array_merge($leftStems, $rightStems));

        // Если совпал специфичный маркер/артикул с цифрой (например ip65, vfd-15, к-80-50-200) и есть общий тип товара.
        $hasAlphanumericMatch = false;
        foreach ($intersection as $stem) {
            if (preg_match('/\d/', $stem) === 1 && mb_strlen($stem, 'UTF-8') >= 3) {
                $hasAlphanumericMatch = true;
                break;
            }
        }
        if ($hasAlphanumericMatch && count($intersection) >= 2) {
            return true;
        }

        // Полное вхождение меньшего набора значимых стемов в больший (при >= 2 стемах или точном 1 стеме).
        $minSize = min(count($leftStems), count($rightStems));
        if (count($intersection) === $minSize && ($minSize >= 2 || count($union) <= 2)) {
            return true;
        }

        $jaccard = count($intersection) / count($union);

        return $jaccard >= 0.5 && count($intersection) >= 2;
    }

    /**
     * @param  list<ReconcileEvidenceItem>  $items
     */
    private function aggregateCompatibleQuantities(array $items): ?NormalizedQuantity
    {
        $normalizer = new QuantityNormalizer;
        $acc = null;
        foreach ($items as $item) {
            if ($item->quantity === null) {
                continue;
            }
            if ($acc === null) {
                $acc = $item->quantity;

                continue;
            }
            $summed = $normalizer->tryAdd($acc, $item->quantity);
            if ($summed !== null) {
                $acc = $summed;
            }
        }

        return $acc;
    }

    /**
     * @return array{kind: 'equal'|'mismatch'|'unit_mismatch'|'unknown', delta_si: ?string}
     */
    private static function compareQuantities(NormalizedQuantity $left, NormalizedQuantity $right): array
    {
        if ($left->valueSi === null || $right->valueSi === null) {
            if ($left->normalizedInputQuantity !== null && $right->normalizedInputQuantity !== null) {
                if (mb_strtolower(trim($left->unitRaw), 'UTF-8') !== mb_strtolower(trim($right->unitRaw), 'UTF-8')) {
                    return ['kind' => 'unit_mismatch', 'delta_si' => null];
                }
                $cmp = bccomp($left->normalizedInputQuantity, $right->normalizedInputQuantity, QuantityNormalizer::DEFAULT_SCALE);

                return $cmp === 0
                    ? ['kind' => 'equal', 'delta_si' => '0']
                    : [
                        'kind' => 'mismatch',
                        'delta_si' => CanonicalUnit::trimTrailingZeros(
                            bcsub($right->normalizedInputQuantity, $left->normalizedInputQuantity, QuantityNormalizer::DEFAULT_SCALE),
                        ),
                    ];
            }

            return ['kind' => 'unknown', 'delta_si' => null];
        }

        if (! $left->isCompatibleWith($right)) {
            return ['kind' => 'unit_mismatch', 'delta_si' => null];
        }

        $cmp = bccomp($left->valueSi, $right->valueSi, QuantityNormalizer::DEFAULT_SCALE);
        if ($cmp === 0) {
            return ['kind' => 'equal', 'delta_si' => '0'];
        }

        $delta = CanonicalUnit::trimTrailingZeros(
            bcsub($right->valueSi, $left->valueSi, QuantityNormalizer::DEFAULT_SCALE),
        );

        return ['kind' => 'mismatch', 'delta_si' => $delta];
    }

    private static function computeQuantityDelta(?NormalizedQuantity $old, ?NormalizedQuantity $new): ?string
    {
        if ($old === null || $new === null || $old->valueSi === null || $new->valueSi === null) {
            return null;
        }
        if (! $old->isCompatibleWith($new)) {
            return null;
        }

        return CanonicalUnit::trimTrailingZeros(
            bcsub($new->valueSi, $old->valueSi, QuantityNormalizer::DEFAULT_SCALE),
        );
    }

    private function hasActorConflict(string $leftActor, ?string $rightActor): bool
    {
        if ($rightActor === null || $leftActor === 'unknown' || $rightActor === 'unknown') {
            return false;
        }

        return ($leftActor === 'contractor' && $rightActor === 'customer')
            || ($leftActor === 'customer' && $rightActor === 'contractor');
    }

    private function resolveEffectiveActor(string $leftActor, ?string $rightActor): string
    {
        if ($rightActor !== null && $rightActor !== 'unknown') {
            if ($leftActor === 'unknown') {
                return $rightActor;
            }
            if ($leftActor === $rightActor) {
                return $leftActor;
            }

            return 'unknown';
        }

        return $leftActor;
    }

    /**
     * @param  array<string, array{dimension: string, base_si_unit: string, total_si: numeric-string, item_keys: list<string>}>  $totals
     */
    private function accumulateSupplyTotal(array &$totals, NormalizedQuantity $qty, string $itemKey): void
    {
        $dimKey = $qty->dimensionKey();
        if ($dimKey === null || $qty->dimension === null || $qty->baseSiUnit === null || $qty->valueSi === null) {
            return;
        }

        if (! isset($totals[$dimKey])) {
            $totals[$dimKey] = [
                'dimension' => $qty->dimension,
                'base_si_unit' => $qty->baseSiUnit,
                'total_si' => '0',
                'item_keys' => [],
            ];
        }

        $totals[$dimKey]['total_si'] = CanonicalUnit::trimTrailingZeros(
            bcadd($totals[$dimKey]['total_si'], $qty->valueSi, QuantityNormalizer::DEFAULT_SCALE),
        );
        $totals[$dimKey]['item_keys'][] = $itemKey;
    }

    /**
     * @param  list<ReconcileEvidenceItem|null>  $items
     */
    private static function computeVersionsHash(array $items): string
    {
        $fingerprints = [];
        foreach ($items as $item) {
            if ($item !== null) {
                $fingerprints[] = $item->versionFingerprintPayload();
            }
        }

        usort($fingerprints, static fn (array $a, array $b): int => strcmp(
            CanonicalJson::encode($a),
            CanonicalJson::encode($b),
        ));

        return hash('sha256', CanonicalJson::encode($fingerprints));
    }

    /**
     * @param  list<ReconcileEvidenceItem|null>  $items
     * @return list<int>
     */
    private static function collectVersionIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item !== null && $item->documentVersionId !== null && $item->documentVersionId > 0) {
                $ids[$item->documentVersionId] = true;
            }
        }
        $list = array_keys($ids);
        sort($list, SORT_NUMERIC);

        return $list;
    }

    public static function buildItemCoreKey(string $name, ?string $code): string
    {
        $tokens = self::tokenizeCore($name);
        if ($tokens !== []) {
            $stems = array_values(array_unique(array_map(self::stemToken(...), $tokens)));
            sort($stems, SORT_STRING);

            return implode('_', array_slice($stems, 0, 8));
        }

        $cleanCode = self::normalizeCode($code);
        if ($cleanCode !== null) {
            return $cleanCode;
        }

        return substr(hash('sha256', mb_strtolower(trim($name), 'UTF-8')), 0, 16);
    }

    private static function buildLinkKey(string $prefix, string $coreKey, ?string $objectRef, ?int $lotId): string
    {
        $parts = [$prefix.':'.$coreKey];
        $normObj = self::normalizeScopeToken($objectRef);
        if ($normObj !== null) {
            $parts[] = 'obj:'.$normObj;
        }
        if ($lotId !== null && $lotId > 0) {
            $parts[] = 'lot:'.$lotId;
        }

        return implode('|', $parts);
    }

    private static function normalizeScopeToken(?string $scope): ?string
    {
        if ($scope === null) {
            return null;
        }
        $clean = mb_strtolower(trim($scope), 'UTF-8');
        $clean = str_replace('ё', 'е', $clean);
        $clean = (string) preg_replace('/[^\p{L}\p{N}]+/u', '_', $clean);
        $clean = trim($clean, '_');

        return $clean !== '' ? $clean : null;
    }

    private static function normalizeCode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $clean = mb_strtolower(trim($code), 'UTF-8');
        $clean = (string) preg_replace('/[\s\-_]+/u', '', $clean);

        return $clean !== '' ? $clean : null;
    }

    /** @return list<string> */
    private static function tokenizeCore(string $text): array
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $lower = str_replace('ё', 'е', $lower);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($parts)) {
            return [];
        }

        $stopLookup = array_fill_keys(self::OPERATION_STOP_WORDS, true);
        $tokens = [];
        foreach ($parts as $part) {
            if (isset($stopLookup[$part])) {
                continue;
            }
            // Отбрасываем чисто числовые количества в тексте (например «3» в «Заменить 3 шкафа IP65»).
            if (ctype_digit($part)) {
                continue;
            }
            if (mb_strlen($part, 'UTF-8') < 2) {
                continue;
            }
            $tokens[] = $part;
        }

        return $tokens;
    }

    private static function stemToken(string $token): string
    {
        // Артикулы с цифрами (ip65, vfd15, к80) не обрезаем.
        if (preg_match('/\d/', $token) === 1) {
            return $token;
        }

        $len = mb_strlen($token, 'UTF-8');
        if ($len <= 4) {
            return $token;
        }

        // Простое детерминированное отсечение русских падежных/множественных окончаний для сопоставления
        // «шкаф» / «шкафа» / «шкафов», «насос» / «насоса» / «насосов», «труба» / «трубы».
        foreach (['ами', 'ями', 'ого', 'его', 'ому', 'ему', 'ыми', 'ими', 'овь', 'ов', 'ев', 'ей', 'ах', 'ях', 'ам', 'ям', 'ом', 'ем', 'ой', 'ей', 'ый', 'ий', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие', 'а', 'я', 'у', 'ю', 'ы', 'и', 'е', 'о'] as $suffix) {
            $suffixLen = mb_strlen($suffix, 'UTF-8');
            if ($len - $suffixLen >= 4 && str_ends_with($token, $suffix)) {
                return mb_substr($token, 0, $len - $suffixLen, 'UTF-8');
            }
        }

        return $token;
    }

    private static function isGenericContractScope(string $name): bool
    {
        $lower = mb_strtolower(trim($name), 'UTF-8');

        return in_array($lower, [
            'поставка оборудования',
            'оборудование',
            'материалы',
            'поставка материалов',
            'поставка',
            'все позиции',
            'весь объект',
        ], true);
    }
}
