<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Process\ControlScopes;

use App\Filament\Resources\Procurement\Process\ControlScopes\Pages\ListControlScopes;
use App\Filament\Resources\Procurement\Process\ControlScopes\Tables\ControlScopesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Process\ControlScope;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Control authority Process-ядра: что приостановлено оператором и кем. Только чтение; Pause/Resume
 * идут через ProcessOperatorCommands с версией строки и audit.
 */
final class ControlScopeResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'control_scope';

    protected static ?string $model = ControlScope::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Паузы обработки';

    protected static ?string $modelLabel = 'область управления процессами';

    protected static ?string $pluralModelLabel = 'области управления процессами';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPauseCircle;

    public static function table(Table $table): Table
    {
        return ControlScopesTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->with('changedBy');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListControlScopes::route('/')];
    }
}
