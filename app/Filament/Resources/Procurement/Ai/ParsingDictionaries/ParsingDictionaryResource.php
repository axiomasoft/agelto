<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries;

use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\CreateParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\EditParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ListParsingDictionaries;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ViewParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\RelationManagers\EntriesRelationManager;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Schemas\ParsingDictionaryForm;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Schemas\ParsingDictionaryInfolist;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Tables\ParsingDictionariesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Llm\ParsingDictionary;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;

/**
 * Реестр БД-словарей парсинга (синонимы колонок, паспорта, ресурсов, итогов, фильтры листов и паттерны строк).
 */
class ParsingDictionaryResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'parsing_dictionary';

    protected static ?string $model = ParsingDictionary::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::AiPrompts;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Словари парсинга';

    protected static ?string $modelLabel = 'словарь парсинга';

    protected static ?string $pluralModelLabel = 'словари парсинга';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    public static function form(Schema $schema): Schema
    {
        return ParsingDictionaryForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ParsingDictionaryInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ParsingDictionariesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            EntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListParsingDictionaries::route('/'),
            'create' => CreateParsingDictionary::route('/create'),
            'view' => ViewParsingDictionary::route('/{record}'),
            'edit' => EditParsingDictionary::route('/{record}/edit'),
        ];
    }
}
