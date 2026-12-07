<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Related;

use App\Models\Llm\ParsingDictionaryEntry;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;

final class ParsingDictionaryEntryResource extends Resource
{
    use AuthorizesResource;

    protected static bool $isDiscovered = false;

    protected static ?string $azguardKey = 'parsing_dictionary';

    protected static ?string $model = ParsingDictionaryEntry::class;
}
