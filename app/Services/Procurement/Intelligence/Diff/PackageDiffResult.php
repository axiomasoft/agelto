<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

use DateTimeImmutable;

/**
 * Полный read-only результат сравнения двух редакций / зафиксированных составов пакета (05.4, D05, S05).
 */
final readonly class PackageDiffResult
{
    /**
     * @param  list<array{key: string, label: string, old: mixed, new: mixed}>  $cardChanges
     * @param  list<PackageDocumentChange>  $documentChanges
     * @param  list<PackageItemChange>  $itemChanges
     * @param  list<PackageItemChange>  $operatorCorrections
     * @param  list<PackageEstimateChange>  $estimateChanges
     */
    public function __construct(
        public int $procurementId,
        public ?int $oldRevisionNumber,
        public ?int $newRevisionNumber,
        public ?DateTimeImmutable $oldAsOf,
        public DateTimeImmutable $newAsOf,
        public PackageHistoryStatus $historyStatus,
        public bool $oldHistoryAvailable,
        public bool $newHistoryAvailable,
        public ?string $historyNotice,
        public PackageDiffCapabilities $capabilities,
        public array $cardChanges,
        public array $documentChanges,
        public array $itemChanges,
        public array $operatorCorrections,
        public array $estimateChanges,
        public bool $hasByteChanges,
        public bool $hasRoundTripRevert,
        public bool $hasNewVersionWithoutRevision,
        public bool $isTakedownBlocked = false,
    ) {}
}
