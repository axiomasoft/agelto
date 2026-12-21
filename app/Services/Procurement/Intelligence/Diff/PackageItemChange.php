<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Структурированное изменение позиции между двумя зафиксированными составами пакета (05.4, S05).
 */
final readonly class PackageItemChange
{
    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changedFields
     * @param  list<string>  $filterImpact
     * @param  list<string>  $splitTargetRefs
     */
    public function __construct(
        public PackageItemChangeKind $kind,
        public string $itemKey,
        public string $name,
        public string $origin,
        public ?string $oldRef,
        public ?string $newRef,
        public array $changedFields = [],
        public array $filterImpact = [],
        public ?string $oldQuantity = null,
        public ?string $newQuantity = null,
        public ?string $quantityDelta = null,
        public ?string $oldUnit = null,
        public ?string $newUnit = null,
        public ?string $oldActor = null,
        public ?string $newActor = null,
        public ?string $previousDecisionStatus = null,
        public ?string $reviewReason = null,
        public array $splitTargetRefs = [],
        public bool $isCustomerChange = true,
    ) {}
}
