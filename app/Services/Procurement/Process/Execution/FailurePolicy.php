<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;

final class FailurePolicy
{
    /** Ожидание чужого ресурса или асинхронного результата не расходует бюджет документа. */
    public static function counted(DeferralReason $reason): bool
    {
        return in_array($reason, [
            DeferralReason::AttemptsExhausted, DeferralReason::DependencyUnavailable,
            DeferralReason::StorageUnavailable, DeferralReason::ConverterUnavailable,
            DeferralReason::ProviderUnavailable, DeferralReason::ProviderUploadUnavailable,
            DeferralReason::SliceExhausted, DeferralReason::ItemRetry,
        ], true);
    }

    public static function tier(WorkState $state, ?string $reason, string $code): ?string
    {
        if ($state === WorkState::FailedItem) {
            return $code === 'invalid_input' ? 'structural' : 'auto_retry_exhausted';
        }
        if ($state !== WorkState::Blocked) {
            return null;
        }

        return match ($reason) {
            'handler_fault_limit', 'deferral_limit' => 'auto_retry_exhausted',
            'converter_policy_incompatible' => 'resource_limit',
            'document_quality', 'ai_response_invalid', 'model_refusal', 'model_response_incomplete',
            'unsupported_provider_outcome', 'extraction_incomplete', 'semantic_review_required',
            'chunk_conflict', 'invalid_recipe_configuration', 'preparation_recipe_mismatch' => 'structural',
            default => null,
        };
    }

    public static function action(string $code, ?string $tier): string
    {
        return match (true) {
            $code === 'provider_result_unknown' => 'Сверить квитанцию и оплату до повтора',
            $tier === 'resource_limit' => 'Проверить размер файла, лимит памяти и минимальный фрагмент',
            $tier === 'structural' => 'Проверить исходник, схему ответа и рецепт до повтора',
            $tier === 'auto_retry_exhausted' => 'Устранить причину и повторить вручную',
            $code === 'lease_recovery' => 'Проверить завершение воркера и журнал памяти',
            default => 'Проверить доступность зависимости и срок следующей попытки',
        };
    }
}
