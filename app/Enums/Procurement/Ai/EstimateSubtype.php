<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Подтип сметной документации на этапе скрининга (`ScreeningResult::$estimate_subtype`).
 */
enum EstimateSubtype: string
{
    case LsrBim = 'lsr_bim';
    case LsrRim = 'lsr_rim';
    case LsrResource = 'lsr_resource';
    case Ks2 = 'ks2';
    case Ks3 = 'ks3';
    case Vor = 'vor';
    case MarketAnalysis = 'market_analysis';
    case OsSsrss = 'os_ssrss';
    case Commercial = 'commercial';
    case Other = 'other';
}
