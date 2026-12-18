<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Discovery;

use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Discovery\Analysis;
use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Operator\Access;
use App\Services\Procurement\Discovery\Operator\DiscoveryPermission;
use AzGuard\Contracts\Panels\PanelRegistry;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Panels\PanelBuilder;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DocumentDiscoveryResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'document_discovery';

    protected static ?string $model = Analysis::class;

    protected static ?string $slug = 'procurement/discovery';

    protected static ?string $modelLabel = 'находка документа';

    protected static ?string $pluralModelLabel = 'Находки документов';

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?int $navigationSort = 16;

    // Register the resource and its grants together during panel discovery, before AzGuard freezes the catalog.
    public static function isDiscovered(): bool
    {
        if (! Admission::enabled() && ! app()->runningUnitTests()) {
            return false;
        }
        $registry = app(PanelRegistry::class);
        if (! $registry->isFrozen()) {
            $registry->configure('admin', static fn (PanelBuilder $panel) => $panel->permissions([DiscoveryPermission::class]));
        }

        return true;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return Admission::enabled();
    }

    public static function canAccess(): bool
    {
        return Access::allows('view_any') && Access::allows('view') && parent::canAccess();
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return Access::scope($query);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAnalyses::route('/'),
            'types' => Pages\ListTypes::route('/types'),
        ];
    }
}
