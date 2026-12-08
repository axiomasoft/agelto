<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLlmAccounts extends ListRecords
{
    protected static string $resource = LlmAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
