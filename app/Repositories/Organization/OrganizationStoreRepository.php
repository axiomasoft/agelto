<?php

declare(strict_types=1);

namespace App\Repositories\Organization;

use App\Dto\Organization\OrganizationIdentifierData;
use App\Enums\Organization\ProcurementPartyRole;
use App\Models\Organization\Organization;
use App\Models\Organization\OrganizationIdentifier;
use App\Models\Procurement\Procurement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Единственная точка персистентности `org_organizations`. Бизнес-логика entity resolution
 * (какой ключ приоритетнее, когда обновлять) — в `App\Services\Organization\OrganizationResolver`,
 * этот репозиторий только читает/пишет по уже принятым ключам поиска.
 */
final readonly class OrganizationStoreRepository
{
    public function findByInnAndKpp(string $inn, ?string $kpp): ?Organization
    {
        return Organization::query()
            ->where('inn', $inn)
            ->where('kpp', $kpp)
            ->first();
    }

    public function findByOgrnAndKpp(string $ogrn, ?string $kpp): ?Organization
    {
        return Organization::query()->where('ogrn', $ogrn)->where('kpp', $kpp)->first();
    }

    public function findUniqueByOgrn(string $ogrn): ?Organization
    {
        $matches = Organization::query()->where('ogrn', $ogrn)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function findByIdentifier(OrganizationIdentifierData $identifier): ?Organization
    {
        return OrganizationIdentifier::query()
            ->with('organization')
            ->where('platform_code', $identifier->platformCode)
            ->where('type', $identifier->type)
            ->where('value', $identifier->value)
            ->first()?->organization;
    }

    public function lock(Organization $organization): Organization
    {
        return Organization::query()->with('identifiers')->lockForUpdate()->findOrFail($organization->id);
    }

    public function lockTaxResolution(?string $inn, ?string $ogrn): void
    {
        foreach (['inn' => $inn, 'ogrn' => $ogrn] as $kind => $value) {
            if ($value !== null) {
                DB::select(query: 'SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', bindings: ["org_organizations.{$kind}", $value]);
            }
        }
    }

    /** @param list<OrganizationIdentifierData> $identifiers */
    public function storeIdentifiers(Organization $organization, array $identifiers): void
    {
        foreach ($identifiers as $identifier) {
            $organization->identifiers()->firstOrCreate([
                'platform_code' => $identifier->platformCode,
                'type' => $identifier->type,
                'value' => $identifier->value,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): Organization
    {
        return Organization::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Organization $organization, array $attributes): void
    {
        $organization->update($attributes);
    }

    /**
     * @param  Builder<Organization>|null  $query
     * @param  Builder<Procurement>  $procurements
     * @return Builder<Organization>
     */
    public function visibleThrough(?Builder $query, ?ProcurementPartyRole $role, Builder $procurements): Builder
    {
        return ($query ?? Organization::query())->whereHas('procurementParties', fn (Builder $parties): Builder => $parties
            ->whereIn('procurement_id', $procurements->select('prc_procurements.id'))
            ->when($role !== null, fn (Builder $parties): Builder => $parties->where('role', $role)));
    }

    /** @param Builder<Organization> $query
     * @return Builder<Organization>
     */
    public function invalidRole(Builder $query): Builder
    {
        return $query->whereRaw('1 = 0');
    }
}
