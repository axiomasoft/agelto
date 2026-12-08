<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use Filament\Resources\Pages\CreateRecord;

class CreateLlmAccount extends CreateRecord
{
    protected static string $resource = LlmAccountResource::class;
}
