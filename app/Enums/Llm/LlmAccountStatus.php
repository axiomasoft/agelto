<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum LlmAccountStatus: string
{
    case Active = 'active';
    case BalanceExhausted = 'balance_exhausted';
    case SpendLimitExceeded = 'spend_limit_exceeded';
    case QuotaExhausted = 'quota_exhausted';
    case AuthExpired = 'auth_expired';
    case Disabled = 'disabled';

    public function isSelectable(): bool
    {
        return $this === self::Active;
    }

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Активен',
            self::BalanceExhausted => 'Баланс исчерпан',
            self::SpendLimitExceeded => 'Лимит расходов превышен',
            self::QuotaExhausted => 'Квота исчерпана',
            self::AuthExpired => 'Ошибка авторизации',
            self::Disabled => 'Отключён',
        };
    }
}
