<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Crawler\Crawlers;

use App\Contracts\Procurement\Platform\ResolvesProfileSearchUrl;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Pages\CreateCrawler;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Pages\EditCrawler;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Pages\ListCrawlers;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Schemas\CrawlerForm;
use App\Filament\Resources\Procurement\Crawler\Crawlers\Tables\CrawlersTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Crawler\Crawler;
use App\Services\Procurement\Platform\PlatformUiResolver;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CrawlerResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'crawler';

    protected static ?string $model = Crawler::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Настройки сбора';

    protected static ?string $modelLabel = 'задание сбора';

    protected static ?string $pluralModelLabel = 'задания сбора';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function searchAction(): Action
    {
        /** @var \WeakMap<Crawler, ?string> $cache */
        $cache = new \WeakMap;
        $url = static function (Crawler $record) use ($cache): ?string {
            if (isset($cache[$record])) {
                return $cache[$record];
            }

            $code = $record->registry?->platform?->code;
            if (! is_string($code)) {
                return $cache[$record] = null;
            }
            $ui = app(PlatformUiResolver::class)->resolve(new PlatformCode($code));

            return $cache[$record] = ($ui instanceof ResolvesProfileSearchUrl ? $ui->searchUrl($record) : null);
        };

        return Action::make('searchOnPlatform')->label('Поиск на площадке')
            ->url($url)->visible(static fn (Crawler $record): bool => $url($record) !== null)->openUrlInNewTab();
    }

    public static function form(Schema $schema): Schema
    {
        return CrawlerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CrawlersTable::configure($table);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        return $query->with('registry.platform');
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
            'index' => ListCrawlers::route('/'),
            'create' => CreateCrawler::route('/create'),
            'edit' => EditCrawler::route('/{record}/edit'),
        ];
    }
}
