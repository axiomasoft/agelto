<?php

declare(strict_types=1);

namespace App\Services\Storage;

/**
 * Вердикт pre-DROP хука партиционирования: разрешить снятие (DETACH CONCURRENTLY + DROP)
 * либо заблокировать его с явной причиной.
 */
final readonly class PreDropVerdict
{
    public const string ALLOW = 'allow';

    public const string BLOCK = 'block';

    private function __construct(
        public string $decision,
        public ?string $reason = null,
    ) {}

    public static function allow(?string $reason = null): self
    {
        return new self(decision: self::ALLOW, reason: $reason);
    }

    public static function block(string $reason = 'blocked_by_pre_drop_hook'): self
    {
        return new self(decision: self::BLOCK, reason: $reason);
    }

    public function isAllowed(): bool
    {
        return $this->decision === self::ALLOW;
    }

    public function isBlocked(): bool
    {
        return $this->decision === self::BLOCK;
    }
}
