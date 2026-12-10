<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLlmRoutingPolicies extends ListRecords
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    public function getSubheading(): string
    {
        return 'Для каждого этапа обработки правило задаёт модель, способ передачи документа и лимиты. Первым проверяется подходящее правило с наименьшим номером приоритета.';
    }

    protected function getHeaderActions(): array
    {
        return [
            GoldenEvalGateAction::make(defaultBackground: true),
            CreateAction::make(),
        ];
    }
}
