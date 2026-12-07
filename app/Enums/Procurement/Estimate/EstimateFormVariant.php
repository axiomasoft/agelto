<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * Вариант печатной/табличной формы сметного документа (421/пр, МДС 81-35, ОКУД, ГГЭ).
 */
enum EstimateFormVariant: string
{
    case Bim421_12Col = 'bim_421_12col';
    case Rim421_12Col = 'rim_421_12col';
    case Mds8135_11Col = 'mds_81_35_11col';
    case Resource421_10Col = 'resource_421_10col';
    case Ks2Okud0322005 = 'ks2_okud_0322005';
    case Ks3Okud0322001 = 'ks3_okud_0322001';
    case Vor301 = 'vor_3_01';
    case MarketAnalysis402 = 'market_analysis_4_02';
    case ObjectEstimate301 = 'object_estimate_3_01';
    case SummaryEstimate301 = 'summary_estimate_3_01';
    case CommercialFreeform = 'commercial_freeform';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Bim421_12Col => 'ЛСР БИМ 12-графка (Прил. 2 421/пр)',
            self::Rim421_12Col => 'ЛСР РИМ 12-графка (Прил. 3 421/пр)',
            self::Mds8135_11Col => 'ЛСР 11-графка (МДС 81-35)',
            self::Resource421_10Col => 'Ресурсная 10-графка (421/пр)',
            self::Ks2Okud0322005 => 'Акт КС-2 (ОКУД 0322005)',
            self::Ks3Okud0322001 => 'Справка КС-3 (ОКУД 0322001)',
            self::Vor301 => 'ВОР (XML/печатная форма 3.01 / П11.1)',
            self::MarketAnalysis402 => 'Конъюнктурный анализ (4.02)',
            self::ObjectEstimate301 => 'Объектная смета (3.01)',
            self::SummaryEstimate301 => 'Сводный сметный расчёт (3.01)',
            self::CommercialFreeform => 'Коммерческая смета (свободная форма)',
            self::Other => 'Иная форма',
        };
    }
}
