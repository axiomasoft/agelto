<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum AgentHubErrorCode: string
{
    case PoolBusy = 'pool_busy';
    case ConcurrentJobLimit = 'concurrent_job_limit';
    case RouteUnavailable = 'route_unavailable';
    case NoEligibleRoute = 'no_eligible_route';
    case NodeUnavailable = 'node_unavailable';
    case RateLimit = 'rate_limit';
    case RateLimitExceeded = 'rate_limit_exceeded';
    case TooManyRequests = 'too_many_requests';
    case QuotaExhausted = 'quota_exhausted';
    case ProviderError = 'provider_error';
    case ServiceUnavailable = 'service_unavailable';
    case Timeout = 'timeout';
    case GatewayTimeout = 'gateway_timeout';
    case PrintTimeout = 'print_timeout';
    case UpstreamError = 'upstream_error';
    case UpstreamUnavailable = 'upstream_unavailable';
    case IngestInvalidInput = 'ingest_invalid_input';
    case ValidationFailed = 'validation_failed';
    case InvalidRequest = 'invalid_request';
    case UnsupportedParameter = 'unsupported_parameter';
    case QuotaBudgetExceeded = 'quota_budget_exceeded';
    case AuthRequired = 'auth_required';
    case InvalidToken = 'invalid_token';
    case Unauthorized = 'unauthorized';
    case InvalidApiKey = 'invalid_api_key';
    case ContextLengthExceeded = 'context_length_exceeded';
    case BillingHardLimitReached = 'billing_hard_limit_reached';
    case PaymentRequired = 'payment_required';
    case CreditBalanceExhausted = 'credit_balance_exhausted';
    case InsufficientQuota = 'insufficient_quota';
    case PolicyDenied = 'policy_denied';
}
