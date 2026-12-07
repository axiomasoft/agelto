<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\PromptSuggestions\Pages;

use App\Filament\Resources\Procurement\Ai\PromptSuggestions\PromptSuggestionResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListPromptSuggestions extends ListRecords
{
    protected static string $resource = PromptSuggestionResource::class;

    public function getTitle(): string|Htmlable
    {
        return PromptSuggestionResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Предложения по изменению инструкций и решения по ним.';
    }
}
