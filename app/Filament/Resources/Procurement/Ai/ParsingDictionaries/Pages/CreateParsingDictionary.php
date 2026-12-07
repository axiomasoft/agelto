<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages;

use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use Filament\Resources\Pages\CreateRecord;

class CreateParsingDictionary extends CreateRecord
{
    protected static string $resource = ParsingDictionaryResource::class;
}
