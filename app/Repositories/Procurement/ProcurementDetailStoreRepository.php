<?php

declare(strict_types=1);

namespace App\Repositories\Procurement;

use App\Enums\Procurement\AwardStatus;
use App\Enums\Procurement\ProcurementStatus;
use App\Models\Procurement\Award;
use App\Models\Procurement\Bid;
use App\Models\Procurement\Financing;
use App\Models\Procurement\Lot;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\Protocol;
use App\Models\Procurement\PurchaseItem;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileBindingCode;
use App\Repositories\Procurement\Intelligence\Lots\LotProfileInput;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Запись detail-таблиц закупки (`prc_lots`, `prc_financing`, `prc_items`, `prc_protocols`,
 * `prc_bids`, `prc_awards`) для tab-процессоров. Процессоры пишут через этот repository.
 * У финансирования и позиций нет unique по естественному ключу: финансирование заменяется
 * целиком, позиции используют updateOrCreate по составному ключу `(procurement_id, lot_id, position_number)`.
 */
final readonly class ProcurementDetailStoreRepository
{
    /**
     * Upsert явного лота закупки по `(procurement_id, lot_guid)` (если `lot_guid` задан)
     * или по `(procurement_id, lot_number)`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertLot(int $procurementId, int $lotNumber, array $attributes): Lot
    {
        $lotGuid = isset($attributes['lot_guid']) && is_string($attributes['lot_guid']) && trim($attributes['lot_guid']) !== ''
            ? trim($attributes['lot_guid'])
            : null;

        $lot = null;
        if ($lotGuid !== null) {
            $lot = Lot::query()
                ->where('procurement_id', $procurementId)
                ->where('lot_guid', $lotGuid)
                ->first();
        }

        if ($lot === null) {
            $lot = Lot::query()->firstOrNew([
                'procurement_id' => $procurementId,
                'lot_number' => $lotNumber,
            ]);
        }

        $lot->fill([
            ...$attributes,
            'procurement_id' => $procurementId,
            'lot_number' => $lotNumber,
            'lot_guid' => $lotGuid,
        ]);
        $lot->save();

        return $lot;
    }

    /** @param list<int> $lotNumbers */
    public function deleteLotsMissing(int $procurementId, array $lotNumbers): void
    {
        $query = Lot::query()->where('procurement_id', $procurementId);

        if ($lotNumbers === []) {
            $query->delete();

            return;
        }

        $query->whereNotIn('lot_number', $lotNumbers)->delete();
    }

    /**
     * @return array{byGuid: array<string, int>, byNumber: array<int, int>}
     */
    public function lotLookupMap(int $procurementId): array
    {
        $byGuid = [];
        $byNumber = [];

        $lots = Lot::query()
            ->where('procurement_id', $procurementId)
            ->orderBy('lot_number')
            ->get(['id', 'lot_number', 'lot_guid']);

        foreach ($lots as $lot) {
            $lotId = $this->intAttr($lot, 'id');
            $lotNumber = $this->intAttr($lot, 'lot_number');
            $lotGuid = $this->nullableStringAttr($lot, 'lot_guid');
            $byNumber[$lotNumber] = $lotId;
            if ($lotGuid !== null && trim($lotGuid) !== '') {
                $byGuid[trim($lotGuid)] = $lotId;
            }
        }

        return ['byGuid' => $byGuid, 'byNumber' => $byNumber];
    }

    /**
     * @param  array{byGuid: array<string, int>, byNumber: array<int, int>}  $lotMap
     */
    public function resolveLotIdFromMap(array $lotMap, ?string $lotGuid, ?int $lotNumber): ?int
    {
        $normalizedGuid = $lotGuid !== null ? trim($lotGuid) : '';
        if ($normalizedGuid !== '' && isset($lotMap['byGuid'][$normalizedGuid])) {
            return $lotMap['byGuid'][$normalizedGuid];
        }
        if ($lotNumber !== null && isset($lotMap['byNumber'][$lotNumber])) {
            return $lotMap['byNumber'][$lotNumber];
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceFinancing(int $procurementId, array $rows): void
    {
        Financing::query()->where('procurement_id', $procurementId)->delete();

        foreach ($rows as $row) {
            Financing::query()->create([...$row, 'procurement_id' => $procurementId]);
        }
    }

    /**
     * Lot-aware upsert позиции по `(procurement_id, lot_id, position_number)`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertItem(int $procurementId, array $attributes): void
    {
        $lotId = isset($attributes['lot_id']) && is_int($attributes['lot_id']) ? $attributes['lot_id'] : null;

        PurchaseItem::query()->updateOrCreate(
            [
                'procurement_id' => $procurementId,
                'lot_id' => $lotId,
                'position_number' => $attributes['position_number'],
            ],
            [
                ...$attributes,
                'lot_id' => $lotId,
            ],
        );
    }

    /** @return Collection<int, PurchaseItem> */
    public function classifierBatch(int $after, int $limit, bool $lock): Collection
    {
        $query = PurchaseItem::query()
            ->where('id', '>', $after)
            ->whereNotNull('classifier_evidence')
            ->orderBy('id')
            ->limit($limit);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get(['id', 'classifier_evidence', 'okpd2_ref_id', 'ktru_ref_id']);
    }

    public function fillClassifierLinks(PurchaseItem $item, ?int $okpd2, ?int $ktru): void
    {
        if ($okpd2 !== null && $item->getAttribute('okpd2_ref_id') === null) {
            $item->setAttribute('okpd2_ref_id', $okpd2);
        }
        if ($ktru !== null && $item->getAttribute('ktru_ref_id') === null) {
            $item->setAttribute('ktru_ref_id', $ktru);
        }
        if ($item->isDirty()) {
            $item->save();
        }
    }

    /**
     * @param  list<int>  $positionNumbers
     * @param  list<array{lot_id: int|null, position_number: int}>|null  $itemKeys
     */
    public function deleteItemsMissingFromSnapshot(int $procurementId, array $positionNumbers, ?array $itemKeys = null): void
    {
        $query = PurchaseItem::query()->where('procurement_id', $procurementId);

        if ($itemKeys !== null) {
            if ($itemKeys === []) {
                $query->delete();

                return;
            }

            $keepIds = PurchaseItem::query()
                ->where('procurement_id', $procurementId)
                ->where(function ($scope) use ($itemKeys): void {
                    foreach ($itemKeys as $itemKey) {
                        $scope->orWhere(function ($branch) use ($itemKey): void {
                            if ($itemKey['lot_id'] === null) {
                                $branch->whereNull('lot_id');
                            } else {
                                $branch->where('lot_id', $itemKey['lot_id']);
                            }
                            $branch->where('position_number', $itemKey['position_number']);
                        });
                    }
                })
                ->pluck('id');

            $query->whereNotIn('id', $keepIds)->delete();

            return;
        }

        if ($positionNumbers === []) {
            $query->delete();

            return;
        }

        $query->whereNotIn('position_number', $positionNumbers)->delete();
    }

    /**
     * Upsert по естественному ключу `(procurement_id, source_number)`.
     * `source_number` может быть `null` (протокол без явного номера в источнике) —
     * тогда естественный ключ вырождается в «единственный протокол закупки без номера».
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertProtocol(int $procurementId, ?string $sourceNumber, array $attributes): Protocol
    {
        return Protocol::query()->updateOrCreate(
            [
                'procurement_id' => $procurementId,
                'source_number' => $sourceNumber,
            ],
            $attributes,
        );
    }

    /**
     * Lot-aware upsert по `(procurement_id, lot_id, protocol_id, organization_id)` для
     * идентифицированных участников или `(procurement_id, lot_id, protocol_id, participant_ordinal)`
     * для анонимных. Включает `lot_id` в ключ, чтобы один поставщик мог подаваться на разные лоты
     * одного протокола без PG `23505`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertBid(
        int $procurementId,
        ?int $protocolId,
        ?int $organizationId,
        ?int $participantOrdinal,
        array $attributes,
        ?int $lotId = null,
    ): Bid {
        $key = [
            'procurement_id' => $procurementId,
            'lot_id' => $lotId,
            'protocol_id' => $protocolId,
            'organization_id' => $organizationId,
        ];

        if ($organizationId === null) {
            $key['participant_ordinal'] = $participantOrdinal;
        }

        return Bid::query()->updateOrCreate($key, [...$attributes, 'lot_id' => $lotId]);
    }

    /**
     * Upsert по `(procurement_id, lot_id)` — один итог на лот (44-ФЗ однолотовая закупка —
     * `lot_id = null`).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertAward(int $procurementId, ?int $lotId, array $attributes): Award
    {
        $award = Award::query()->firstOrNew([
            'procurement_id' => $procurementId,
            'lot_id' => $lotId,
        ]);

        if ($award->getAttribute('uuid') === null) {
            $award->setAttribute('uuid', (string) Str::uuid7());
        }
        $award->fill($attributes);
        $award->save();

        return $award;
    }

    /**
     * Возвращает все уникальные `winner_org_id` по всем актуальным `prc_awards` закупки.
     *
     * @return list<int>
     */
    public function winnerOrganizationIds(int $procurementId): array
    {
        $ids = Award::query()
            ->where('procurement_id', $procurementId)
            ->whereNotNull('winner_org_id')
            ->distinct()
            ->pluck('winner_org_id')
            ->all();

        $result = [];
        foreach ($ids as $id) {
            if (is_int($id) || is_string($id)) {
                $result[] = (int) $id;
            }
        }

        return $result;
    }

    /**
     * Формирует входные профили для post-commit синхронизации `intel.intel_lot_profiles`:
     * - если в `prc_lots` есть явные лоты → по строке с `binding_id = 1` (`explicit_lot`);
     * - если `prc_lots` пуст (однолотовая закупка без явных лотов) → ровно 1 строка с
     *   `binding_id = 2` (`single_procurement_scope`, `lot_id = null`).
     *
     * @return list<LotProfileInput>
     */
    public function buildLotProfileInputs(Procurement $procurement, DateTimeImmutable $observedAt): array
    {
        $lots = Lot::query()
            ->where('procurement_id', $procurement->id)
            ->orderBy('lot_number')
            ->get();

        $items = PurchaseItem::query()
            ->where('procurement_id', $procurement->id)
            ->orderBy('position_number')
            ->get(['lot_id', 'classifier_code', 'classifier_scheme']);

        $bids = Bid::query()
            ->where('procurement_id', $procurement->id)
            ->get(['lot_id']);

        $awards = Award::query()
            ->where('procurement_id', $procurement->id)
            ->get(['lot_id', 'status', 'final_price', 'winner_org_id']);

        /** @var array<string, int> $itemCounts */
        $itemCounts = [];
        /** @var array<string, string> $firstOkpd2ByLot */
        $firstOkpd2ByLot = [];
        foreach ($items as $item) {
            $scopeKey = self::lotScopeMapKey($this->nullableIntAttr($item, 'lot_id'));
            $itemCounts[$scopeKey] = ($itemCounts[$scopeKey] ?? 0) + 1;
            $classifierCode = $this->nullableStringAttr($item, 'classifier_code');
            $classifierScheme = $this->nullableStringAttr($item, 'classifier_scheme');
            if (! isset($firstOkpd2ByLot[$scopeKey])
                && $classifierCode !== null
                && trim($classifierCode) !== ''
                && $classifierScheme === 'okpd2') {
                $firstOkpd2ByLot[$scopeKey] = trim($classifierCode);
            }
        }

        /** @var array<string, int> $bidCounts */
        $bidCounts = [];
        foreach ($bids as $bid) {
            $scopeKey = self::lotScopeMapKey($this->nullableIntAttr($bid, 'lot_id'));
            $bidCounts[$scopeKey] = ($bidCounts[$scopeKey] ?? 0) + 1;
        }

        /** @var array<string, list<Award>> $awardsByLot */
        $awardsByLot = [];
        foreach ($awards as $award) {
            $scopeKey = self::lotScopeMapKey($this->nullableIntAttr($award, 'lot_id'));
            $awardsByLot[$scopeKey][] = $award;
        }

        if ($lots->isEmpty()) {
            $nullKey = self::lotScopeMapKey(null);
            $lotAwards = $awardsByLot[$nullKey] ?? [];
            $primaryAward = $lotAwards[0] ?? null;

            return [
                new LotProfileInput(
                    procurementId: (int) $procurement->id,
                    lotId: null,
                    lotExternalKey: LotProfileInput::SINGLE_PROCUREMENT_EXTERNAL_KEY,
                    binding: LotProfileBindingCode::SingleProcurementScope,
                    lotNumber: null,
                    title: $procurement->title !== '' ? $procurement->title : null,
                    initialPrice: $procurement->initial_price !== null ? (string) $procurement->initial_price : null,
                    currency: $procurement->currency !== '' ? $procurement->currency : null,
                    status: $procurement->status->value,
                    okpd2Code: $firstOkpd2ByLot[$nullKey] ?? null,
                    observedAt: $observedAt,
                    coverage: [
                        'items_count' => $itemCounts[$nullKey] ?? 0,
                        'bids_count' => $bidCounts[$nullKey] ?? 0,
                        'awards_count' => count($lotAwards),
                    ],
                    summaryJson: $this->awardSummary($primaryAward),
                ),
            ];
        }

        $profiles = [];
        foreach ($lots as $lot) {
            $lotId = $this->intAttr($lot, 'id');
            $lotNumber = $this->intAttr($lot, 'lot_number');
            $lotGuid = $this->nullableStringAttr($lot, 'lot_guid');
            $subject = $this->nullableStringAttr($lot, 'subject');
            $initialPrice = $this->nullableStringAttr($lot, 'initial_price');
            $lotCurrency = $this->nullableStringAttr($lot, 'currency');
            $okpd2Code = $this->nullableStringAttr($lot, 'okpd2_code');
            $okvedCode = $this->nullableStringAttr($lot, 'okved_code');
            $statusAttr = $lot->getAttribute('status');
            $lotStatus = $statusAttr instanceof ProcurementStatus
                ? $statusAttr->value
                : (is_string($statusAttr) ? $statusAttr : null);

            $scopeKey = self::lotScopeMapKey($lotId);
            $lotAwards = $awardsByLot[$scopeKey] ?? [];
            $primaryAward = $lotAwards[0] ?? null;
            $currency = ($lotCurrency !== null && $lotCurrency !== '')
                ? $lotCurrency
                : ($procurement->currency !== '' ? $procurement->currency : null);

            $summary = [
                ...array_filter([
                    'lot_guid' => ($lotGuid !== null && $lotGuid !== '') ? $lotGuid : null,
                    'okved_code' => ($okvedCode !== null && $okvedCode !== '') ? $okvedCode : null,
                    'is_centralized' => (bool) $lot->getAttribute('is_centralized'),
                ], static fn (mixed $v): bool => $v !== null),
                ...$this->awardSummary($primaryAward),
            ];

            $profiles[] = new LotProfileInput(
                procurementId: (int) $procurement->id,
                lotId: $lotId,
                lotExternalKey: LotProfileInput::externalKeyForLot($lotNumber, $lotGuid),
                binding: LotProfileBindingCode::ExplicitLot,
                lotNumber: $lotNumber,
                title: ($subject !== null && $subject !== '') ? $subject : null,
                initialPrice: $initialPrice,
                currency: $currency,
                status: $lotStatus,
                okpd2Code: ($okpd2Code !== null && $okpd2Code !== '') ? $okpd2Code : ($firstOkpd2ByLot[$scopeKey] ?? null),
                observedAt: $observedAt,
                coverage: [
                    'items_count' => $itemCounts[$scopeKey] ?? 0,
                    'bids_count' => $bidCounts[$scopeKey] ?? 0,
                    'awards_count' => count($lotAwards),
                ],
                summaryJson: $summary,
            );
        }

        return $profiles;
    }

    private static function lotScopeMapKey(?int $lotId): string
    {
        return $lotId === null ? 'scope:null' : 'scope:'.$lotId;
    }

    /**
     * @return array<string, mixed>
     */
    private function awardSummary(?Award $award): array
    {
        if ($award === null) {
            return [];
        }
        $statusAttr = $award->getAttribute('status');
        $statusValue = $statusAttr instanceof AwardStatus
            ? $statusAttr->value
            : (is_string($statusAttr) ? $statusAttr : null);

        return array_filter([
            'award_status' => $statusValue,
            'final_price' => $this->nullableStringAttr($award, 'final_price'),
            'winner_org_id' => $this->nullableIntAttr($award, 'winner_org_id'),
        ], static fn (mixed $v): bool => $v !== null);
    }

    private function intAttr(Model $model, string $name): int
    {
        $value = $model->getAttribute($name);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new \LogicException("Model attribute '{$name}' must be an integer.");
    }

    private function nullableIntAttr(Model $model, string $name): ?int
    {
        $value = $model->getAttribute($name);
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private function nullableStringAttr(Model $model, string $name): ?string
    {
        $value = $model->getAttribute($name);
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }
}
