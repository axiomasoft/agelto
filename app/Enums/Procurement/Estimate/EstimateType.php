<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Тип сметного документа (поле type в EstimatePassport).
 */
enum EstimateType: string
{
    case LocalEstimate = 'local_estimate';
    case Act = 'act';
    case SummaryCertificate = 'ks3';
    case BillOfQuantities = 'vor';
    case MarketAnalysis = 'market_analysis';
    case ResourceCalculation = 'resource_calculation';
    case DefectList = 'defect_list';
    case ObjectEstimate = 'object_estimate';
    case SummaryEstimate = 'summary_estimate';
    case CommercialProposal = 'commercial';

    public function label(): string
    {
        return match ($this) {
            self::LocalEstimate => 'Локальный сметный расчёт (ЛСР)',
            self::Act => 'Акт выполненных работ (КС-2)',
            self::SummaryCertificate => 'Справка о стоимости (КС-3)',
            self::BillOfQuantities => 'Ведомость объёмов работ (ВОР)',
            self::MarketAnalysis => 'Конъюнктурный анализ (КА)',
            self::ResourceCalculation => 'Ресурсная ведомость',
            self::DefectList => 'Дефектная ведомость',
            self::ObjectEstimate => 'Объектная смета (ОС)',
            self::SummaryEstimate => 'Сводный сметный расчёт (ССР)',
            self::CommercialProposal => 'Коммерческое предложение (КП)',
        };
    }

    public function hasCostTotals(): bool
    {
        return match ($this) {
            self::BillOfQuantities, self::DefectList => false,
            default => true,
        };
    }
}
