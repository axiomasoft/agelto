<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Details;

use App\Enums\Procurement\DetailSnapshotStatus;

/**
 * Parsed common-info and parties projections with independent completeness gates.
 *
 * @param  list<PartyData>  $parties
 */
final readonly class CommonInfoSnapshot
{
    /** @param list<PartyData> $parties */
    public function __construct(
        public DetailSnapshotStatus $status,
        public CommonInfoData $commonInfo,
        public array $parties = [],
        public bool $partiesComplete = false,
        public ?bool $itemsComplete = null,
        public ?bool $financingComplete = null,
        public ?bool $lotsComplete = null,
    ) {}

    /** @param list<PartyData> $parties */
    public function withParties(array $parties, bool $partiesComplete): self
    {
        return new self(
            status: $this->status,
            commonInfo: $this->commonInfo,
            parties: $parties,
            partiesComplete: $partiesComplete,
            itemsComplete: $this->itemsComplete,
            financingComplete: $this->financingComplete,
            lotsComplete: $this->lotsComplete,
        );
    }

    public function authorizesCommonInfoReconciliation(): bool
    {
        return $this->status === DetailSnapshotStatus::Complete;
    }

    public function authorizesItemsReconciliation(): bool
    {
        return $this->authorizesCommonInfoReconciliation() && ($this->itemsComplete ?? true);
    }

    public function authorizesFinancingReconciliation(): bool
    {
        return $this->authorizesCommonInfoReconciliation() && ($this->financingComplete ?? true);
    }

    public function authorizesLotsReconciliation(): bool
    {
        return $this->authorizesCommonInfoReconciliation() && ($this->lotsComplete ?? true);
    }

    public function authorizesPartiesReconciliation(): bool
    {
        return $this->partiesComplete;
    }
}
