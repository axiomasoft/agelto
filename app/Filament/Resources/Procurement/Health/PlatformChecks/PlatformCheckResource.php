<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Health\PlatformChecks;

use App\Filament\Resources\Procurement\Health\PlatformChecks\Pages\ListPlatformChecks;
use App\Filament\Resources\Procurement\Health\PlatformChecks\Pages\ViewPlatformCheck;
use App\Filament\Resources\Procurement\Health\PlatformChecks\Schemas\PlatformCheckInfolist;
use App\Filament\Resources\Procurement\Health\PlatformChecks\Tables\PlatformChecksTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Health\PlatformCheck;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PlatformCheckResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'platform_check';

    protected static ?string $model = PlatformCheck::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 55;

    protected static ?string $navigationLabel = 'Проверки площадок';

    protected static ?string $modelLabel = 'проверка площадки';

    protected static ?string $pluralModelLabel = 'проверки площадок';

    public static function infolist(Schema $schema): Schema
    {
        return PlatformCheckInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PlatformChecksTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->with('platform');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlatformChecks::route('/'),
            'view' => ViewPlatformCheck::route('/{record}'),
        ];
    }
}
