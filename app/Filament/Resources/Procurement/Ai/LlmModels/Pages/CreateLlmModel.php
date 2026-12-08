<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmModels\Pages;

use App\Filament\Resources\Procurement\Ai\LlmModels\LlmModelResource;
use App\Filament\Resources\Procurement\Ai\LlmModels\Schemas\LlmModelForm;
use App\Models\Llm\LlmModel;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateLlmModel extends CreateRecord
{
    protected static string $resource = LlmModelResource::class;

    /** @param array<string, mixed> $data */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $sanitized = LlmModelForm::sanitizePayload($data);
        $error = LlmModelForm::pricingValidationError($sanitized);
        if ($error !== null) {
            throw ValidationException::withMessages(['data.pricing.schema_version' => [$error]]);
        }

        return $sanitized;
    }

    protected function afterCreate(): void
    {
        /** @var LlmModel $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(modelId: $record->id);
    }
}
