<?php

declare(strict_types=1);

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Models\Organization\Organization;
use App\Models\Organization\OrganizationIdentifier;
use App\Services\Organization\OrganizationResolver;
use Illuminate\Support\Facades\Schema;

test('исходная схема сохраняет внешние идентификаторы с ведущими нулями и находит их владельца', function (): void {
    $organization = Organization::factory()->create(['inn' => null, 'kpp' => null]);

    expect(Schema::hasColumn($organization->getTable(), 'eis_organization_code'))->toBeFalse()
        ->and(Schema::hasColumn($organization->getTable(), 'eis_customer_code'))->toBeFalse()
        ->and(Schema::hasColumn($organization->getTable(), 'eruz_number'))->toBeFalse();

    foreach (['organization_code' => '01013000002', 'customer_code' => '30253020551025301001', 'eruz_number' => '0000000000042'] as $type => $value) {
        $identifier = OrganizationIdentifier::query()->create([
            'organization_id' => $organization->id,
            'platform_code' => 'eis',
            'type' => $type,
            'value' => $value,
        ]);
        $resolved = app(OrganizationResolver::class)->resolve(new OrganizationData(fullName: $organization->full_name, identifiers: [
            new OrganizationIdentifierData(platformCode: 'eis', type: $type, value: $value),
        ]));

        expect($identifier->fresh()->value)->toBe($value)
            ->and($resolved->id)->toBe($organization->id);
    }

    expect(OrganizationIdentifier::query()->count())->toBe(3);
});
