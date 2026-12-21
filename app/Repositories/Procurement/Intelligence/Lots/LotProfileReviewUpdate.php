<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Lots;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Типизированное обновление сводного профиля лота из `PackageReview` (05.3, S11 §3 табл. 8).
 */
final readonly class LotProfileReviewUpdate
{
    /**
     * @param  array<string, mixed>  $coveragePatch
     * @param  array<string, mixed>  $packageReviewSummary
     */
    public function __construct(
        public int $procurementId,
        public ?int $lotId,
        public string $lotExternalKey,
        public LotProfileBindingCode $binding,
        public array $coveragePatch,
        public array $packageReviewSummary,
        public DateTimeImmutable $observedAt,
        public ?int $lotNumber = null,
        public ?string $title = null,
        public ?string $initialPrice = null,
        public ?string $currency = null,
        public ?string $status = null,
        public ?string $okpd2Code = null,
    ) {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }
        if (trim($lotExternalKey) === '') {
            throw new InvalidArgumentException('lotExternalKey must not be empty.');
        }
        if ($binding === LotProfileBindingCode::ExplicitLot && ($lotId === null || $lotId <= 0)) {
            throw new InvalidArgumentException('ExplicitLot binding requires a positive lotId.');
        }
        if ($binding === LotProfileBindingCode::SingleProcurementScope && $lotId !== null) {
            throw new InvalidArgumentException('SingleProcurementScope binding requires lotId === null.');
        }
    }
}
