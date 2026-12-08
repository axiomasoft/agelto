<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Prompts\Pages;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\Prompts\PromptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListPrompts extends ListRecords
{
    protected static string $resource = PromptResource::class;

    public function getTitle(): string|Htmlable
    {
        return PromptResource::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'Тексты и версии инструкций для анализа документов.';
    }

    protected function getHeaderActions(): array
    {
        return [
            GoldenEvalGateAction::make(defaultBackground: true),
            CreateAction::make(),
        ];
    }
}
