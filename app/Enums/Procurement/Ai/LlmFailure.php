<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Domain\Enums\StructuredDisposition;

/**
 * Типизированные отказы узла `llm` (провайдеры LLM, квоты/лимиты отправки, валидация ответа модели).
 */
enum LlmFailure: string implements ClassifiedFailure
{
    case ProviderUnavailable = 'provider_unavailable';
    case ProviderUploadUnavailable = 'provider_upload_unavailable';
    case ProviderBudget = 'provider_budget';
    case TargetCooldown = 'target_cooldown';
    case NoRoute = 'no_route';
    case RateLimit = 'rate_limit';
    case CapacityWait = 'capacity_wait';
    case ProviderResultUnknown = 'provider_result_unknown';
    case AiResponseInvalid = 'ai_response_invalid';
    case ModelRefusal = 'model_refusal';
    case ModelResponseIncomplete = 'model_response_incomplete';
    case UnsupportedProviderOutcome = 'unsupported_provider_outcome';
    case SchemaRetry = 'schema_retry';
    case SemanticsRetry = 'semantics_retry';
    case InvalidSemantics = 'invalid_semantics';
    case SplitRequired = 'split_required';
    case WireMismatch = 'wire_mismatch';
    case PolicyReview = 'policy_review';
    case AlreadyClaimed = 'already_claimed';
    case Configuration = 'configuration';
    case AccountBalanceExhausted = 'account_balance_exhausted';
    case ContextLengthExceeded = 'context_length_exceeded';
    case UploadInputRejected = 'upload_input_rejected';
    case InlinePdfMemoryLimit = 'inline_pdf_memory_limit';
    case UploadAttemptsExhausted = 'upload_attempts_exhausted';

    public function node(): FailureNode
    {
        return FailureNode::Llm;
    }

    public function recovery(): FailureRecovery
    {
        return match ($this) {
            self::ProviderUnavailable,
            self::ProviderUploadUnavailable,
            self::SchemaRetry,
            self::SemanticsRetry => FailureRecovery::Retry,

            self::ProviderBudget,
            self::TargetCooldown,
            self::NoRoute,
            self::RateLimit,
            self::CapacityWait => FailureRecovery::RetryAfterPause,

            self::ModelRefusal,
            self::ModelResponseIncomplete,
            self::ContextLengthExceeded,
            self::UploadInputRejected,
            self::InlinePdfMemoryLimit => FailureRecovery::Permanent,

            self::ProviderResultUnknown,
            self::AiResponseInvalid,
            self::UnsupportedProviderOutcome,
            self::InvalidSemantics,
            self::SplitRequired,
            self::WireMismatch,
            self::PolicyReview,
            self::AlreadyClaimed,
            self::Configuration,
            self::AccountBalanceExhausted,
            self::UploadAttemptsExhausted => FailureRecovery::Escalate,
        };
    }

    public static function fromProviderSendDenial(ProviderSendDenial $denial): ?self
    {
        return match ($denial) {
            ProviderSendDenial::Revoked,
            ProviderSendDenial::SliceExhausted,
            ProviderSendDenial::Paused,
            ProviderSendDenial::HandlerHold => null,

            ProviderSendDenial::Network => self::NoRoute,
            ProviderSendDenial::Financial => self::ProviderBudget,
            ProviderSendDenial::WireMismatch => self::WireMismatch,
            ProviderSendDenial::Unsupported => self::UnsupportedProviderOutcome,
            ProviderSendDenial::Dependency => self::ProviderUnavailable,
            ProviderSendDenial::RateLimit => self::RateLimit,
            ProviderSendDenial::CapacityWait => self::CapacityWait,
            ProviderSendDenial::TargetCooldown => self::TargetCooldown,
            ProviderSendDenial::PolicyReview => self::PolicyReview,
            ProviderSendDenial::AlreadyClaimed => self::AlreadyClaimed,
            ProviderSendDenial::Configuration => self::Configuration,
        };
    }

    public static function fromStructuredDisposition(StructuredDisposition $disposition, bool $willReask = false): ?self
    {
        return match ($disposition) {
            StructuredDisposition::Accepted => null,
            StructuredDisposition::InvalidSchema => $willReask ? self::SchemaRetry : self::AiResponseInvalid,
            StructuredDisposition::InvalidSemantics => $willReask ? self::SemanticsRetry : self::InvalidSemantics,
            StructuredDisposition::Incomplete => self::ModelResponseIncomplete,
            StructuredDisposition::Refusal => self::ModelRefusal,
            StructuredDisposition::Unsupported => self::UnsupportedProviderOutcome,
            StructuredDisposition::SplitRequired => self::SplitRequired,
        };
    }

    public static function fromOperationDeniedCode(string $message): ?self
    {
        return match (OperationDenialCode::tryFrom($message)) {
            OperationDenialCode::ConsumerSendAuthorityRevoked,
            OperationDenialCode::ConsumerAuthorityMissing,
            OperationDenialCode::SliceExhausted,
            OperationDenialCode::Paused,
            OperationDenialCode::HandlerHold => null,

            OperationDenialCode::ProviderBudget,
            OperationDenialCode::PricingOrPeriodExpired,
            OperationDenialCode::PricingOrReservationExpired => self::ProviderBudget,

            OperationDenialCode::NoRoute,
            OperationDenialCode::LlmAllRoutesExhausted => self::NoRoute,

            OperationDenialCode::RateLimit => self::RateLimit,

            OperationDenialCode::ProviderFailoverRetry,
            OperationDenialCode::AccountCooldown,
            OperationDenialCode::TargetCooldown => self::TargetCooldown,

            OperationDenialCode::CapacityWait,
            OperationDenialCode::PoolBusy,
            OperationDenialCode::ConcurrentJobLimit,
            OperationDenialCode::DirectBatchAccountLimitReached => self::CapacityWait,

            OperationDenialCode::ProviderSendNotSent,
            OperationDenialCode::ProviderUnavailable,
            OperationDenialCode::RouteUnavailable,
            OperationDenialCode::NoEligibleRoute,
            OperationDenialCode::NodeUnavailable,
            OperationDenialCode::ProviderFileProcessing => self::ProviderUnavailable,

            OperationDenialCode::ProviderUploadUnavailable => self::ProviderUploadUnavailable,

            OperationDenialCode::BillingGroupBalanceExhausted,
            OperationDenialCode::AccountBalanceExhausted,
            OperationDenialCode::AccountSpendLimitExceeded => self::AccountBalanceExhausted,

            OperationDenialCode::ContextLengthExceeded => self::ContextLengthExceeded,

            OperationDenialCode::ProviderResultUnknown,
            OperationDenialCode::InvalidReceiptCapture => self::ProviderResultUnknown,

            OperationDenialCode::AiResponseInvalid => self::AiResponseInvalid,
            OperationDenialCode::AgentHubUploadInputRejected, OperationDenialCode::DocumentQuality => self::UploadInputRejected,
            OperationDenialCode::InlinePdfMemoryLimit => self::InlinePdfMemoryLimit,
            OperationDenialCode::AgentHubUploadAccessDenied, OperationDenialCode::InvalidRecipeConfiguration => self::Configuration,
            OperationDenialCode::AgentHubUploadAttemptsExhausted => self::UploadAttemptsExhausted,

            OperationDenialCode::ProviderErrorReview,
            OperationDenialCode::MaxFailoverHopsReached,
            OperationDenialCode::PolicyReview,
            OperationDenialCode::PhysicalAttemptBudgetExhausted,
            OperationDenialCode::AccountUnknownHold,
            OperationDenialCode::AccountExposureHold,
            OperationDenialCode::AccountDisabled,
            OperationDenialCode::AccountUnavailableRemote,
            OperationDenialCode::AccountUnavailable,
            OperationDenialCode::TargetDisabled,
            OperationDenialCode::TargetUnavailableRemote,
            OperationDenialCode::MaxCostPerDocumentExceeded,
            OperationDenialCode::RepairBudgetExceeded => self::PolicyReview,

            default => null,
        };
    }

    public static function fromProcessReason(string $code): ?self
    {
        return match ($code) {
            DeferralReason::ProviderUnavailable->value => self::ProviderUnavailable,
            DeferralReason::ProviderUploadUnavailable->value => self::ProviderUploadUnavailable,
            DeferralReason::ProviderBudget->value => self::ProviderBudget,
            DeferralReason::TargetCooldown->value => self::TargetCooldown,
            BlockedReason::ProviderResultUnknown->value => self::ProviderResultUnknown,
            BlockedReason::AiResponseInvalid->value => self::AiResponseInvalid,
            BlockedReason::ModelRefusal->value => self::ModelRefusal,
            BlockedReason::ModelResponseIncomplete->value => self::ModelResponseIncomplete,
            BlockedReason::UnsupportedProviderOutcome->value => self::UnsupportedProviderOutcome,
            default => null,
        };
    }
}
