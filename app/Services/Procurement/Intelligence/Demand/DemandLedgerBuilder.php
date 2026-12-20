<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Demand;

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateItemRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateResourceRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandLedger;
use App\Dto\Procurement\Intelligence\Demand\DemandLine;
use App\Dto\Procurement\Intelligence\Demand\DemandQuantityTotal;
use App\Dto\Procurement\Intelligence\Demand\EstimateDuplicateCluster;
use App\Dto\Procurement\Intelligence\Demand\NormalizedQuantity;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Demand\DemandEstimateReadRepository;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Support\Numbers\DecimalNormalizer;
use Illuminate\Database\Eloquent\Builder;

/**
 * Детерминированный построитель ведомости потребности по опубликованным сметам закупки (05.1, S05).
 *
 * Гарантирует:
 * - строгое разделение ССР / ОС / ЛСР / ВОР / дефектной ведомости / КС-3 / offer_example (0 двойного счёта);
 * - исключение дублей форматов и перенос осиротевших/спорных дублей в «Нужно уточнить»;
 * - запрет попадания `offer_example` и `is_deductible` в положительные итоги поставки `supply`;
 * - суммирование объёмов поставки строго по совместимым размерностям `CanonicalUnit`.
 */
final readonly class DemandLedgerBuilder
{
    public function __construct(
        private DemandEstimateReadRepository $repository = new DemandEstimateReadRepository,
        private QuantityNormalizer $quantityNormalizer = new QuantityNormalizer,
        private EstimateDuplicateClusterBuilder $clusterBuilder = new EstimateDuplicateClusterBuilder,
    ) {}

    /**
     * @param  Builder<Estimate>|null  $estimateScope
     * @param  Builder<Document>|null  $documentScope
     */
    public function buildForProcurement(
        int $procurementId,
        ?Builder $estimateScope = null,
        ?Builder $documentScope = null,
        ?User $actor = null,
    ): DemandLedger {
        $records = $this->repository->loadForProcurement(
            procurementId: $procurementId,
            estimateScope: $estimateScope,
            documentScope: $documentScope,
            actor: $actor,
        );

        return $this->buildFromRecords($procurementId, $records);
    }

    /**
     * @param  list<DemandEstimateRecord>  $records
     */
    public function buildFromRecords(int $procurementId, array $records): DemandLedger
    {
        $clusters = $this->clusterBuilder->build($records);

        /** @var array<int, EstimateDuplicateCluster> $clusterByEstimateId */
        $clusterByEstimateId = [];
        foreach ($clusters as $cluster) {
            foreach ($cluster->memberEstimateIds as $estimateId) {
                $clusterByEstimateId[$estimateId] = $cluster;
            }
        }

        /** @var array<string, numeric-string> $lsrMoneyTotals */
        $lsrMoneyTotals = [];
        /** @var array<string, numeric-string> $summaryLevelTotals */
        $summaryLevelTotals = [];
        /** @var array<string, numeric-string> $objectLevelTotals */
        $objectLevelTotals = [];
        /** @var list<DemandLine> $lines */
        $lines = [];

        foreach ($records as $record) {
            $cluster = $clusterByEstimateId[$record->id];
            $clusterStatus = $cluster->statusFor($record->id);

            if ($clusterStatus === DuplicateClusterStatus::Canonical && $record->totalAmount !== null) {
                if ($record->estimateLevel === EstimateLevel::Local) {
                    $lsrMoneyTotals[$record->currency] = bcadd($lsrMoneyTotals[$record->currency] ?? '0.00', $record->totalAmount, 2);
                } elseif ($record->estimateLevel === EstimateLevel::Summary) {
                    $summaryLevelTotals[$record->currency] = bcadd($summaryLevelTotals[$record->currency] ?? '0.00', $record->totalAmount, 2);
                } elseif ($record->estimateLevel === EstimateLevel::Object) {
                    $objectLevelTotals[$record->currency] = bcadd($objectLevelTotals[$record->currency] ?? '0.00', $record->totalAmount, 2);
                }
            }

            // Вторичные дубли форматов сохраняются в `sources` и `clusters` как дополнительные
            // свидетельства, но не дублируют строки потребности в ведомости.
            if ($clusterStatus === DuplicateClusterStatus::Duplicate) {
                continue;
            }

            $clusterEvidence = ['estimate:'.$record->id];
            foreach ($cluster->duplicateEstimateIds as $dupId) {
                $clusterEvidence[] = 'duplicate_estimate:'.$dupId;
            }

            if ($record->items === [] && $clusterStatus === DuplicateClusterStatus::Disputed) {
                $lines[] = $this->buildDisputedEstimatePlaceholderLine($record, $cluster, $clusterEvidence);

                continue;
            }

            foreach ($record->items as $item) {
                $itemLine = $this->buildItemLine($record, $item, $cluster, $clusterStatus, $clusterEvidence);
                $lines[] = $itemLine;

                foreach ($item->resources as $resource) {
                    $lines[] = $this->buildResourceLine($record, $item, $resource, $cluster, $clusterStatus, $clusterEvidence);
                }
            }
        }

        ksort($lsrMoneyTotals);
        ksort($summaryLevelTotals);
        ksort($objectLevelTotals);

        $supplyTotals = $this->aggregateSupplyQuantities($lines);

        return new DemandLedger(
            procurementId: $procurementId,
            sources: $records,
            clusters: $clusters,
            lines: $lines,
            lsrMoneyTotalsByCurrency: $lsrMoneyTotals,
            summaryLevelTotalsByCurrency: $summaryLevelTotals,
            objectLevelTotalsByCurrency: $objectLevelTotals,
            supplyQuantityTotalsByDimension: $supplyTotals,
        );
    }

    /**
     * @param  list<string>  $clusterEvidence
     */
    private function buildDisputedEstimatePlaceholderLine(
        DemandEstimateRecord $record,
        EstimateDuplicateCluster $cluster,
        array $clusterEvidence,
    ): DemandLine {
        $emptyQty = $this->quantityNormalizer->normalize(
            quantity: null,
            unitRaw: null,
            basis: QuantityBasis::Unknown,
        );

        return new DemandLine(
            lineKey: sprintf('est:%d:disputed', $record->id),
            procurementId: $record->procurementId,
            estimateId: $record->id,
            documentId: $record->documentId,
            documentVersionId: $record->documentVersionId,
            documentTitle: $record->documentTitle,
            estimateNumber: $record->estimateNumber,
            estimateLevel: $record->estimateLevel,
            sourceFormat: $record->sourceFormat,
            clusterKey: $cluster->clusterKey,
            clusterStatus: DuplicateClusterStatus::Disputed,
            canonicalEstimateId: null,
            sourceOrigin: 'estimate_disputed',
            itemId: null,
            resourceId: null,
            rowIndex: null,
            sourcePositionNumber: null,
            sectionTitle: null,
            workTypeTitle: null,
            code: null,
            name: $record->title,
            demandKind: $record->estimateLevel->isOfferExample() ? DemandKind::OfferExample : DemandKind::SummaryTotal,
            demandSubkind: $record->estimateLevel->isOfferExample() ? DemandSubkind::OfferExample : DemandSubkind::SummaryTotal,
            quantity: $emptyQty,
            unitPriceCurr: null,
            totalPriceCurr: $record->totalAmount,
            currency: $record->currency,
            bucket: DemandSheetBucket::NeedsClarification,
            includedInSupplyTotals: false,
            includedInMoneyTotals: false,
            clarificationReason: $cluster->disputeReason ?? 'disputed_duplicate_cluster',
            evidenceRefs: $clusterEvidence,
        );
    }

    /**
     * @param  list<string>  $clusterEvidence
     */
    private function buildItemLine(
        DemandEstimateRecord $record,
        DemandEstimateItemRecord $item,
        EstimateDuplicateCluster $cluster,
        DuplicateClusterStatus $clusterStatus,
        array $clusterEvidence,
    ): DemandLine {
        [$demandKind, $demandSubkind] = $this->classifyItem($record, $item);
        $quantity = $this->quantityNormalizer->normalizeItem($item);

        [$bucket, $clarificationReason] = $this->resolveBucketAndReason(
            record: $record,
            cluster: $cluster,
            clusterStatus: $clusterStatus,
            demandKind: $demandKind,
            quantity: $quantity,
            isConfirmedSupply: ($item->attributes['confirmed_supply'] ?? false) === true,
        );

        $includedInSupply = $this->isEligibleForSupplyTotals($record, $clusterStatus, $demandKind, $quantity, $bucket);
        $includedInMoney = $clusterStatus->isCanonical()
            && $record->estimateLevel->isAdditiveMoneyLevel()
            && $demandKind !== DemandKind::OfferExample
            && $demandKind !== DemandKind::SummaryTotal;

        return new DemandLine(
            lineKey: sprintf('est:%d:item:%d', $record->id, $item->id),
            procurementId: $record->procurementId,
            estimateId: $record->id,
            documentId: $record->documentId,
            documentVersionId: $record->documentVersionId,
            documentTitle: $record->documentTitle,
            estimateNumber: $record->estimateNumber,
            estimateLevel: $record->estimateLevel,
            sourceFormat: $record->sourceFormat,
            clusterKey: $cluster->clusterKey,
            clusterStatus: $clusterStatus,
            canonicalEstimateId: $cluster->canonicalEstimateId,
            sourceOrigin: 'estimate_item',
            itemId: $item->id,
            resourceId: null,
            rowIndex: $item->rowIndex,
            sourcePositionNumber: $item->sourcePositionNumber,
            sectionTitle: $item->sectionTitle,
            workTypeTitle: $item->workTypeTitle,
            code: $item->code,
            name: $item->name,
            demandKind: $demandKind,
            demandSubkind: $demandSubkind,
            quantity: $quantity,
            unitPriceCurr: DecimalNormalizer::normalize($item->unitPriceCurr),
            totalPriceCurr: DecimalNormalizer::normalize($item->totalPriceCurr),
            currency: $record->currency,
            bucket: $bucket,
            includedInSupplyTotals: $includedInSupply,
            includedInMoneyTotals: $includedInMoney,
            clarificationReason: $clarificationReason,
            evidenceRefs: [...$clusterEvidence, 'item:'.$item->id],
        );
    }

    /**
     * @param  list<string>  $clusterEvidence
     */
    private function buildResourceLine(
        DemandEstimateRecord $record,
        DemandEstimateItemRecord $item,
        DemandEstimateResourceRecord $resource,
        EstimateDuplicateCluster $cluster,
        DuplicateClusterStatus $clusterStatus,
        array $clusterEvidence,
    ): DemandLine {
        [$demandKind, $demandSubkind] = $this->classifyResource($record, $item, $resource);
        $quantity = $this->quantityNormalizer->normalizeResource($resource, $item);

        [$bucket, $clarificationReason] = $this->resolveBucketAndReason(
            record: $record,
            cluster: $cluster,
            clusterStatus: $clusterStatus,
            demandKind: $demandKind,
            quantity: $quantity,
            isConfirmedSupply: ($resource->analysisProvenance['confirmed_supply'] ?? false) === true,
        );

        $includedInSupply = $this->isEligibleForSupplyTotals($record, $clusterStatus, $demandKind, $quantity, $bucket);

        return new DemandLine(
            lineKey: sprintf('est:%d:item:%d:res:%d', $record->id, $item->id, $resource->id),
            procurementId: $record->procurementId,
            estimateId: $record->id,
            documentId: $record->documentId,
            documentVersionId: $record->documentVersionId,
            documentTitle: $record->documentTitle,
            estimateNumber: $record->estimateNumber,
            estimateLevel: $record->estimateLevel,
            sourceFormat: $record->sourceFormat,
            clusterKey: $cluster->clusterKey,
            clusterStatus: $clusterStatus,
            canonicalEstimateId: $cluster->canonicalEstimateId,
            sourceOrigin: 'estimate_resource',
            itemId: $item->id,
            resourceId: $resource->id,
            rowIndex: $item->rowIndex,
            sourcePositionNumber: $item->sourcePositionNumber,
            sectionTitle: $item->sectionTitle,
            workTypeTitle: $item->workTypeTitle,
            code: $resource->code,
            name: $resource->name,
            demandKind: $demandKind,
            demandSubkind: $demandSubkind,
            quantity: $quantity,
            unitPriceCurr: DecimalNormalizer::normalize($resource->priceCurr),
            totalPriceCurr: null,
            currency: $record->currency,
            bucket: $bucket,
            includedInSupplyTotals: $includedInSupply,
            includedInMoneyTotals: false,
            clarificationReason: $clarificationReason,
            evidenceRefs: [...$clusterEvidence, 'item:'.$item->id, 'resource:'.$resource->id],
        );
    }

    /**
     * @return array{0: DemandKind, 1: DemandSubkind}
     */
    private function classifyItem(DemandEstimateRecord $record, DemandEstimateItemRecord $item): array
    {
        if ($record->estimateLevel->isOfferExample()) {
            return [DemandKind::OfferExample, DemandSubkind::OfferExample];
        }

        if ($record->estimateLevel->isSummaryRollup() || $item->isCumulativeSummaryRow()) {
            return [DemandKind::SummaryTotal, DemandSubkind::SummaryTotal];
        }

        if ($this->isCustomerSupplied($item->name, $item->attributes)) {
            return [DemandKind::WorkOnly, DemandSubkind::CustomerSupplied];
        }

        if ($this->isDemolition($item->name)) {
            return [DemandKind::WorkOnly, DemandSubkind::Demolition];
        }

        if ($this->itemHasSupplyResources($item)) {
            return [DemandKind::WorkWithMaterials, DemandSubkind::WorkSection];
        }

        if ($this->isStandaloneSupplyItem($item)) {
            return [DemandKind::Supply, $this->standaloneSupplySubkind($item)];
        }

        return [DemandKind::WorkOnly, DemandSubkind::WorkSection];
    }

    /**
     * @return array{0: DemandKind, 1: DemandSubkind}
     */
    private function classifyResource(
        DemandEstimateRecord $record,
        DemandEstimateItemRecord $item,
        DemandEstimateResourceRecord $resource,
    ): array {
        if ($record->estimateLevel->isOfferExample()) {
            return [DemandKind::OfferExample, DemandSubkind::OfferExample];
        }

        if ($record->estimateLevel->isSummaryRollup() || $item->isCumulativeSummaryRow()) {
            return [DemandKind::SummaryTotal, DemandSubkind::SummaryTotal];
        }

        if (
            $this->isCustomerSupplied($resource->name, $resource->analysisProvenance)
            || $this->isCustomerSupplied($item->name, $item->attributes)
        ) {
            return [DemandKind::WorkOnly, DemandSubkind::CustomerSupplied];
        }

        return match ($resource->resourceType) {
            ResourceType::Material => [DemandKind::Supply, DemandSubkind::SupplyMaterial],
            ResourceType::Equipment => [DemandKind::Supply, DemandSubkind::SupplyEquipment],
            ResourceType::Machine => [DemandKind::WorkOnly, DemandSubkind::MachineryHours],
            ResourceType::Labor => [DemandKind::WorkOnly, DemandSubkind::LaborHours],
            ResourceType::Overhead => [DemandKind::SummaryTotal, DemandSubkind::Overhead],
            ResourceType::Other => [DemandKind::WorkOnly, DemandSubkind::Service],
        };
    }

    /**
     * @return array{0: DemandSheetBucket, 1: ?string}
     */
    private function resolveBucketAndReason(
        DemandEstimateRecord $record,
        EstimateDuplicateCluster $cluster,
        DuplicateClusterStatus $clusterStatus,
        DemandKind $demandKind,
        NormalizedQuantity $quantity,
        bool $isConfirmedSupply,
    ): array {
        if ($clusterStatus === DuplicateClusterStatus::Disputed) {
            return [DemandSheetBucket::NeedsClarification, $cluster->disputeReason ?? 'disputed_duplicate_cluster'];
        }

        if ($record->estimateLevel === EstimateLevel::Unknown) {
            return [DemandSheetBucket::NeedsClarification, 'unknown_estimate_level'];
        }

        if ($quantity->exclusionReason === 'unproven_consumption_rate') {
            return [DemandSheetBucket::NeedsClarification, 'unproven_consumption_rate'];
        }

        if ($quantity->exclusionReason === 'unrecognized_unit') {
            return [DemandSheetBucket::NeedsClarification, 'unrecognized_unit'];
        }

        if ($quantity->exclusionReason === 'negative_quantity') {
            return [DemandSheetBucket::NeedsClarification, 'negative_quantity'];
        }

        if ($quantity->exclusionReason === 'missing_quantity' && $demandKind !== DemandKind::SummaryTotal) {
            return [DemandSheetBucket::NeedsClarification, 'missing_quantity'];
        }

        if (
            $isConfirmedSupply
            && $demandKind === DemandKind::Supply
            && $record->estimateLevel === EstimateLevel::Local
            && $quantity->isSummable
            && ! $quantity->isDeductible
        ) {
            return [DemandSheetBucket::Confirmed, null];
        }

        return [DemandSheetBucket::NormativeResources, null];
    }

    private function isEligibleForSupplyTotals(
        DemandEstimateRecord $record,
        DuplicateClusterStatus $clusterStatus,
        DemandKind $demandKind,
        NormalizedQuantity $quantity,
        DemandSheetBucket $bucket,
    ): bool {
        if ($clusterStatus !== DuplicateClusterStatus::Canonical) {
            return false;
        }

        if ($record->estimateLevel !== EstimateLevel::Local) {
            return false;
        }

        if ($demandKind !== DemandKind::Supply) {
            return false;
        }

        if ($bucket === DemandSheetBucket::NeedsClarification) {
            return false;
        }

        return $quantity->isSummable && ! $quantity->isDeductible && $quantity->valueSi !== null;
    }

    private function itemHasSupplyResources(DemandEstimateItemRecord $item): bool
    {
        foreach ($item->resources as $resource) {
            if ($resource->resourceType === ResourceType::Material || $resource->resourceType === ResourceType::Equipment) {
                return true;
            }
        }

        return false;
    }

    private function isStandaloneSupplyItem(DemandEstimateItemRecord $item): bool
    {
        if (($item->attributes['is_supply'] ?? false) === true) {
            return true;
        }

        if ($item->hasEquipmentCosts()) {
            return true;
        }

        $code = mb_strtoupper(trim((string) ($item->code ?? '')), 'UTF-8');
        if ($code === '') {
            return false;
        }

        foreach (['ФССЦ', 'ТССЦ', 'ФСБЦ', 'ТСЦ', 'ОБ-', 'МАТ-', 'ОБОР-'] as $prefix) {
            if (str_starts_with($code, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function standaloneSupplySubkind(DemandEstimateItemRecord $item): DemandSubkind
    {
        if ($item->hasEquipmentCosts()) {
            return DemandSubkind::SupplyEquipment;
        }

        $code = mb_strtoupper(trim((string) ($item->code ?? '')), 'UTF-8');
        if (str_starts_with($code, 'ОБ-') || str_starts_with($code, 'ОБОР-')) {
            return DemandSubkind::SupplyEquipment;
        }

        return DemandSubkind::SupplyMaterial;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function isCustomerSupplied(string $name, array $attributes): bool
    {
        if (($attributes['customer_supplied'] ?? false) === true) {
            return true;
        }

        $lower = mb_strtolower($name, 'UTF-8');

        return str_contains($lower, 'поставка заказчика')
            || str_contains($lower, 'оборудование заказчика')
            || str_contains($lower, 'материалы заказчика')
            || str_contains($lower, 'передает заказчик')
            || str_contains($lower, 'передаёт заказчик')
            || str_contains($lower, 'давальческ');
    }

    private function isDemolition(string $name): bool
    {
        $lower = mb_strtolower($name, 'UTF-8');

        return preg_match('/(?:^|[\s,(])(?:демонтаж|разборк[аиеу]|снятие)\b/u', $lower) === 1;
    }

    /**
     * @param  list<DemandLine>  $lines
     * @return array<string, DemandQuantityTotal>
     */
    private function aggregateSupplyQuantities(array $lines): array
    {
        /** @var array<string, array{dimension: string, base_si_unit: string, total_si: numeric-string, codes: array<string, true>, line_keys: list<string>}> $buckets */
        $buckets = [];

        foreach ($lines as $line) {
            if (! $line->includedInSupplyTotals) {
                continue;
            }

            $qty = $line->quantity;
            $key = $qty->dimensionKey();
            if ($key === null || $qty->dimension === null || $qty->baseSiUnit === null || $qty->valueSi === null) {
                continue;
            }

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'dimension' => $qty->dimension,
                    'base_si_unit' => $qty->baseSiUnit,
                    'total_si' => '0',
                    'codes' => [],
                    'line_keys' => [],
                ];
            }

            $scale = max(
                QuantityNormalizer::DEFAULT_SCALE,
                self::decimalPlaces($buckets[$key]['total_si']),
                self::decimalPlaces($qty->valueSi),
            );
            $buckets[$key]['total_si'] = CanonicalUnit::trimTrailingZeros(
                bcadd($buckets[$key]['total_si'], $qty->valueSi, $scale),
            );
            if ($qty->canonicalUnitCode !== null) {
                $buckets[$key]['codes'][$qty->canonicalUnitCode] = true;
            }
            $buckets[$key]['line_keys'][] = $line->lineKey;
        }

        ksort($buckets);

        $totals = [];
        foreach ($buckets as $key => $bucket) {
            $codes = array_keys($bucket['codes']);
            sort($codes);

            $totals[$key] = new DemandQuantityTotal(
                dimension: $bucket['dimension'],
                baseSiUnit: $bucket['base_si_unit'],
                totalValueSi: $bucket['total_si'],
                canonicalUnitCodes: $codes,
                lineCount: count($bucket['line_keys']),
                contributingLineKeys: $bucket['line_keys'],
            );
        }

        return $totals;
    }

    private static function decimalPlaces(string $numeric): int
    {
        $dotPos = strpos($numeric, '.');

        return $dotPos === false ? 0 : strlen($numeric) - $dotPos - 1;
    }
}
