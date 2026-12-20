<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;

/**
 * Уровень сметного документа, выводимый из реальных JSONB-колонок
 * (`passport->>'type'`, `passport->>'form_variant'`, `screening_result->>'estimate_subtype'`,
 * `analysis_provenance->>'estimate_subtype'`) без несуществующей колонки `estimate_level`.
 */
enum EstimateLevel: string
{
    case Summary = 'summary';
    case Object = 'object';
    case Local = 'local';
    case Vor = 'vor';
    case DefectList = 'defect_list';
    case SummaryCertificate = 'ks3';
    case Act = 'act';
    case OfferExample = 'offer_example';
    case Unknown = 'unknown';

    /**
     * Выводит уровень сметы из реальных атрибутов `prc_estimates` и `prc_analysis_runs`.
     */
    public static function resolve(
        ?string $passportType,
        ?string $formVariant,
        ?string $screeningSubtype,
        ?string $provenanceSubtype,
        bool $nonAdditiveWithEstimates = false,
    ): self {
        if ($nonAdditiveWithEstimates) {
            return self::SummaryCertificate;
        }

        $fromPassportType = self::fromEstimateType($passportType);
        if ($fromPassportType !== null) {
            return $fromPassportType;
        }

        $fromFormVariant = self::fromFormVariant($formVariant);
        if ($fromFormVariant !== null) {
            return $fromFormVariant;
        }

        $fromProvenance = self::fromEstimateSubtype($provenanceSubtype);
        if ($fromProvenance !== null) {
            return $fromProvenance;
        }

        $fromScreening = self::fromEstimateSubtype($screeningSubtype);
        if ($fromScreening !== null) {
            return $fromScreening;
        }

        return self::Unknown;
    }

    /**
     * Только ЛСР (`local`) участвует в аддитивном денежном итоге смет закупки.
     */
    public function isAdditiveMoneyLevel(): bool
    {
        return $this === self::Local;
    }

    /**
     * Сводные и накопительные уровни (ССР, ОС, КС-3) никогда не складываются с ЛСР.
     */
    public function isSummaryRollup(): bool
    {
        return match ($this) {
            self::Summary, self::Object, self::SummaryCertificate => true,
            default => false,
        };
    }

    /**
     * ВОР и дефектная ведомость не складываются с денежным итогом ЛСР.
     */
    public function isVolumeOnlyDocument(): bool
    {
        return match ($this) {
            self::Vor, self::DefectList => true,
            default => false,
        };
    }

    public function isOfferExample(): bool
    {
        return $this === self::OfferExample;
    }

    public function label(): string
    {
        return match ($this) {
            self::Summary => 'Сводный сметный расчёт (ССР)',
            self::Object => 'Объектная смета (ОС)',
            self::Local => 'Локальный сметный расчёт (ЛСР)',
            self::Vor => 'Ведомость объёмов работ (ВОР)',
            self::DefectList => 'Дефектная ведомость',
            self::SummaryCertificate => 'Справка КС-3 (накопительная)',
            self::Act => 'Акт выполненных работ (КС-2)',
            self::OfferExample => 'КАЦ / коммерческое предложение',
            self::Unknown => 'Неустановленный уровень',
        };
    }

    private static function fromEstimateType(?string $raw): ?self
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $normalized = strtolower(trim($raw));

        return match ($normalized) {
            EstimateType::SummaryEstimate->value, 'summary', 'ssr', 'ssrss' => self::Summary,
            EstimateType::ObjectEstimate->value, 'object', 'os' => self::Object,
            EstimateType::LocalEstimate->value, EstimateType::ResourceCalculation->value, 'local', 'lsr' => self::Local,
            EstimateType::BillOfQuantities->value, 'bill_of_quantities' => self::Vor,
            EstimateType::DefectList->value => self::DefectList,
            EstimateType::SummaryCertificate->value => self::SummaryCertificate,
            EstimateType::Act->value, 'ks2' => self::Act,
            EstimateType::MarketAnalysis->value, EstimateType::CommercialProposal->value, 'offer_example', 'kac' => self::OfferExample,
            default => null,
        };
    }

    private static function fromFormVariant(?string $raw): ?self
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return match (strtolower(trim($raw))) {
            EstimateFormVariant::SummaryEstimate301->value => self::Summary,
            EstimateFormVariant::ObjectEstimate301->value => self::Object,
            EstimateFormVariant::Bim421_12Col->value,
            EstimateFormVariant::Rim421_12Col->value,
            EstimateFormVariant::Mds8135_11Col->value,
            EstimateFormVariant::Resource421_10Col->value => self::Local,
            EstimateFormVariant::Vor301->value => self::Vor,
            EstimateFormVariant::Ks3Okud0322001->value => self::SummaryCertificate,
            EstimateFormVariant::Ks2Okud0322005->value => self::Act,
            EstimateFormVariant::MarketAnalysis402->value,
            EstimateFormVariant::CommercialFreeform->value => self::OfferExample,
            default => null,
        };
    }

    private static function fromEstimateSubtype(?string $raw): ?self
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return match (strtolower(trim($raw))) {
            EstimateSubtype::OsSsrss->value => self::Summary,
            EstimateSubtype::LsrBim->value,
            EstimateSubtype::LsrRim->value,
            EstimateSubtype::LsrResource->value => self::Local,
            EstimateSubtype::Vor->value => self::Vor,
            EstimateSubtype::Ks3->value => self::SummaryCertificate,
            EstimateSubtype::Ks2->value => self::Act,
            EstimateSubtype::MarketAnalysis->value,
            EstimateSubtype::Commercial->value => self::OfferExample,
            default => null,
        };
    }
}
