<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Enums\Procurement\Process\Outcomes\QuarantineTier;

final class FailurePolicy
{
    /** Ожидание ресурса или асинхронного результата не расходует и не пополняет бюджет. */
    public static function counted(DeferralReason $reason): bool
    {
        return match ($reason) {
            DeferralReason::AttemptsExhausted, DeferralReason::DependencyUnavailable,
            DeferralReason::StorageUnavailable, DeferralReason::ConverterUnavailable,
            DeferralReason::ProviderUnavailable, DeferralReason::ProviderUploadUnavailable,
            DeferralReason::SliceExhausted, DeferralReason::ItemRetry => true,
            DeferralReason::ProxyWait, DeferralReason::NoRoute, DeferralReason::TargetCooldown,
            DeferralReason::RateLimit, DeferralReason::CapacityWait, DeferralReason::StatusRefreshBudget,
            DeferralReason::ProviderBudget, DeferralReason::WaitingRemoteJob, DeferralReason::WaitingReference,
            DeferralReason::LeaseRecovery, DeferralReason::HandlerFault => false,
        };
    }

    public static function blockedErrorCode(BlockedReason $reason, bool $handlerHealthy): ?string
    {
        return match ($reason) {
            BlockedReason::Paused => null,
            // HandlerHold означает и непригодную страницу. Пропускаем запись сбоя
            // только при подтверждённой блокировке исполняемой версии обработчика.
            BlockedReason::HandlerHold => $handlerHealthy ? $reason->value : null,
            default => $reason->value,
        };
    }

    public static function tier(WorkState $state, ?string $reason, string $code): ?string
    {
        if ($state === WorkState::FailedItem) {
            return $code === ItemFailureReason::InvalidInput->value ? QuarantineTier::Structural->value : QuarantineTier::AutoRetryExhausted->value;
        }
        if ($state !== WorkState::Blocked) {
            return null;
        }

        return match (BlockedReason::tryFrom($reason ?? '')) {
            BlockedReason::HandlerFaultLimit, BlockedReason::DeferralLimit => QuarantineTier::AutoRetryExhausted->value,
            BlockedReason::ConverterPolicyIncompatible => QuarantineTier::ResourceLimit->value,
            BlockedReason::DocumentQuality, BlockedReason::AiResponseInvalid,
            BlockedReason::ModelRefusal, BlockedReason::ModelResponseIncomplete,
            BlockedReason::UnsupportedProviderOutcome, BlockedReason::ExtractionIncomplete,
            BlockedReason::SemanticReviewRequired, BlockedReason::ChunkConflict,
            BlockedReason::PdfExtractionRouteUnavailable,
            BlockedReason::InvalidRecipeConfiguration, BlockedReason::PreparationRecipeMismatch => QuarantineTier::Structural->value,
            BlockedReason::Paused, BlockedReason::HandlerHold, BlockedReason::HandlerNotActivated,
            BlockedReason::ProviderResultUnknown, BlockedReason::PolicyReview, null => null,
        };
    }

    public static function action(string $code, ?string $tier): string
    {
        return match (true) {
            $code === BlockedReason::ProviderResultUnknown->value => 'Сверить квитанцию и оплату до повтора',
            $code === BlockedReason::PdfExtractionRouteUnavailable->value => 'Проверить маршрут rows и активную цель с raw_pdf_vision для сканированных PDF',
            $tier === QuarantineTier::ResourceLimit->value => 'Проверить размер файла, лимит памяти и минимальный фрагмент',
            $tier === QuarantineTier::Structural->value => 'Проверить исходник, схему ответа и рецепт до повтора',
            $tier === QuarantineTier::AutoRetryExhausted->value => 'Устранить причину и повторить вручную',
            $code === DeferralReason::LeaseRecovery->value => 'Проверить завершение воркера и журнал памяти',
            default => 'Проверить доступность зависимости и срок следующей попытки',
        };
    }
}
