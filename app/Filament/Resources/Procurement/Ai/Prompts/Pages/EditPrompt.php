<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Prompts\Pages;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\Prompts\PromptResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPrompt extends EditRecord
{
    protected static string $resource = PromptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GoldenEvalGateAction::make(defaultBackground: true),
            DeleteAction::make(),
        ];
    }
}
