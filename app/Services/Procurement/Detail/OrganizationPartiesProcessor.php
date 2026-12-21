<?php

declare(strict_types=1);

namespace App\Services\Procurement\Detail;

use App\Dto\Procurement\Details\PartyData;
use App\Enums\Organization\ProcurementPartyRole;
use App\Models\Procurement\Procurement;
use App\Repositories\Organization\ProcurementPartyStoreRepository;
use App\Services\Organization\OrganizationResolver;
use Illuminate\Support\Facades\DB;

/**
 * Записывает организации common-info через OrganizationResolver и ProcurementPartyStoreRepository.
 * Роль customer обновляет prc_procurements.customer_org_id. Winner и participant
 * обрабатываются процессором supplier-results.
 */
final readonly class OrganizationPartiesProcessor
{
    public function __construct(
        private OrganizationResolver $organizationResolver,
        private ProcurementPartyStoreRepository $storeRepository,
    ) {}

    /**
     * @param  list<PartyData>  $parties
     */
    public function process(Procurement $procurement, array $parties): void
    {
        DB::transaction(fn () => $this->sync(procurement: $procurement, parties: $parties));
    }

    /** @param list<PartyData> $parties */
    public function sync(Procurement $procurement, array $parties): void
    {
        $partyKeys = [];
        $customerOrganizationIds = [];

        foreach ($parties as $party) {
            $organization = $this->organizationResolver->resolve(data: $party->organization, observedAt: $procurement->source_updated_at);

            $this->storeRepository->upsertParty(
                procurementId: $procurement->id,
                organizationId: $organization->id,
                role: $party->role,
                attributes: $this->contactAttributes($party),
            );

            $partyKeys[] = [
                'organization_id' => $organization->id,
                'role' => $party->role,
            ];

            if ($party->role === ProcurementPartyRole::Customer) {
                $customerOrganizationIds[$organization->id] = $organization->id;
            }
        }

        $this->storeRepository->deletePartiesMissingFromSnapshot(
            procurementId: $procurement->id,
            partyKeys: $partyKeys,
        );
        // A scalar FK cannot represent a joint procurement. Every customer remains in parties.
        $this->storeRepository->setCustomerOrg(
            procurement: $procurement,
            organizationId: count($customerOrganizationIds) === 1 ? array_values($customerOrganizationIds)[0] : null,
        );
    }

    /**
     * @return array<string, string>|null
     */
    private function contactAttributes(PartyData $party): ?array
    {
        $attributes = [];
        if ($party->attributes !== null) {
            foreach ($party->attributes as $key => $value) {
                if (is_string($value) && $value !== '') {
                    $attributes[$key] = $value;
                } elseif (is_int($value) || is_float($value)) {
                    $attributes[$key] = (string) $value;
                } elseif (is_bool($value)) {
                    $attributes[$key] = $value ? 'true' : 'false';
                }
            }
        }
        if ($party->contactPersonName !== null) {
            $attributes['name'] = $party->contactPersonName;
        }
        if ($party->contactPersonPosition !== null) {
            $attributes['position'] = $party->contactPersonPosition;
        }

        return $attributes !== [] ? $attributes : null;
    }
}
