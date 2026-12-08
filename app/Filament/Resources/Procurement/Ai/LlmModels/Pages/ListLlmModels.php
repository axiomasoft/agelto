<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmModels\Pages;

use App\Filament\Resources\Procurement\Ai\LlmModels\LlmModelResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLlmModels extends ListRecords
{
    protected static string $resource = LlmModelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
