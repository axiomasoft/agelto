<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Details;

use App\Enums\Procurement\ProcurementStatus;

/**
 * Явный лот закупки (`prc_lots`): 223-ФЗ (`lot-list.html` / `lot-info.html`) или явные `<lot>` в XML/HTML.
 * Для однолотовых закупок 44-ФЗ без явных лотов в источнике НЕ создаётся (никаких фиктивных лотов).
 */
final readonly class LotData
{
    /**
     * @param  array<string, mixed>|null  $attributes
     */
    public function __construct(
        public int $lotNumber,
        public string $subject,
        public string $status = ProcurementStatus::Unknown->value,
        public ?string $lotGuid = null,
        public bool $isCentralized = false,
        public ?string $initialPrice = null,
        public ?string $currency = null,
        public ?string $okpd2Code = null,
        public ?string $okvedCode = null,
        public ?array $attributes = null,
    ) {
        if ($lotNumber < 1) {
            throw new \InvalidArgumentException('Lot number must be positive.');
        }
        if ($initialPrice !== null && preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $initialPrice) !== 1) {
            throw new \InvalidArgumentException('Invalid lot decimal price.');
        }
        if ($currency !== null && strlen($currency) !== 3) {
            throw new \InvalidArgumentException('Lot currency must be a 3-letter ISO code.');
        }
        if (ProcurementStatus::tryFrom($status) === null) {
            throw new \InvalidArgumentException("Invalid lot status '{$status}'.");
        }
    }
}
