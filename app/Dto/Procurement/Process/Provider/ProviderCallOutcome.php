<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Provider;

use ControLlm\Domain\Enums\ReceiptOutcome;

/** not_sent belongs to the physical call, never to the receipt. */
final readonly class ProviderCallOutcome
{
    public const string NOT_SENT = 'not_sent';

    private function __construct(public string $value) {}

    public static function parse(?string $value): ?self
    {
        return $value !== null && ($value === self::NOT_SENT || ReceiptOutcome::tryFrom($value) !== null)
            ? new self($value) : null;
    }

    public function nonBillableReceipt(): bool
    {
        return $this->value === ReceiptOutcome::NonbillableRetry->value
            || $this->value === ReceiptOutcome::NonbillableCacheMiss->value;
    }

    public function notSentOrNonBillable(): bool
    {
        return $this->value === self::NOT_SENT || $this->nonBillableReceipt();
    }

    public function permitsAsyncRetry(): bool
    {
        return $this->value === self::NOT_SENT || $this->value === ReceiptOutcome::NonbillableRetry->value;
    }
}
