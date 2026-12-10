<?php

declare(strict_types=1);

namespace App\Enums\Llm;

/**
 * Нормализованные коды ошибок LLM-провайдеров для FinOps, авто-деактивации и маршрутизации.
 */
enum ProviderErrorCode: string
{
    case CreditBalanceExhausted = 'credit_balance_exhausted';
    case InsufficientQuota = 'insufficient_quota';
    case BillingHardLimitReached = 'billing_hard_limit_reached';
    case PaymentRequired = 'payment_required';
    case GeminiPrepayBalanceExhausted = 'gemini_prepay_balance_exhausted';
    case OrganizationSpendLimitExceeded = 'organization_spend_limit_exceeded';
    case ProjectSpendLimitExceeded = 'project_spend_limit_exceeded';
    case ApiKeySpendLimitExceeded = 'api_key_spend_limit_exceeded';
    case OrganizationUsageLimitExceeded = 'organization_usage_limit_exceeded';
    case RateLimitExceeded = 'rate_limit_exceeded';
    case DailyQuotaExhausted = 'daily_quota_exhausted';
    case AuthExpired = 'auth_expired';
    case InvalidApiKey = 'invalid_api_key';
    case ContextLengthExceeded = 'context_length_exceeded';
    case ServiceUnavailable = 'service_unavailable';
    case Timeout = 'timeout';

    public static function tryFromSignal(?string $signal): ?self
    {
        if ($signal === null) {
            return null;
        }

        $normalized = strtolower(trim($signal));
        if ($normalized === '') {
            return null;
        }

        return self::tryFrom($normalized);
    }

    public function kind(): ProviderErrorKind
    {
        return match ($this) {
            self::CreditBalanceExhausted,
            self::InsufficientQuota,
            self::BillingHardLimitReached,
            self::PaymentRequired,
            self::GeminiPrepayBalanceExhausted => ProviderErrorKind::BalanceExhausted,

            self::OrganizationSpendLimitExceeded,
            self::ProjectSpendLimitExceeded,
            self::ApiKeySpendLimitExceeded,
            self::OrganizationUsageLimitExceeded => ProviderErrorKind::SpendLimitExceeded,

            self::RateLimitExceeded => ProviderErrorKind::TransientRateLimit,
            self::DailyQuotaExhausted => ProviderErrorKind::DailyQuotaExhausted,
            self::AuthExpired, self::InvalidApiKey => ProviderErrorKind::AuthExpired,
            self::ContextLengthExceeded => ProviderErrorKind::ContextLengthExceeded,
            self::ServiceUnavailable => ProviderErrorKind::ServiceUnavailable,
            self::Timeout => ProviderErrorKind::Timeout,
        };
    }

    public function isBalanceExhausted(): bool
    {
        return $this->kind() === ProviderErrorKind::BalanceExhausted;
    }

    public function isSpendLimit(): bool
    {
        return $this->kind() === ProviderErrorKind::SpendLimitExceeded;
    }
}
