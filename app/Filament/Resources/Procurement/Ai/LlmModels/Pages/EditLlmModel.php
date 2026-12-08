<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmModels\Pages;

use App\Filament\Resources\Procurement\Ai\LlmModels\LlmModelResource;
use App\Filament\Resources\Procurement\Ai\LlmModels\Schemas\LlmModelForm;
use App\Models\Llm\LlmModel;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditLlmModel extends EditRecord
{
    protected static string $resource = LlmModelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /** @param array<string, mixed> $data */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var LlmModel $record */
        $record = $this->getRecord();

        $incomingCapabilities = is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [];
        $data['capabilities'] = array_replace($record->capabilities, $incomingCapabilities);

        $incomingPricing = is_array($data['pricing'] ?? null) ? $data['pricing'] : [];
        $data['pricing'] = array_replace($record->pricing, $incomingPricing);

        $sanitized = LlmModelForm::sanitizePayload($data);
        $error = LlmModelForm::pricingValidationError($sanitized, $record);
        if ($error !== null) {
            throw ValidationException::withMessages(['data.pricing.schema_version' => [$error]]);
        }

        return $sanitized;
    }

    protected function afterSave(): void
    {
        /** @var LlmModel $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(modelId: $record->id);
    }
}
