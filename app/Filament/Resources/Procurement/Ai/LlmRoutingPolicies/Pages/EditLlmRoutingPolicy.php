<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLlmRoutingPolicy extends EditRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GoldenEvalGateAction::make(defaultBackground: true),
            DeleteAction::make(),
        ];
    }
}
