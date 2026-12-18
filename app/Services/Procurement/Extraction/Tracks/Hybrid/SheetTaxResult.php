<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Enums\Procurement\Estimate\TaxRegime;

final readonly class SheetTaxResult
{
    public function __construct(
        public ?TaxRegime $taxRegime,
        public ?string $vatRate,
        public ?string $compensationAmount,
        public ?string $totalAmount,
        public ?string $reason = null,
        public ?string $errorLocation = null,
    ) {}

    public function valid(): bool
    {
        return $this->reason === null;
    }
}
