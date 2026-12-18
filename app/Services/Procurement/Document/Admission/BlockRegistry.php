<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Admission;

use App\Enums\Procurement\Process\Outcomes\BlockedReason;

/** Only proven non-runnable work may leave the prepared buffer. */
final class BlockRegistry
{
    public static function classify(?string $code): string
    {
        return match (BlockedReason::tryFrom($code ?? '')) {
            // AnalysisSendPolicy maps both account holds and per-document denials to policy_review.
            // The work code alone cannot prove that a human decision is the only remaining action.
            null, BlockedReason::ProviderResultUnknown, BlockedReason::PolicyReview => 'active',
            BlockedReason::Paused, BlockedReason::HandlerHold, BlockedReason::HandlerNotActivated,
            BlockedReason::ConverterPolicyIncompatible, BlockedReason::PreparationRecipeMismatch,
            BlockedReason::PdfExtractionRouteUnavailable, BlockedReason::InvalidRecipeConfiguration => 'gate',
            BlockedReason::DeferralLimit, BlockedReason::HandlerFaultLimit, BlockedReason::DocumentQuality,
            BlockedReason::AiResponseInvalid, BlockedReason::ModelRefusal,
            BlockedReason::ModelResponseIncomplete, BlockedReason::UnsupportedProviderOutcome,
            BlockedReason::ExtractionIncomplete, BlockedReason::SemanticReviewRequired,
            BlockedReason::ChunkConflict => 'operator',
        };
    }

    /** @return array<string,string> */
    public static function all(): array
    {
        $registry = [];
        foreach (BlockedReason::cases() as $reason) {
            $registry[$reason->value] = self::classify($reason->value);
        }

        return $registry;
    }
}
