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
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Demand\DemandEstimateReadRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Support\Numbers\DecimalNormalizer;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use League\Flysystem\FilesystemException;
use PDOException;
use RuntimeException;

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
    public const string SOURCE_ORIGIN_SPECIFICATION = 'tech_spec_specification';

    public const string SOURCE_ORIGIN_VOR_ITEM = 'vor_item';

    public const string SOURCE_ORIGIN_VOR_RESOURCE = 'vor_resource';

    public const string SOURCE_ORIGIN_DEFECT_LIST_ITEM = 'defect_list_item';

    public const string SOURCE_ORIGIN_DEFECT_LIST_RESOURCE = 'defect_list_resource';

    public const string SOURCE_ORIGIN_KAC_OFFER = 'intel_kac_offer';

    public const string SOURCE_ORIGIN_MARKETPLACE_OFFER = 'intel_marketplace_offer';

    /**
     * Жёсткий инвариант 05.2c / S05: любая строка из секции `kac` / `marketplace_offer`
     * или сметы `EstimateType::MarketAnalysis` / `EstimateType::CommercialProposal`
     * всегда обязана иметь `DemandKind::OfferExample` и никогда не может быть `DemandKind::Supply`.
     *
     * @throws DomainException
     */
    public static function assertOfferExampleDemandKind(
        SectionRoleCode|EstimateType $source,
        DemandKind $demandKind,
    ): DemandKind {
        $isOfferSource = match (true) {
            $source instanceof SectionRoleCode => $source === SectionRoleCode::Kac || $source === SectionRoleCode::MarketplaceOffer,
            $source instanceof EstimateType => $source === EstimateType::MarketAnalysis || $source === EstimateType::CommercialProposal,
        };

        if ($isOfferSource && $demandKind !== DemandKind::OfferExample) {
            $sourceName = $source instanceof SectionRoleCode ? $source->key() : $source->value;
            throw new DomainException(sprintf(
                'DemandKind invariant violation: source "%s" must always use "%s", "%s" is forbidden.',
                $sourceName,
                DemandKind::OfferExample->value,
                $demandKind->value,
            ));
        }

        return $demandKind;
    }

    public function __construct(
        private DemandEstimateReadRepository $repository = new DemandEstimateReadRepository,
        private QuantityNormalizer $quantityNormalizer = new QuantityNormalizer,
        private EstimateDuplicateClusterBuilder $clusterBuilder = new EstimateDuplicateClusterBuilder,
        private IntelSynthesisRepository $syntheses = new IntelSynthesisRepository,
        private DocumentExtractionSchemaValidator $extractionValidator = new DocumentExtractionSchemaValidator,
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

        $intelSources = $this->loadIntelSectionSources(
            procurementId: $procurementId,
            documentScope: $documentScope,
            actor: $actor,
        );

        return $this->buildFromRecords(
            procurementId: $procurementId,
            records: $records,
            specificationSources: $intelSources['specifications'],
            offerSources: $intelSources['offers'],
        );
    }

    /**
     * @param  list<DemandEstimateRecord>  $records
     * @param  list<array{
     *     synthesis_id: string,
     *     document_id: int,
     *     document_version_id: int,
     *     document_title: ?string,
     *     document_extension: ?string,
     *     span_hash: string,
     *     section: array<string, mixed>,
     * }>  $specificationSources
     * @param  list<array{
     *     synthesis_id: string,
     *     document_id: int,
     *     document_version_id: int,
     *     document_title: ?string,
     *     document_extension: ?string,
     *     section_role: SectionRoleCode,
     *     source_channel: ?SourceChannelCode,
     *     linked_estimate_id: ?int,
     *     span_hash: string,
     *     section: array<string, mixed>,
     * }>  $offerSources
     */
    public function buildFromRecords(
        int $procurementId,
        array $records,
        array $specificationSources = [],
        array $offerSources = [],
    ): DemandLedger {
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
            $isOfferExampleRecord = self::isOfferExampleEstimate($record);

            if ($clusterStatus === DuplicateClusterStatus::Canonical && ! $isOfferExampleRecord && $record->totalAmount !== null) {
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

        foreach ($this->buildSpecificationLines($procurementId, $specificationSources) as $specLine) {
            $lines[] = $specLine;
        }

        foreach ($this->buildOfferLines($procurementId, $offerSources) as $offerLine) {
            $lines[] = $offerLine;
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
            demandKind: self::isOfferExampleEstimate($record) ? DemandKind::OfferExample : DemandKind::SummaryTotal,
            demandSubkind: self::isOfferExampleEstimate($record) ? DemandSubkind::OfferExample : DemandSubkind::SummaryTotal,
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
            && ! self::isOfferExampleEstimate($record)
            && $record->estimateLevel->isAdditiveMoneyLevel()
            && $demandKind !== DemandKind::OfferExample
            && $demandKind !== DemandKind::SummaryTotal;

        $itemOrigin = match ($record->estimateLevel) {
            EstimateLevel::Vor => self::SOURCE_ORIGIN_VOR_ITEM,
            EstimateLevel::DefectList => self::SOURCE_ORIGIN_DEFECT_LIST_ITEM,
            default => 'estimate_item',
        };
        $evidenceRefs = [...$clusterEvidence, 'item:'.$item->id];
        if ($record->estimateLevel->isVolumeOnlyDocument()) {
            foreach (['zone', 'defect_basis', 'measurement_method', 'preceding_operation'] as $attrKey) {
                $attrVal = $item->attributes[$attrKey] ?? null;
                if (is_string($attrVal) && trim($attrVal) !== '') {
                    $evidenceRefs[] = $attrKey.':'.trim($attrVal);
                }
            }
        }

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
            sourceOrigin: $itemOrigin,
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
            unitPriceCurr: $record->estimateLevel->isVolumeOnlyDocument() ? null : DecimalNormalizer::normalize($item->unitPriceCurr),
            totalPriceCurr: $record->estimateLevel->isVolumeOnlyDocument() ? null : DecimalNormalizer::normalize($item->totalPriceCurr),
            currency: $record->currency,
            bucket: $bucket,
            includedInSupplyTotals: $includedInSupply,
            includedInMoneyTotals: $includedInMoney,
            clarificationReason: $clarificationReason,
            evidenceRefs: $evidenceRefs,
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

        $resourceOrigin = match ($record->estimateLevel) {
            EstimateLevel::Vor => self::SOURCE_ORIGIN_VOR_RESOURCE,
            EstimateLevel::DefectList => self::SOURCE_ORIGIN_DEFECT_LIST_RESOURCE,
            default => 'estimate_resource',
        };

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
            sourceOrigin: $resourceOrigin,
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
            unitPriceCurr: $record->estimateLevel->isVolumeOnlyDocument() ? null : DecimalNormalizer::normalize($resource->priceCurr),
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
        if (self::isOfferExampleEstimate($record)) {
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

        // S05 для ВОР и дефектной ведомости: если сторона поставки не установлена явно,
        // строка остаётся запросом по работам (отрицательный знак сам по себе не доказывает демонтаж!).
        if ($record->estimateLevel->isVolumeOnlyDocument()) {
            $explicitContractorSupply = ($item->attributes['supply_actor'] ?? null) === 'contractor'
                && ($item->attributes['confirmed_supply'] ?? false) === true;

            if ($explicitContractorSupply) {
                return [DemandKind::Supply, $this->standaloneSupplySubkind($item)];
            }

            if ($this->itemHasSupplyResources($item)) {
                return [DemandKind::WorkWithMaterials, DemandSubkind::WorkSection];
            }

            return [DemandKind::WorkOnly, DemandSubkind::WorkSection];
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
        if (self::isOfferExampleEstimate($record)) {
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
            && ! self::isOfferExampleEstimate($record)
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
        if (self::isOfferExampleEstimate($record)) {
            return false;
        }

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

    public static function isOfferExampleEstimate(DemandEstimateRecord $record): bool
    {
        if ($record->estimateLevel->isOfferExample()) {
            return true;
        }

        $candidates = [
            $record->passport['type'] ?? null,
            $record->passport['estimate_type'] ?? null,
            $record->passport['form_variant'] ?? null,
            $record->analysisProvenance['estimate_subtype'] ?? null,
            $record->screeningResult['estimate_subtype'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $normalized = strtolower(trim($candidate));
            if (in_array($normalized, [
                EstimateType::MarketAnalysis->value,
                EstimateType::CommercialProposal->value,
                EstimateFormVariant::MarketAnalysis402->value,
                EstimateFormVariant::CommercialFreeform->value,
                EstimateSubtype::MarketAnalysis->value,
                EstimateSubtype::Commercial->value,
                'offer_example',
                'kac',
                'marketplace_offer',
            ], true)) {
                return true;
            }
        }

        return false;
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

        return preg_match('/(?:^|[\s,(])(?:демонтаж\p{L}*|демонтир\p{L}*|разборк[аиеу]|разобрать|сняти[еяю]|снять|слом\p{L}*|срезк[аиеу])\b/u', $lower) === 1;
    }

    /**
     * Загружает активные секции `specification` (`section_role_id = 2`), `kac` (`section_role_id = 6`)
     * и `marketplace_offer` (`section_role_id = 7`) из `agelto_intel` по видимым документам закупки
     * с соблюдением прав AzGuard и маскировки заголовков.
     *
     * @param  Builder<Document>|null  $documentScope
     * @return array{
     *     specifications: list<array{
     *         synthesis_id: string,
     *         document_id: int,
     *         document_version_id: int,
     *         document_title: ?string,
     *         document_extension: ?string,
     *         span_hash: string,
     *         section: array<string, mixed>,
     *     }>,
     *     offers: list<array{
     *         synthesis_id: string,
     *         document_id: int,
     *         document_version_id: int,
     *         document_title: ?string,
     *         document_extension: ?string,
     *         section_role: SectionRoleCode,
     *         source_channel: ?SourceChannelCode,
     *         linked_estimate_id: ?int,
     *         span_hash: string,
     *         section: array<string, mixed>,
     *     }>,
     * }
     */
    private function loadIntelSectionSources(
        int $procurementId,
        ?Builder $documentScope,
        ?User $actor,
    ): array {
        if ($procurementId < 1) {
            return ['specifications' => [], 'offers' => []];
        }

        if ($documentScope !== null) {
            $query = (clone $documentScope)
                ->procurementCatalog()
                ->whereNull('removed_at')
                ->where('procurement_id', $procurementId)
                ->whereNotNull('current_version_id');
            $canViewTitles = true;
        } else {
            if (! DocumentResource::canViewAny()) {
                return ['specifications' => [], 'offers' => []];
            }
            $user = $actor ?? Auth::user();
            $canViewTitles = $user instanceof User && $user->hasPermission(DocumentPermission::View);
            $query = DocumentResource::ownerVisibilityQuery()
                ->whereNull('removed_at')
                ->where('procurement_id', $procurementId)
                ->whereNotNull('current_version_id');
        }

        $documents = $query
            ->whereNotExists(static function (QueryBuilder $sub) use ($procurementId): void {
                $sub->select('pd.document_id')
                    ->from('prc_procurement_documents as pd')
                    ->where('pd.procurement_id', $procurementId)
                    ->whereColumn('pd.document_id', 'prc_documents.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->orderBy('id')
            ->get(['id', 'title', 'extension', 'current_version_id']);

        if ($documents->isEmpty()) {
            return ['specifications' => [], 'offers' => []];
        }

        $specifications = [];
        $offers = [];
        foreach ($documents as $document) {
            $versionId = $document->getAttribute('current_version_id');
            if (! is_int($versionId) && ! (is_string($versionId) && ctype_digit($versionId))) {
                continue;
            }
            $docVersionId = (int) $versionId;
            if ($docVersionId < 1) {
                continue;
            }

            try {
                $active = $this->syntheses->findActiveForVersion(
                    documentVersionId: $docVersionId,
                    includePayload: true,
                );
            } catch (QueryException|PDOException|PayloadIntegrityException|FilesystemException|RuntimeException) {
                continue;
            }

            if ($active === null || ! $active['pii_state']->isPublishable()) {
                continue;
            }

            $payload = $active['payload'];
            if (! is_array($payload) || ! is_array($payload['sections'] ?? null)) {
                continue;
            }

            $rawDocId = $document->getKey();
            if (! is_int($rawDocId) && ! (is_string($rawDocId) && ctype_digit($rawDocId))) {
                continue;
            }
            $docId = (int) $rawDocId;
            $docTitle = $canViewTitles ? (string) $document->title : null;
            $docExtension = is_string($document->extension) ? $document->extension : null;

            $linkedEstimateId = null;
            foreach ($active['sections'] as $sectionRow) {
                if ($sectionRow['role'] === SectionRoleCode::EstimateRef && is_int($sectionRow['estimate_id']) && $sectionRow['estimate_id'] > 0) {
                    $linkedEstimateId = $sectionRow['estimate_id'];
                    break;
                }
            }

            foreach ($active['sections'] as $sectionRow) {
                if ($sectionRow['status'] !== SectionStatusCode::Accepted && $sectionRow['status'] !== SectionStatusCode::Partial) {
                    continue;
                }

                if ($sectionRow['role'] === SectionRoleCode::Specification) {
                    $matchedPayloadSection = $this->matchPayloadSection(
                        payloadSections: $payload['sections'],
                        expectedRole: SectionRoleCode::Specification,
                        expectedSpanHash: $sectionRow['span_hash'],
                    );
                    if ($matchedPayloadSection === null) {
                        continue;
                    }

                    $specifications[] = [
                        'synthesis_id' => $active['synthesis_id']->value,
                        'document_id' => $docId,
                        'document_version_id' => $docVersionId,
                        'document_title' => $docTitle,
                        'document_extension' => $docExtension,
                        'span_hash' => $sectionRow['span_hash'],
                        'section' => $matchedPayloadSection,
                    ];

                    continue;
                }

                if ($sectionRow['role'] === SectionRoleCode::Kac || $sectionRow['role'] === SectionRoleCode::MarketplaceOffer) {
                    $matchedPayloadSection = $this->matchPayloadSection(
                        payloadSections: $payload['sections'],
                        expectedRole: $sectionRow['role'],
                        expectedSpanHash: $sectionRow['span_hash'],
                    );
                    if ($matchedPayloadSection === null) {
                        continue;
                    }

                    $offers[] = [
                        'synthesis_id' => $active['synthesis_id']->value,
                        'document_id' => $docId,
                        'document_version_id' => $docVersionId,
                        'document_title' => $docTitle,
                        'document_extension' => $docExtension,
                        'section_role' => $sectionRow['role'],
                        'source_channel' => $sectionRow['source_channel'],
                        'linked_estimate_id' => $linkedEstimateId,
                        'span_hash' => $sectionRow['span_hash'],
                        'section' => $matchedPayloadSection,
                    ];
                }
            }
        }

        return [
            'specifications' => $specifications,
            'offers' => $offers,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $payloadSections
     * @return array<string, mixed>|null
     */
    private function matchPayloadSection(
        array $payloadSections,
        SectionRoleCode $expectedRole,
        string $expectedSpanHash,
    ): ?array {
        foreach ($payloadSections as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            if (($candidate['role'] ?? null) !== $expectedRole->key()) {
                continue;
            }
            $candidateSpanHash = is_string($candidate['span_hash'] ?? null) ? strtolower(trim($candidate['span_hash'])) : null;
            if ($candidateSpanHash !== null && ! hash_equals($expectedSpanHash, $candidateSpanHash)) {
                continue;
            }

            /** @var array<string, mixed> $typed */
            $typed = [];
            foreach ($candidate as $k => $v) {
                $typed[(string) $k] = $v;
            }

            return $typed;
        }

        return null;
    }

    /**
     * Преобразует валидированные секции `specification` (`section_role_id = 2`) в отдельные строки
     * `DemandLine` без смешивания с денежными итогами ЛСР.
     *
     * @param  list<array{
     *     synthesis_id: string,
     *     document_id: int,
     *     document_version_id: int,
     *     document_title: ?string,
     *     document_extension: ?string,
     *     span_hash: string,
     *     section: array<string, mixed>,
     * }>  $specificationSources
     * @return list<DemandLine>
     */
    private function buildSpecificationLines(int $procurementId, array $specificationSources): array
    {
        if ($specificationSources === []) {
            return [];
        }

        usort($specificationSources, static fn (array $a, array $b): int => ($a['document_version_id'] <=> $b['document_version_id'])
            ?: strcmp($a['span_hash'], $b['span_hash'])
            ?: strcmp($a['synthesis_id'], $b['synthesis_id']));

        /** @var array<string, DemandLine> $linesByKey */
        $linesByKey = [];

        foreach ($specificationSources as $source) {
            $section = $source['section'];
            if (! $this->extractionValidator->validateSpecificationSection($section)->valid) {
                continue;
            }

            $payload = is_array($section['payload'] ?? null) ? $section['payload'] : [];
            $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            $spanHashPrefix = substr($source['span_hash'], 0, 12);
            $sourceFormat = EstimateSourceFormat::resolve($source['document_extension']);
            $clusterKey = sprintf('specification:%d:%s', $source['document_version_id'], $spanHashPrefix);

            $rowOrdinal = 0;
            foreach ($items as $rawItem) {
                if (! is_array($rawItem)) {
                    continue;
                }
                $rowOrdinal++;

                $itemId = is_string($rawItem['id'] ?? null) ? $rawItem['id'] : (string) $rowOrdinal;
                $lineKey = sprintf('spec:%s:%s:%s', $source['synthesis_id'], $spanHashPrefix, $itemId);
                if (isset($linesByKey[$lineKey])) {
                    continue;
                }

                $name = is_string($rawItem['name'] ?? null) ? $rawItem['name'] : $itemId;
                $quantityRaw = is_string($rawItem['quantity'] ?? null) ? $rawItem['quantity'] : null;
                $unitRaw = is_string($rawItem['unit_raw'] ?? null) ? $rawItem['unit_raw'] : null;
                $role = is_string($rawItem['role'] ?? null) ? $rawItem['role'] : 'uncertain';
                $actor = is_string($rawItem['actor'] ?? null) ? $rawItem['actor'] : 'unknown';

                $quantity = $this->quantityNormalizer->normalize(
                    quantity: $quantityRaw,
                    unitRaw: $unitRaw,
                );

                [$demandKind, $demandSubkind] = $this->classifySpecificationItem($name, $role, $actor);

                $clarificationReason = null;
                if (! $quantity->isSummable) {
                    $bucket = DemandSheetBucket::NeedsClarification;
                    $clarificationReason = $quantity->exclusionReason ?? 'unrecognized_unit';
                } elseif ($role === 'uncertain') {
                    $bucket = DemandSheetBucket::NeedsClarification;
                    $clarificationReason = 'uncertain_specification_role';
                } elseif ($demandKind === DemandKind::Supply && $role === 'required' && $actor === 'contractor') {
                    $bucket = DemandSheetBucket::Confirmed;
                } else {
                    $bucket = DemandSheetBucket::NormativeResources;
                }

                $headingPath = is_array($rawItem['heading_path'] ?? null)
                    ? array_values(array_filter($rawItem['heading_path'], static fn (mixed $h): bool => is_string($h) && trim($h) !== ''))
                    : [];
                $sectionTitle = $headingPath !== [] ? implode(' / ', $headingPath) : 'Спецификация';
                $nodeRef = is_string($rawItem['node_ref'] ?? null) ? $rawItem['node_ref'] : null;
                $brand = is_string($rawItem['brand_as_written'] ?? null) ? $rawItem['brand_as_written'] : null;
                $rowRef = is_string($rawItem['row_ref'] ?? null) ? $rawItem['row_ref'] : $itemId;

                $evidenceRefs = [
                    'synthesis:'.$source['synthesis_id'],
                    'section:specification:'.$spanHashPrefix,
                ];
                $rawEvidence = is_array($rawItem['evidence'] ?? null) ? $rawItem['evidence'] : [];
                foreach ($rawEvidence as $ev) {
                    if (is_array($ev) && is_string($ev['fragment_id'] ?? null)) {
                        $evidenceRefs[] = 'fragment:'.$ev['fragment_id'];
                    }
                }
                if (is_string($rawItem['parent_item_ref'] ?? null)) {
                    $evidenceRefs[] = 'parent_item:'.$rawItem['parent_item_ref'];
                }
                if (($rawItem['alternatives_allowed'] ?? null) === true) {
                    $evidenceRefs[] = 'alternatives_allowed:true';
                } elseif (($rawItem['alternatives_allowed'] ?? null) === false) {
                    $evidenceRefs[] = 'alternatives_allowed:false';
                }

                $linesByKey[$lineKey] = new DemandLine(
                    lineKey: $lineKey,
                    procurementId: $procurementId,
                    estimateId: 0,
                    documentId: $source['document_id'],
                    documentVersionId: $source['document_version_id'],
                    documentTitle: $source['document_title'],
                    estimateNumber: null,
                    estimateLevel: EstimateLevel::Unknown,
                    sourceFormat: $sourceFormat,
                    clusterKey: $clusterKey,
                    clusterStatus: DuplicateClusterStatus::Canonical,
                    canonicalEstimateId: null,
                    sourceOrigin: self::SOURCE_ORIGIN_SPECIFICATION,
                    itemId: null,
                    resourceId: null,
                    rowIndex: $rowOrdinal,
                    sourcePositionNumber: $rowRef,
                    sectionTitle: $sectionTitle,
                    workTypeTitle: $nodeRef,
                    code: $brand,
                    name: $name,
                    demandKind: $demandKind,
                    demandSubkind: $demandSubkind,
                    quantity: $quantity,
                    unitPriceCurr: null,
                    totalPriceCurr: null,
                    currency: DemandEstimateReadRepository::UNKNOWN_CURRENCY,
                    bucket: $bucket,
                    includedInSupplyTotals: false,
                    includedInMoneyTotals: false,
                    clarificationReason: $clarificationReason,
                    evidenceRefs: array_values(array_unique($evidenceRefs)),
                );
            }
        }

        return array_values($linesByKey);
    }

    /**
     * @return array{0: DemandKind, 1: DemandSubkind}
     */
    private function classifySpecificationItem(string $name, string $role, string $actor): array
    {
        if ($role === 'offer' || $role === 'example') {
            return [DemandKind::OfferExample, DemandSubkind::OfferExample];
        }

        if ($actor === 'customer' || $this->isCustomerSupplied($name, [])) {
            return [DemandKind::WorkOnly, DemandSubkind::CustomerSupplied];
        }

        if ($role === 'required') {
            $lower = mb_strtolower($name, 'UTF-8');
            $isMaterial = preg_match('/(?:кабел|труб|провод|цемент|раствор|краск|изоляц|лист|профил|крепеж|болт)/u', $lower) === 1;

            return [
                DemandKind::Supply,
                $isMaterial ? DemandSubkind::SupplyMaterial : DemandSubkind::SupplyEquipment,
            ];
        }

        return [DemandKind::WorkOnly, DemandSubkind::Service];
    }

    /**
     * Преобразует валидированные секции `kac` (`section_role_id = 6`) и `marketplace_offer` (`section_role_id = 7`)
     * в строки `DemandLine` со строгим инвариантом `DemandKind::OfferExample` (НИКОГДА `supply` и НИКОГДА в итогах ЛСР).
     *
     * @param  list<array{
     *     synthesis_id: string,
     *     document_id: int,
     *     document_version_id: int,
     *     document_title: ?string,
     *     document_extension: ?string,
     *     section_role: SectionRoleCode,
     *     source_channel: ?SourceChannelCode,
     *     linked_estimate_id: ?int,
     *     span_hash: string,
     *     section: array<string, mixed>,
     * }>  $offerSources
     * @return list<DemandLine>
     */
    private function buildOfferLines(int $procurementId, array $offerSources): array
    {
        if ($offerSources === []) {
            return [];
        }

        usort($offerSources, static fn (array $a, array $b): int => ($a['document_version_id'] <=> $b['document_version_id'])
            ?: ($a['section_role']->value <=> $b['section_role']->value)
            ?: (($a['source_channel'] !== null ? $a['source_channel']->value : 0) <=> ($b['source_channel'] !== null ? $b['source_channel']->value : 0))
            ?: strcmp($a['span_hash'], $b['span_hash'])
            ?: strcmp($a['synthesis_id'], $b['synthesis_id']));

        /** @var array<string, DemandLine> $linesByKey */
        $linesByKey = [];

        foreach ($offerSources as $source) {
            $sectionRole = $source['section_role'];
            if ($sectionRole !== SectionRoleCode::Kac && $sectionRole !== SectionRoleCode::MarketplaceOffer) {
                continue;
            }

            $section = $source['section'];
            if (! $this->extractionValidator->validateOfferSection($section)->valid) {
                continue;
            }

            $payload = is_array($section['payload'] ?? null) ? $section['payload'] : [];
            $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            if ($items === []) {
                continue;
            }

            $channel = $source['source_channel'];
            if ($channel === null && is_string($section['source_channel'] ?? null)) {
                try {
                    $channel = SourceChannelCode::fromKey($section['source_channel']);
                } catch (\InvalidArgumentException) {
                    $channel = null;
                }
            }

            $spanHashPrefix = substr($source['span_hash'], 0, 12);
            $sourceFormat = EstimateSourceFormat::resolve($source['document_extension']);
            $clusterKey = sprintf('%s:%d:%s', $sectionRole->key(), $source['document_version_id'], $spanHashPrefix);
            $sourceOrigin = $sectionRole === SectionRoleCode::MarketplaceOffer
                ? self::SOURCE_ORIGIN_MARKETPLACE_OFFER
                : self::SOURCE_ORIGIN_KAC_OFFER;
            $sectionTitle = $channel !== null
                ? sprintf('%s (%s)', $sectionRole->label(), $channel->label())
                : $sectionRole->label();

            $rowOrdinal = 0;
            foreach ($items as $rawItem) {
                if (! is_array($rawItem)) {
                    continue;
                }
                $rowOrdinal++;

                $itemRole = is_string($rawItem['role'] ?? null) ? strtolower(trim($rawItem['role'])) : '';
                if ($itemRole !== 'offer' && $itemRole !== 'example') {
                    continue;
                }

                if (isset($rawItem['demand_kind']) && is_string($rawItem['demand_kind'])) {
                    $requestedKind = DemandKind::tryFrom(strtolower(trim($rawItem['demand_kind'])));
                    if ($requestedKind === null || $requestedKind !== DemandKind::OfferExample) {
                        continue;
                    }
                }

                $demandKind = self::assertOfferExampleDemandKind($sectionRole, DemandKind::OfferExample);

                $itemId = is_string($rawItem['id'] ?? null) ? $rawItem['id'] : (string) $rowOrdinal;
                $lineKey = sprintf('offer:%s:%s:%s:%s', $sectionRole->key(), $source['synthesis_id'], $spanHashPrefix, $itemId);
                if (isset($linesByKey[$lineKey])) {
                    continue;
                }

                $name = is_string($rawItem['name'] ?? null) && trim($rawItem['name']) !== ''
                    ? trim($rawItem['name'])
                    : $itemId;
                $quantityRaw = is_string($rawItem['quantity'] ?? null) ? $rawItem['quantity'] : null;
                $unitRaw = is_string($rawItem['unit_raw'] ?? null) ? $rawItem['unit_raw'] : null;
                $priceRaw = is_string($rawItem['price'] ?? null) ? DecimalNormalizer::normalize($rawItem['price']) : null;
                $currencyRaw = is_string($rawItem['currency'] ?? null) && trim($rawItem['currency']) !== ''
                    ? strtoupper(trim($rawItem['currency']))
                    : DemandEstimateReadRepository::UNKNOWN_CURRENCY;

                $quantity = $this->quantityNormalizer->normalize(
                    quantity: $quantityRaw,
                    unitRaw: $unitRaw,
                );

                $article = is_string($rawItem['article'] ?? null) && trim($rawItem['article']) !== ''
                    ? trim($rawItem['article'])
                    : null;
                $brand = is_string($rawItem['brand_as_written'] ?? null) && trim($rawItem['brand_as_written']) !== ''
                    ? trim($rawItem['brand_as_written'])
                    : null;

                $evidenceRefs = [
                    'synthesis:'.$source['synthesis_id'],
                    'section:'.$sectionRole->key().':'.$spanHashPrefix,
                    'offer_role:'.$itemRole,
                ];
                if ($channel !== null) {
                    $evidenceRefs[] = 'source_channel:'.$channel->key();
                }
                if ($source['linked_estimate_id'] !== null && $source['linked_estimate_id'] > 0) {
                    $evidenceRefs[] = 'estimate_ref:'.$source['linked_estimate_id'];
                }
                if ($article !== null) {
                    $evidenceRefs[] = 'article:'.$article;
                }
                if (is_string($rawItem['packaging'] ?? null) && trim($rawItem['packaging']) !== '') {
                    $evidenceRefs[] = 'packaging:'.trim($rawItem['packaging']);
                }
                $rawEvidence = is_array($rawItem['evidence'] ?? null) ? $rawItem['evidence'] : [];
                foreach ($rawEvidence as $ev) {
                    if (is_array($ev) && is_string($ev['fragment_id'] ?? null)) {
                        $evidenceRefs[] = 'fragment:'.$ev['fragment_id'];
                    }
                }

                $linesByKey[$lineKey] = new DemandLine(
                    lineKey: $lineKey,
                    procurementId: $procurementId,
                    estimateId: 0,
                    documentId: $source['document_id'],
                    documentVersionId: $source['document_version_id'],
                    documentTitle: $source['document_title'],
                    estimateNumber: null,
                    estimateLevel: EstimateLevel::OfferExample,
                    sourceFormat: $sourceFormat,
                    clusterKey: $clusterKey,
                    clusterStatus: DuplicateClusterStatus::Canonical,
                    canonicalEstimateId: null,
                    sourceOrigin: $sourceOrigin,
                    itemId: null,
                    resourceId: null,
                    rowIndex: $rowOrdinal,
                    sourcePositionNumber: $itemId,
                    sectionTitle: $sectionTitle,
                    workTypeTitle: $channel?->key(),
                    code: $article ?? $brand,
                    name: $name,
                    demandKind: $demandKind,
                    demandSubkind: DemandSubkind::OfferExample,
                    quantity: $quantity,
                    unitPriceCurr: $priceRaw,
                    totalPriceCurr: null,
                    currency: $currencyRaw,
                    bucket: DemandSheetBucket::NormativeResources,
                    includedInSupplyTotals: false,
                    includedInMoneyTotals: false,
                    clarificationReason: null,
                    evidenceRefs: array_values(array_unique($evidenceRefs)),
                );
            }
        }

        return array_values($linesByKey);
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
            if (
                ! $line->includedInSupplyTotals
                || $line->demandKind !== DemandKind::Supply
                || $line->estimateLevel->isOfferExample()
                || $line->sourceOrigin === self::SOURCE_ORIGIN_KAC_OFFER
                || $line->sourceOrigin === self::SOURCE_ORIGIN_MARKETPLACE_OFFER
            ) {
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
