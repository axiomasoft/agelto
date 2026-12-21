<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Изменение сметной суммы между двумя зафиксированными составами пакета (05.4, I9).
 *
 * Поле `$documentTitle` всегда `null` для пользователей без `DocumentPermission::View`.
 */
final readonly class PackageEstimateChange
{
    public function __construct(
        public int $documentId,
        public ?string $documentTitle,
        public ?string $estimateNumber,
        public string $currency,
        public ?string $oldAmount,
        public ?string $newAmount,
        public ?string $deltaAmount,
        public ?int $oldEstimateId,
        public ?int $newEstimateId,
    ) {}
}
