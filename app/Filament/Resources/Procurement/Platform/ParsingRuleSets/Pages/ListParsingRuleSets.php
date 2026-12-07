<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\ParsingRuleSets\Pages;

use App\Filament\Resources\Procurement\Platform\ParsingRuleSets\ParsingRuleSetResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListParsingRuleSets extends ListRecords
{
    protected static string $resource = ParsingRuleSetResource::class;

    public function getTitle(): string|Htmlable
    {
        return ParsingRuleSetResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Правила, по которым система читает списки и карточки закупок на площадках.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
