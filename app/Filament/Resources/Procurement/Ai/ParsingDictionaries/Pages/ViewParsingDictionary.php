<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages;

use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Actions\ParsingDictionaryActions;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewParsingDictionary extends ViewRecord
{
    protected static string $resource = ParsingDictionaryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ParsingDictionaryActions::previewPromptBlock(),
            ParsingDictionaryActions::runGoldenEvalGate(),
            EditAction::make(),
        ];
    }
}
