<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Models\Llm\LlmAccount;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditLlmAccount extends EditRecord
{
    protected static string $resource = LlmAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RecordAccountTopUpUiAction::make(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        /** @var LlmAccount $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(accountId: $record->id);
    }
}
