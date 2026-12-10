<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations;

use App\Enums\Organization\ProcurementPartyRole;
use App\Filament\Resources\Organization\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organization\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organization\Organizations\RelationManagers\ProcurementsRelationManager;
use App\Filament\Resources\Organization\Organizations\Schemas\OrganizationInfolist;
use App\Filament\Resources\Organization\Organizations\Tables\OrganizationsTable;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Organization\Organization;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class OrganizationResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'organization';

    protected static ?string $model = Organization::class;

    protected static ?string $recordTitleAttribute = 'full_name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static ?int $navigationSort = 25;

    protected static ?string $navigationLabel = 'Организации';

    protected static ?string $modelLabel = 'организация';

    protected static ?string $pluralModelLabel = 'организации';

    public static function table(Table $table): Table
    {
        return OrganizationsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrganizationInfolist::configure($schema);
    }

    /**
     * Участники доступных пользователю закупок для справочника и фильтра списка закупок.
     *
     * @param  Builder<Organization>|null  $query
     * @return Builder<Organization>
     */
    public static function forVisibleProcurements(?Builder $query = null, ?ProcurementPartyRole $role = null): Builder
    {
        return ($query ?? Organization::query())->whereHas('procurementParties', fn (Builder $parties): Builder => $parties
            ->whereIn('procurement_id', ProcurementResource::ownerVisibilityQuery()->select('prc_procurements.id'))
            ->when($role !== null, fn (Builder $parties): Builder => $parties->where('role', $role)));
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Organization> $organizations */
        $organizations = $query;
        self::forVisibleProcurements($organizations);

        return $query;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrganizations::route('/'),
            'view' => ViewOrganization::route('/{record}'),
        ];
    }

    public static function getRelations(): array
    {
        return [ProcurementsRelationManager::class];
    }
}
