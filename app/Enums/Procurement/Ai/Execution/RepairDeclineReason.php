<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum RepairDeclineReason: string
{
    case ReaskExhausted = 'reask_exhausted';
    case BudgetCapExceeded = 'budget_cap_exceeded';
    case BudgetPricingUnavailable = 'budget_pricing_unavailable';
    case ProviderBudget = 'provider_budget';
    case MaxCostPerDocumentExceeded = 'max_cost_per_document_exceeded';
}
