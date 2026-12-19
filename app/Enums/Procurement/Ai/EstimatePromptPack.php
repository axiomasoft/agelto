<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum EstimatePromptPack: string
{
    case LsrRim = 'lsr_rim';
    case LsrBim = 'lsr_bim';
    case Ks2Ks3 = 'ks2_ks3';
    case VorP11 = 'vor_p11';
    case OsSsrss = 'os_ssrss';
    case KacComm = 'kac_comm';
}
