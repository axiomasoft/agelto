<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;

/**
 * Детерминированный алгоритм сопоставления позиций между двумя зафиксированными составами (05.4, S05).
 *
 * Реализует двухпроходный матчинг:
 * 1. Устойчивый ключ позиции (`stable_key` / `link_key` / `line_key`) в одном объекте/лоте.
 * 2. Структурный ключ (`object_ref`, `lot_id`, нормализованное имя, роль/тип спроса) —
 *    правка параметра, единицы, стороны или перестановка строк не превращает позицию в новую.
 * 3. Сверка разделения (`split`) и объединения (`merged`) по точным суммам BCMath в одинаковой единице.
 * 4. Маркировка `unresolved` при неполном покрытии страниц документа.
 *
 * @phpstan-type NormalizedDiffItem array{
 *     stable_key: string,
 *     origin: 'analysis'|'estimate',
 *     name: string,
 *     normalized_name: string,
 *     object_ref: ?string,
 *     lot_id: ?int,
 *     actor: ?string,
 *     unit: ?string,
 *     quantity: ?numeric-string,
 *     demand_kind: ?string,
 *     code: ?string,
 *     params: array<string, mixed>,
 *     row_index: ?int,
 *     ref: ?string,
 *     document_version_id: ?int,
 *     status: ?string
 * }
 */
final readonly class PackageItemDiffer
{
    private const int QTY_SCALE = 6;

    /**
     * Сравнивает нормализованные списки позиций старого и нового состава.
     *
     * @param  list<NormalizedDiffItem>  $oldItems
     * @param  list<NormalizedDiffItem>  $newItems
     * @param  array<string, LinkDecisionRecord>  $previousDecisionsByKey
     * @param  array<int, true>  $incompletePageVersionIds
     * @return list<PackageItemChange>
     */
    public function diff(
        array $oldItems,
        array $newItems,
        array $previousDecisionsByKey = [],
        array $incompletePageVersionIds = [],
        bool $isCustomerChange = true,
    ): array {
        $matchedOld = [];
        $matchedNew = [];
        /** @var list<array{old: NormalizedDiffItem, new: NormalizedDiffItem}> $pairs */
        $pairs = [];

        // Проход 1: устойчивый идентификатор позиции в том же объекте и лоте.
        /** @var array<string, list<int>> $newByStableKey */
        $newByStableKey = [];
        foreach ($newItems as $newIdx => $newItem) {
            $key = $this->scopedStableKey($newItem);
            $newByStableKey[$key][] = $newIdx;
        }

        foreach ($oldItems as $oldIdx => $oldItem) {
            $key = $this->scopedStableKey($oldItem);
            if (! isset($newByStableKey[$key])) {
                continue;
            }
            foreach ($newByStableKey[$key] as $candidateIdx) {
                if (isset($matchedNew[$candidateIdx]) || ! isset($newItems[$candidateIdx])) {
                    continue;
                }
                $matchedOld[$oldIdx] = true;
                $matchedNew[$candidateIdx] = true;
                $pairs[] = ['old' => $oldItem, 'new' => $newItems[$candidateIdx]];
                break;
            }
        }

        /** @var list<PackageItemChange> $changes */
        $changes = [];

        // Проход 2: выявление разделений (1 -> N) и объединений (N -> 1) с точной проверкой сумм BCMath
        // ДО жадного структурного 1-к-1 матчинга, чтобы разделённая позиция (10 -> 6 + 4) не склеилась с одной из частей.
        foreach ($oldItems as $oldIdx => $oldItem) {
            if (isset($matchedOld[$oldIdx])) {
                continue;
            }
            if ($oldItem['quantity'] === null || $oldItem['unit'] === null) {
                continue;
            }

            /** @var array<int, NormalizedDiffItem> $candidates */
            $candidates = [];
            foreach ($newItems as $newIdx => $newItem) {
                if (isset($matchedNew[$newIdx])) {
                    continue;
                }
                if (! $this->canParticipateInSplitOrMerge($oldItem, $newItem)) {
                    continue;
                }
                $candidates[$newIdx] = $newItem;
            }

            if (count($candidates) < 2) {
                continue;
            }

            $sum = '0';
            $targetRefs = [];
            $targetNames = [];
            foreach ($candidates as $candItem) {
                $candQty = $candItem['quantity'];
                if ($candQty === null) {
                    continue 2;
                }
                $sum = bcadd($sum, $candQty, self::QTY_SCALE);
                $targetRefs[] = $candItem['ref'] ?? $candItem['stable_key'];
                $targetNames[] = $candItem['name'];
            }

            if (bccomp($oldItem['quantity'], $sum, self::QTY_SCALE) === 0) {
                $matchedOld[$oldIdx] = true;
                foreach (array_keys($candidates) as $candIdx) {
                    $matchedNew[$candIdx] = true;
                }
                $prevDecision = $previousDecisionsByKey[$oldItem['stable_key']] ?? null;
                $changes[] = new PackageItemChange(
                    kind: $isCustomerChange ? PackageItemChangeKind::Split : PackageItemChangeKind::OperatorCorrection,
                    itemKey: $oldItem['stable_key'],
                    name: $oldItem['name'],
                    origin: $oldItem['origin'],
                    oldRef: $oldItem['ref'] ?? $oldItem['stable_key'],
                    newRef: implode(', ', $targetRefs),
                    changedFields: [
                        'split_into' => [
                            'old' => [$oldItem['name']],
                            'new' => $targetNames,
                        ],
                    ],
                    filterImpact: ['item_structure'],
                    oldQuantity: self::formatDecimal($oldItem['quantity']),
                    newQuantity: self::formatDecimal($sum),
                    quantityDelta: '0',
                    oldUnit: $oldItem['unit'],
                    newUnit: $oldItem['unit'],
                    oldActor: $oldItem['actor'],
                    newActor: $oldItem['actor'],
                    previousDecisionStatus: $prevDecision?->status->value,
                    reviewReason: $isCustomerChange ? 'item_split_sum_verified' : 'markup_correction_without_source_change',
                    splitTargetRefs: $targetRefs,
                    isCustomerChange: $isCustomerChange,
                );
            }
        }

        // Объединение (N -> 1) с точной проверкой сумм BCMath.
        foreach ($newItems as $newIdx => $newItem) {
            if (isset($matchedNew[$newIdx])) {
                continue;
            }
            if ($newItem['quantity'] === null || $newItem['unit'] === null) {
                continue;
            }

            /** @var array<int, NormalizedDiffItem> $candidates */
            $candidates = [];
            foreach ($oldItems as $oldIdx => $oldItem) {
                if (isset($matchedOld[$oldIdx])) {
                    continue;
                }
                if (! $this->canParticipateInSplitOrMerge($oldItem, $newItem)) {
                    continue;
                }
                $candidates[$oldIdx] = $oldItem;
            }

            if (count($candidates) < 2) {
                continue;
            }

            $sum = '0';
            $sourceRefs = [];
            $sourceNames = [];
            foreach ($candidates as $candItem) {
                $candQty = $candItem['quantity'];
                if ($candQty === null) {
                    continue 2;
                }
                $sum = bcadd($sum, $candQty, self::QTY_SCALE);
                $sourceRefs[] = $candItem['ref'] ?? $candItem['stable_key'];
                $sourceNames[] = $candItem['name'];
            }

            if (bccomp($sum, $newItem['quantity'], self::QTY_SCALE) === 0) {
                $matchedNew[$newIdx] = true;
                foreach (array_keys($candidates) as $candIdx) {
                    $matchedOld[$candIdx] = true;
                }
                $changes[] = new PackageItemChange(
                    kind: $isCustomerChange ? PackageItemChangeKind::Merged : PackageItemChangeKind::OperatorCorrection,
                    itemKey: $newItem['stable_key'],
                    name: $newItem['name'],
                    origin: $newItem['origin'],
                    oldRef: implode(', ', $sourceRefs),
                    newRef: $newItem['ref'] ?? $newItem['stable_key'],
                    changedFields: [
                        'merged_from' => [
                            'old' => $sourceNames,
                            'new' => [$newItem['name']],
                        ],
                    ],
                    filterImpact: ['item_structure'],
                    oldQuantity: self::formatDecimal($sum),
                    newQuantity: self::formatDecimal($newItem['quantity']),
                    quantityDelta: '0',
                    oldUnit: $newItem['unit'],
                    newUnit: $newItem['unit'],
                    oldActor: $newItem['actor'],
                    newActor: $newItem['actor'],
                    previousDecisionStatus: null,
                    reviewReason: $isCustomerChange ? 'item_merged_sum_verified' : 'markup_correction_without_source_change',
                    splitTargetRefs: $sourceRefs,
                    isCustomerChange: $isCustomerChange,
                );
            }
        }

        // Проход 3: структурный матчинг (объект, лот, происхождение, нормализованное имя, опционально код/параметры).
        foreach ($oldItems as $oldIdx => $oldItem) {
            if (isset($matchedOld[$oldIdx])) {
                continue;
            }

            $bestIdx = null;
            $bestScore = 0;

            foreach ($newItems as $newIdx => $newItem) {
                if (isset($matchedNew[$newIdx])) {
                    continue;
                }
                if ($oldItem['origin'] !== $newItem['origin']) {
                    continue;
                }
                if ($oldItem['object_ref'] !== $newItem['object_ref'] || $oldItem['lot_id'] !== $newItem['lot_id']) {
                    continue;
                }

                $score = $this->structuralMatchScore($oldItem, $newItem);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestIdx = $newIdx;
                }
            }

            if ($bestIdx !== null && $bestScore >= 60 && isset($newItems[$bestIdx])) {
                $matchedOld[$oldIdx] = true;
                $matchedNew[$bestIdx] = true;
                $pairs[] = ['old' => $oldItem, 'new' => $newItems[$bestIdx]];
            }
        }

        foreach ($pairs as $pair) {
            $change = $this->compareMatchedPair(
                old: $pair['old'],
                new: $pair['new'],
                previousDecision: $previousDecisionsByKey[$pair['old']['stable_key']] ?? $previousDecisionsByKey[$pair['new']['stable_key']] ?? null,
                isCustomerChange: $isCustomerChange,
            );
            if ($change !== null) {
                $changes[] = $change;
            }
        }

        // Остаток: снятые позиции (или unresolved при пропущенной странице в новом составе).
        $hasIncompleteCoverage = $incompletePageVersionIds !== [];
        foreach ($oldItems as $oldIdx => $oldItem) {
            if (isset($matchedOld[$oldIdx])) {
                continue;
            }
            $prevDecision = $previousDecisionsByKey[$oldItem['stable_key']] ?? null;
            $kind = match (true) {
                ! $isCustomerChange => PackageItemChangeKind::OperatorCorrection,
                $hasIncompleteCoverage => PackageItemChangeKind::Unresolved,
                default => PackageItemChangeKind::Removed,
            };

            $changes[] = new PackageItemChange(
                kind: $kind,
                itemKey: $oldItem['stable_key'],
                name: $oldItem['name'],
                origin: $oldItem['origin'],
                oldRef: $oldItem['ref'] ?? $oldItem['stable_key'],
                newRef: null,
                changedFields: [
                    'presence' => ['old' => 'present', 'new' => $hasIncompleteCoverage ? 'unresolved' : 'removed'],
                ],
                filterImpact: $hasIncompleteCoverage ? ['coverage_incomplete'] : ['presence', 'supply_total'],
                oldQuantity: $oldItem['quantity'] !== null ? self::formatDecimal($oldItem['quantity']) : null,
                newQuantity: null,
                quantityDelta: null,
                oldUnit: $oldItem['unit'],
                newUnit: null,
                oldActor: $oldItem['actor'],
                newActor: null,
                previousDecisionStatus: $prevDecision?->status->value,
                reviewReason: ! $isCustomerChange
                    ? 'markup_correction_without_source_change'
                    : ($hasIncompleteCoverage ? 'missing_pages' : 'item_removed_in_new_revision'),
                isCustomerChange: $isCustomerChange,
            );
        }

        // Остаток: добавленные позиции.
        foreach ($newItems as $newIdx => $newItem) {
            if (isset($matchedNew[$newIdx])) {
                continue;
            }
            $kind = match (true) {
                ! $isCustomerChange => PackageItemChangeKind::OperatorCorrection,
                $newItem['status'] === 'unresolved' => PackageItemChangeKind::Unresolved,
                default => PackageItemChangeKind::Added,
            };

            $changes[] = new PackageItemChange(
                kind: $kind,
                itemKey: $newItem['stable_key'],
                name: $newItem['name'],
                origin: $newItem['origin'],
                oldRef: null,
                newRef: $newItem['ref'] ?? $newItem['stable_key'],
                changedFields: [
                    'presence' => ['old' => null, 'new' => $newItem['status'] === 'unresolved' ? 'unresolved' : 'added'],
                ],
                filterImpact: $newItem['status'] === 'unresolved' ? ['coverage_incomplete'] : ['presence', 'supply_total'],
                oldQuantity: null,
                newQuantity: $newItem['quantity'] !== null ? self::formatDecimal($newItem['quantity']) : null,
                quantityDelta: null,
                oldUnit: null,
                newUnit: $newItem['unit'],
                oldActor: null,
                newActor: $newItem['actor'],
                previousDecisionStatus: null,
                reviewReason: ! $isCustomerChange
                    ? 'markup_correction_without_source_change'
                    : ($newItem['status'] === 'unresolved' ? 'unresolved_in_new_revision' : 'item_added_in_new_revision'),
                isCustomerChange: $isCustomerChange,
            );
        }

        return $changes;
    }

    public static function normalizeText(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $lower = str_replace('ё', 'е', $lower);
        $cleaned = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;
        $collapsed = preg_replace('/\s+/u', ' ', trim($cleaned)) ?? trim($cleaned);

        return $collapsed;
    }

    /**
     * @param  NormalizedDiffItem  $old
     * @param  NormalizedDiffItem  $new
     */
    private function compareMatchedPair(
        array $old,
        array $new,
        ?LinkDecisionRecord $previousDecision,
        bool $isCustomerChange,
    ): ?PackageItemChange {
        $changedFields = [];
        $filterImpact = [];

        $actorChanged = $old['actor'] !== $new['actor'];
        if ($actorChanged) {
            $changedFields['actor'] = ['old' => $old['actor'], 'new' => $new['actor']];
            $filterImpact[] = 'actor';
            if ($old['actor'] === 'customer' || $new['actor'] === 'customer') {
                $filterImpact[] = 'supply_total';
            }
        }

        $unitChanged = $old['unit'] !== $new['unit'];
        if ($unitChanged) {
            $changedFields['unit'] = ['old' => $old['unit'], 'new' => $new['unit']];
            $filterImpact[] = 'unit';
        }

        $quantityChanged = false;
        $quantityDelta = null;
        if ($old['quantity'] !== null && $new['quantity'] !== null) {
            if (bccomp($old['quantity'], $new['quantity'], self::QTY_SCALE) !== 0) {
                $quantityChanged = true;
                $changedFields['quantity'] = [
                    'old' => self::formatDecimal($old['quantity']),
                    'new' => self::formatDecimal($new['quantity']),
                ];
                $filterImpact[] = 'quantity';
                if (! $unitChanged) {
                    $quantityDelta = self::formatDecimal(bcsub($new['quantity'], $old['quantity'], self::QTY_SCALE));
                }
            }
        } elseif ($old['quantity'] !== $new['quantity']) {
            $quantityChanged = true;
            $changedFields['quantity'] = [
                'old' => $old['quantity'] !== null ? self::formatDecimal($old['quantity']) : null,
                'new' => $new['quantity'] !== null ? self::formatDecimal($new['quantity']) : null,
            ];
            $filterImpact[] = 'quantity';
        }

        if ($old['demand_kind'] !== $new['demand_kind']) {
            $changedFields['demand_kind'] = ['old' => $old['demand_kind'], 'new' => $new['demand_kind']];
            $filterImpact[] = 'demand_kind';
        }

        if ($old['code'] !== $new['code']) {
            $changedFields['code'] = ['old' => $old['code'], 'new' => $new['code']];
            $filterImpact[] = 'code';
        }

        if ($old['params'] !== $new['params']) {
            $changedFields['params'] = ['old' => $old['params'], 'new' => $new['params']];
            $filterImpact[] = 'params';
        }

        $reorderedOnly = $changedFields === []
            && $old['row_index'] !== null
            && $new['row_index'] !== null
            && $old['row_index'] !== $new['row_index'];

        if ($reorderedOnly) {
            return new PackageItemChange(
                kind: $isCustomerChange ? PackageItemChangeKind::Reordered : PackageItemChangeKind::OperatorCorrection,
                itemKey: $new['stable_key'],
                name: $new['name'],
                origin: $new['origin'],
                oldRef: $old['ref'] ?? $old['stable_key'],
                newRef: $new['ref'] ?? $new['stable_key'],
                changedFields: [
                    'row_index' => ['old' => $old['row_index'], 'new' => $new['row_index']],
                ],
                filterImpact: [],
                oldQuantity: $old['quantity'] !== null ? self::formatDecimal($old['quantity']) : null,
                newQuantity: $new['quantity'] !== null ? self::formatDecimal($new['quantity']) : null,
                quantityDelta: '0',
                oldUnit: $old['unit'],
                newUnit: $new['unit'],
                oldActor: $old['actor'],
                newActor: $new['actor'],
                previousDecisionStatus: $previousDecision?->status->value,
                reviewReason: $isCustomerChange ? 'row_order_changed' : 'markup_correction_without_source_change',
                isCustomerChange: $isCustomerChange,
            );
        }

        if ($changedFields === []) {
            return null;
        }

        $kind = match (true) {
            ! $isCustomerChange => PackageItemChangeKind::OperatorCorrection,
            $actorChanged => PackageItemChangeKind::ActorChanged,
            $unitChanged => PackageItemChangeKind::UnitChanged,
            $quantityChanged => PackageItemChangeKind::QuantityChanged,
            default => PackageItemChangeKind::FieldsChanged,
        };

        $reviewReason = match (true) {
            ! $isCustomerChange => 'markup_correction_without_source_change',
            $actorChanged => 'supply_actor_changed',
            $unitChanged => 'unit_changed',
            $quantityChanged => 'quantity_changed',
            default => 'item_parameters_changed',
        };

        return new PackageItemChange(
            kind: $kind,
            itemKey: $new['stable_key'],
            name: $new['name'],
            origin: $new['origin'],
            oldRef: $old['ref'] ?? $old['stable_key'],
            newRef: $new['ref'] ?? $new['stable_key'],
            changedFields: $changedFields,
            filterImpact: array_values(array_unique($filterImpact)),
            oldQuantity: $old['quantity'] !== null ? self::formatDecimal($old['quantity']) : null,
            newQuantity: $new['quantity'] !== null ? self::formatDecimal($new['quantity']) : null,
            quantityDelta: $quantityDelta,
            oldUnit: $old['unit'],
            newUnit: $new['unit'],
            oldActor: $old['actor'],
            newActor: $new['actor'],
            previousDecisionStatus: $previousDecision?->status->value,
            reviewReason: $reviewReason,
            isCustomerChange: $isCustomerChange,
        );
    }

    /**
     * @param  NormalizedDiffItem  $item
     */
    private function scopedStableKey(array $item): string
    {
        return sprintf(
            '%s|%s|%s|%s',
            $item['origin'],
            $item['object_ref'] ?? '',
            $item['lot_id'] !== null ? (string) $item['lot_id'] : '',
            $item['stable_key'],
        );
    }

    /**
     * @param  NormalizedDiffItem  $old
     * @param  NormalizedDiffItem  $new
     */
    private function structuralMatchScore(array $old, array $new): int
    {
        $score = 0;

        if ($old['code'] !== null && $new['code'] !== null && $old['code'] === $new['code']) {
            $score += 70;
        }

        if ($old['normalized_name'] !== '' && $old['normalized_name'] === $new['normalized_name']) {
            $score += 80;
        } else {
            $overlap = $this->tokenOverlapRatio($old['normalized_name'], $new['normalized_name']);
            if ($overlap >= 0.75) {
                $score += 65;
            } elseif ($overlap >= 0.5) {
                $score += 45;
            }
        }

        if ($old['unit'] !== null && $old['unit'] === $new['unit']) {
            $score += 15;
        }
        if ($old['demand_kind'] !== null && $old['demand_kind'] === $new['demand_kind']) {
            $score += 10;
        }

        return $score;
    }

    /**
     * @param  NormalizedDiffItem  $old
     * @param  NormalizedDiffItem  $new
     */
    private function canParticipateInSplitOrMerge(array $old, array $new): bool
    {
        if ($old['origin'] !== $new['origin']) {
            return false;
        }
        if ($old['object_ref'] !== $new['object_ref'] || $old['lot_id'] !== $new['lot_id']) {
            return false;
        }
        if ($old['unit'] === null || $new['unit'] === null || $old['unit'] !== $new['unit']) {
            return false;
        }
        if ($old['quantity'] === null || $new['quantity'] === null) {
            return false;
        }

        return $this->tokenOverlapRatio($old['normalized_name'], $new['normalized_name']) >= 0.34;
    }

    private function tokenOverlapRatio(string $a, string $b): float
    {
        $tokensA = array_values(array_unique(array_filter(explode(' ', $a), static fn (string $t): bool => mb_strlen($t, 'UTF-8') >= 2)));
        $tokensB = array_values(array_unique(array_filter(explode(' ', $b), static fn (string $t): bool => mb_strlen($t, 'UTF-8') >= 2)));

        if ($tokensA === [] || $tokensB === []) {
            return 0.0;
        }

        $shared = count(array_intersect($tokensA, $tokensB));
        $denom = min(count($tokensA), count($tokensB));

        return $shared / $denom;
    }

    private static function formatDecimal(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }

        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' || $trimmed === '-0' ? '0' : $trimmed;
    }
}
