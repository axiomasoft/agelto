<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Contract;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use InvalidArgumentException;

/**
 * Результат детерминированной очистки ПДн через PiiRedactor (152-ФЗ, S02, S03, S11).
 *
 * Инвариант: `piiState` всегда `PiiState::Clean` или `PiiState::Redacted` (никогда `Unchecked`).
 */
final readonly class RedactionResult
{
    /**
     * @param  array<mixed>  $payload
     * @param  array<string, int>  $redactedCounts
     */
    public function __construct(
        public array $payload,
        public PiiState $piiState,
        public int $redactorVersion,
        public ?string $text = null,
        public array $redactedCounts = [],
    ) {
        if ($this->piiState === PiiState::Unchecked) {
            throw new InvalidArgumentException('RedactionResult не может иметь статус PiiState::Unchecked.');
        }

        if ($this->redactorVersion <= 0) {
            throw new InvalidArgumentException('redactorVersion должен быть положительным целым числом.');
        }
    }

    public function wasRedacted(): bool
    {
        return $this->piiState === PiiState::Redacted;
    }

    public function totalRedactions(): int
    {
        return array_sum($this->redactedCounts);
    }
}
