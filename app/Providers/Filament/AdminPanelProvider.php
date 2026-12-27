<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\PackagePanelAccess;
use App\Guards\Admin\Permissions\System\DocumentationPermission;
use App\Http\Controllers\Procurement\DocumentRegionsController;
use App\Http\Controllers\Procurement\DownloadDocumentController;
use App\Http\Controllers\Procurement\DownloadEstimateController;
use App\Http\Controllers\Procurement\LocateDocumentValueController;
use App\Services\Procurement\ControLlm\Filament\GoldenEvalGateFilamentExtension;
use AzGuard\Filament\AzGuardPlugin;
use BrowseHub\Filament\BrowseHubPlugin;
use Carbon\Carbon;
use ControLlm\Contracts\Authorization\Authorizer;
use ControLlm\Filament\ControLlmPlugin;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Component;
use Livewire\Livewire;
use Proxyma\Filament\ProxymaPlugin;

class AdminPanelProvider extends PanelProvider
{
    /**
     * @var array{resources: list<class-string>, pages: list<class-string>, widgets: list<class-string<Widget>|WidgetConfiguration>, livewire: list<class-string<Component>>, discoveryHooks: list<class-string>}|null
     */
    private static ?array $testingDiscoveredComponents = null;

    public function boot(): void
    {
        Gate::before(PackagePanelAccess::model(...));
        Livewire::listen('mount', PackagePanelAccess::widget(...));
        Livewire::listen('hydrate', PackagePanelAccess::widget(...));
    }

    public function panel(Panel $panel): Panel
    {
        $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->plugins([
                // Для возврата разделов AzGuard используйте AzGuardPlugin::make()->guardPanel('admin').
                AzGuardPlugin::make()->guardPanel('admin')->resources(
                    roles: false,
                    roleGrants: false,
                    permissionGrants: false,
                    permissions: false,
                    panels: false,
                    doctor: false,
                ),
                ProxymaPlugin::make()
                    ->navigationGroup(AdminNavigationGroup::Proxy)
                    ->operationsNavigationGroup(AdminNavigationGroup::ProxyDiagnostics),
                BrowseHubPlugin::make()
                    ->navigationGroup(AdminNavigationGroup::Proxy)
                    ->navigationSort(50),
                ControLlmPlugin::make()
                    ->authorizeUsing(static fn (Authenticatable $user, string $ability, ?Model $record = null): bool => app(Authorizer::class)->allows($user, $ability, $record))
                    ->navigationGroup(AdminNavigationGroup::AiConnections)
                    ->promptNavigationGroup(AdminNavigationGroup::AiPrompts)
                    ->routingNavigationGroup(AdminNavigationGroup::AiRouting)
                    ->actionExtension(app(GoldenEvalGateFilamentExtension::class)),
            ]);
        if (app()->runningUnitTests()) {
            $wasCached = self::$testingDiscoveredComponents !== null;
            $cached = self::testingDiscoveredComponents();
            if ($wasCached) {
                foreach ($cached['discoveryHooks'] as $hook) {
                    $hook::isDiscovered();
                }
            }
            $panel
                ->resources($cached['resources'])
                ->pages([...$cached['pages'], Dashboard::class])
                ->widgets($cached['widgets'])
                ->livewireComponents($cached['livewire']);
        } else {
            // Ресурсы раскладываются по доменным подпапкам (зеркало app/Models/**);
            // discoverResources рекурсивен — подхватывает вложенные namespace.
            $panel
                ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
                ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
                ->pages([
                    Dashboard::class,
                ])
                ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets');
        }

        return $panel
            ->bootUsing(static function (): void {
                app()->setLocale('ru');
                Carbon::setLocale('ru');

                Table::configureUsing(static fn (Table $table) => $table
                    ->defaultPaginationPageOption(50)
                    ->defaultDateDisplayFormat('d.m.Y')
                    ->defaultDateTimeDisplayFormat('d.m.Y H:i:s'));

                Schema::configureUsing(static fn (Schema $schema) => $schema
                    ->defaultDateDisplayFormat('d.m.Y')
                    ->defaultDateTimeDisplayFormat('d.m.Y H:i:s'));

                Select::configureUsing(static fn (Select $select) => $select
                    ->placeholder('Выберите значение'));

                DateTimePicker::configureUsing(static fn (DateTimePicker $picker) => $picker
                    ->native(false)
                    ->locale('ru')
                    ->defaultDateDisplayFormat('d.m.Y')
                    ->defaultDateTimeDisplayFormat('d.m.Y H:i')
                    ->defaultDateTimeWithSecondsDisplayFormat('d.m.Y H:i:s'));

                DatePicker::configureUsing(static fn (DatePicker $picker) => $picker
                    ->closeOnDateSelection());

                Action::configureUsing(static fn (Action $action) => $action
                    ->modalCancelActionLabel('Отмена'));
            })
            // Stable navigation order: the enum case order is the sidebar order.
            ->navigationGroups(AdminNavigationGroup::class)
            ->navigationItems([
                NavigationItem::make('Документация')
                    ->group(AdminNavigationGroup::System)
                    ->sort(20)
                    ->url(fn (): string => route(name: 'documentation.show'))
                    ->visible(fn (): bool => auth()->user()?->hasPermission(
                        permission: DocumentationPermission::View,
                        panelId: 'admin',
                    ) ?? false),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('procurement/ai/{catalog}/{path?}', static fn (string $catalog, ?string $path = null) => redirect()->to(url()->query('/admin/ai/'.$catalog.($path === null ? '' : '/'.$path), request()->query())))
                    ->whereIn('catalog', ['providers', 'llm-models', 'llm-accounts', 'llm-routing-policies', 'execution-targets'])
                    ->where('path', '.*')->name('ai.legacy-catalog');

                Route::get('procurement/estimates/{estimate}/download', DownloadEstimateController::class)
                    ->whereNumber('estimate')->name('procurement.estimates.download');

                Route::get('procurement/documents/{document}/regions', DocumentRegionsController::class)
                    ->whereNumber('document')->name('procurement.documents.regions');

                Route::post('procurement/documents/{document}/locate', LocateDocumentValueController::class)
                    ->middleware('throttle:20,1')->whereNumber('document')->name('procurement.documents.locate');

                Route::get('procurement/documents/{document}/download', DownloadDocumentController::class)
                    ->whereNumber('document')->name('procurement.documents.download');
            })
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * @return array{resources: list<class-string>, pages: list<class-string>, widgets: list<class-string<Widget>|WidgetConfiguration>, livewire: list<class-string<Component>>, discoveryHooks: list<class-string>}
     */
    private static function testingDiscoveredComponents(): array
    {
        if (self::$testingDiscoveredComponents !== null) {
            return self::$testingDiscoveredComponents;
        }

        $scratch = Panel::make()->id('admin-discovery')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets');

        $rawLivewire = (new \ReflectionProperty($scratch, 'livewireComponents'))->getValue($scratch);
        $livewire = [];
        if (is_array($rawLivewire)) {
            foreach ($rawLivewire as $component) {
                if (is_string($component) && is_subclass_of($component, Component::class)) {
                    $livewire[] = $component;
                }
            }
        }

        $resources = array_values($scratch->getResources());
        $pages = array_values($scratch->getPages());
        $widgets = array_values($scratch->getWidgets());
        $discoveryHooks = [];
        foreach ([...$resources, ...$pages, ...$widgets] as $component) {
            if (! is_string($component) || ! method_exists($component, 'isDiscovered')) {
                continue;
            }
            $declaringClass = (new \ReflectionMethod($component, 'isDiscovered'))->getDeclaringClass()->getName();
            if (str_starts_with($declaringClass, 'App\\')) {
                $discoveryHooks[] = $component;
            }
        }

        return self::$testingDiscoveredComponents = [
            'resources' => $resources,
            'pages' => $pages,
            'widgets' => $widgets,
            'livewire' => $livewire,
            'discoveryHooks' => $discoveryHooks,
        ];
    }
}
