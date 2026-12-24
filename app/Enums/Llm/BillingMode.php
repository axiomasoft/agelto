<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum BillingMode: string
{
    case SubscriptionQuota = 'subscription_quota';
    case MeteredApi = 'metered_api';
}
