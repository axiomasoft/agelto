<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions\ActivateLlmAccountUiAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewLlmAccount extends ViewRecord
{
    protected static string $resource = LlmAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActivateLlmAccountUiAction::make(),
            RecordAccountTopUpUiAction::make(),
            EditAction::make(),
        ];
    }
}
