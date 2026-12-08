<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Models\Llm\LlmAccount;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use Filament\Resources\Pages\CreateRecord;

class CreateLlmAccount extends CreateRecord
{
    protected static string $resource = LlmAccountResource::class;

    protected function afterCreate(): void
    {
        /** @var LlmAccount $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(accountId: $record->id);
    }
}
