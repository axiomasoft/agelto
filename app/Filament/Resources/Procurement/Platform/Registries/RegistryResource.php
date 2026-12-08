<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\Registries;

use App\Filament\Resources\Procurement\Platform\Registries\Pages\CreateRegistry;
use App\Filament\Resources\Procurement\Platform\Registries\Pages\EditRegistry;
use App\Filament\Resources\Procurement\Platform\Registries\Pages\ListRegistries;
use App\Filament\Resources\Procurement\Platform\Registries\Schemas\RegistryForm;
use App\Filament\Resources\Procurement\Platform\Registries\Tables\RegistriesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Platform\Registry;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RegistryResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'registry';

    protected static ?string $model = Registry::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Platforms;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Реестры площадок';

    protected static ?string $modelLabel = 'реестр площадки';

    protected static ?string $pluralModelLabel = 'реестры площадок';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return RegistryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RegistriesTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->with('platform');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRegistries::route('/'),
            'create' => CreateRegistry::route('/create'),
            'edit' => EditRegistry::route('/{record}/edit'),
        ];
    }
}
