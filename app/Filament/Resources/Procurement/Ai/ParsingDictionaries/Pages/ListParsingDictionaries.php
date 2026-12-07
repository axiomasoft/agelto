<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages;

use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Actions\ParsingDictionaryActions;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListParsingDictionaries extends ListRecords
{
    protected static string $resource = ParsingDictionaryResource::class;

    public function getTitle(): string|Htmlable
    {
        return ParsingDictionaryResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Канонические словари синонимов, фильтров листов Excel и паттернов парсинга. Изменения применяются немедленно.';
    }

    protected function getHeaderActions(): array
    {
        return [
            ParsingDictionaryActions::runGoldenEvalGate(),
            CreateAction::make(),
        ];
    }
}
