<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;

final class LlmPresentation
{
    public static function documentType(AiDocumentType|DocumentTypeScope $type): string
    {
        return match ($type) {
            DocumentTypeScope::Any => 'Любой тип документа',
            AiDocumentType::Estimate => 'Смета',
            AiDocumentType::TechSpec => 'Техническое задание',
            AiDocumentType::ContractDraft => 'Проект договора',
            AiDocumentType::Protocol => 'Протокол',
            AiDocumentType::Unknown => 'Не определён',
        };
    }

    public static function promptStep(PromptStep $step): string
    {
        return match ($step->value) {
            'global' => 'Общие правила',
            'screening:global' => 'Общие правила скрининга',
            'screening:classify' => 'Определение типа документа',
            'prompt:critic' => 'Проверка инструкций',
            'extraction:global' => 'Общие правила извлечения',
            'extraction:discovery' => 'Поиск структуры сметы',
            'extraction:rows' => 'Позиции сметы',
            default => $step->value,
        };
    }

    public static function purpose(LlmPurpose $purpose): string
    {
        return match ($purpose->value) {
            'screening' => 'Скрининг документа',
            'eval' => 'Проверка качества',
            'shadow' => 'Теневая проверка',
            'prompt_critic' => 'Проверка инструкций',
            'discovery' => 'Поиск структуры',
            'extract_passport' => 'Паспорт документа',
            'extract_rows' => 'Извлечение позиций',
            'extract_totals' => 'Извлечение итогов',
            default => $purpose->value,
        };
    }

    /** @return array<string, string> */
    public static function documentTypeOptions(): array
    {
        return collect(AiDocumentType::cases())
            ->mapWithKeys(static fn (AiDocumentType $type): array => [$type->value => self::documentType($type)])
            ->all();
    }

    /** @param iterable<PromptStep> $steps
     * @return array<string, string>
     */
    public static function promptStepOptions(iterable $steps): array
    {
        return collect(array_values(iterator_to_array($steps)))
            ->mapWithKeys(static fn (PromptStep $step): array => [$step->value => self::promptStep($step)])
            ->all();
    }

    /** @param iterable<LlmPurpose> $purposes
     * @return array<string, string>
     */
    public static function purposeOptions(iterable $purposes): array
    {
        return collect(array_values(iterator_to_array($purposes)))
            ->mapWithKeys(static fn (LlmPurpose $purpose): array => [$purpose->value => self::purpose($purpose)])
            ->all();
    }

    /** @return array<string, string> */
    public static function blockedReasonOptions(): array
    {
        $options = [
            BlockedReason::PolicyReview->value => 'Требуется проверка правил (policy_review)',
            BlockedReason::AiResponseInvalid->value => 'Ответ модели не прошёл проверку (ai_response_invalid)',
            BlockedReason::ProviderResultUnknown->value => 'Результат запроса неизвестен (provider_result_unknown)',
            BlockedReason::InvalidRecipeConfiguration->value => 'Неверные настройки / рецепт (invalid_recipe_configuration)',
            BlockedReason::DocumentQuality->value => 'Качество / вход документа (document_quality)',
            'ingest_invalid_input' => 'Невалидный входной документ (ingest_invalid_input)',
            BlockedReason::ModelRefusal->value => 'Отказ модели (model_refusal)',
            BlockedReason::ModelResponseIncomplete->value => 'Неполный ответ модели (model_response_incomplete)',
            BlockedReason::DeferralLimit->value => 'Исчерпан лимит отсрочек (deferral_limit)',
            BlockedReason::HandlerFaultLimit->value => 'Лимит ошибок обработчика (handler_fault_limit)',
            'failed_item' => 'Неустранимая ошибка элемента (failed_item)',
        ];

        foreach (BlockedReason::cases() as $reason) {
            if (! array_key_exists($reason->value, $options)) {
                $options[$reason->value] = AdminPresentation::workReason($reason->value).' ('.$reason->value.')';
            }
        }

        return $options;
    }

    public static function executionProblemLabel(
        ?string $workId,
        ?string $state,
        ?string $reason,
        ?string $detail,
        ?string $lastError = null,
    ): ?string {
        if ($workId === null && $reason === null && $detail === null && $lastError === null) {
            return null;
        }

        $normalizedDetail = is_string($detail) && trim($detail) !== '' ? trim($detail) : null;
        $normalizedReason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;

        if ($normalizedDetail === 'ingest_invalid_input') {
            return 'Невалидный вход (ingest_invalid_input)';
        }

        if ($normalizedReason !== null) {
            $human = AdminPresentation::workReason($normalizedReason);
            $suffix = ($normalizedDetail !== null && $normalizedDetail !== $normalizedReason)
                ? "{$normalizedReason}: {$normalizedDetail}"
                : $normalizedReason;

            return "{$human} ({$suffix})";
        }

        if ($normalizedDetail !== null) {
            return "Ошибка: {$normalizedDetail}";
        }

        if (is_string($lastError) && trim($lastError) !== '') {
            return trim($lastError);
        }

        return $state !== null ? AdminPresentation::label(WorkState::class, $state) : null;
    }

    public static function executionProblemColor(?string $state, ?string $reason): string
    {
        if ($state === WorkState::Blocked->value && $reason === BlockedReason::ProviderResultUnknown->value) {
            return 'warning';
        }

        return in_array($state, [WorkState::Blocked->value, WorkState::FailedItem->value], true)
            ? 'danger'
            : 'warning';
    }

    public static function executionProblemTooltip(
        ?string $stage,
        ?string $state,
        ?string $reason,
        ?string $detail,
        ?string $lastError = null,
    ): ?string {
        $parts = [];
        if (is_string($stage) && $stage !== '') {
            $parts[] = 'Этап: '.AdminPresentation::label(StageCode::class, $stage);
        }
        if (is_string($state) && $state !== '') {
            $parts[] = 'Состояние: '.AdminPresentation::label(WorkState::class, $state);
        }
        if (is_string($reason) && $reason !== '') {
            $parts[] = 'Блокировка: '.$reason;
        }
        if (is_string($detail) && $detail !== '' && $detail !== $reason) {
            $parts[] = 'Деталь: '.$detail;
        }
        if (is_string($lastError) && $lastError !== '' && $lastError !== $reason && $lastError !== $detail) {
            $parts[] = 'Код: '.$lastError;
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
