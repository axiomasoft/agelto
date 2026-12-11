<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

/**
 * 5-class deterministic discrepancy triage (ReaskPolicy v2):
 * filters out rounding drift, systematic column shifts, and digital author errors at $0 before LLM repair.
 */
enum DiscrepancyTriageClass: string
{
    case RoundingDrift = 'rounding_drift';
    case SystematicColSwap = 'systematic_col_swap';
    case SignOrReturnable = 'sign_or_returnable';
    case ProbableAuthorError = 'probable_author_error';
    case LikelyExtractionError = 'likely_extraction_error';

    public function requiresLlmRepair(): bool
    {
        return $this === self::LikelyExtractionError;
    }
}
