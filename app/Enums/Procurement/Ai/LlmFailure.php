<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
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
        return match ($message) {
            'consumer_send_authority_revoked',
            'consumer_authority_missing',
            'slice_exhausted',
            'paused',
            'handler_hold' => null,

            'provider_budget',
            'pricing_or_period_expired',
            'pricing_or_reservation_expired' => self::ProviderBudget,

            'no_route',
            'llm_all_routes_exhausted' => self::NoRoute,

            'rate_limit' => self::RateLimit,

            'provider_failover_retry',
            'account_cooldown',
            'target_cooldown' => self::TargetCooldown,

            'capacity_wait',
            'pool_busy',
            'concurrent_job_limit',
            'direct_batch_account_limit_reached' => self::CapacityWait,

            'provider_send_not_sent',
            'provider_unavailable',
            'route_unavailable',
            'no_eligible_route',
            'node_unavailable',
            'provider_file_processing' => self::ProviderUnavailable,

            'provider_upload_unavailable' => self::ProviderUploadUnavailable,

            'billing_group_balance_exhausted',
            'account_balance_exhausted',
            'account_spend_limit_exceeded' => self::AccountBalanceExhausted,

            'context_length_exceeded' => self::ContextLengthExceeded,

            'provider_result_unknown',
            'invalid_receipt_capture' => self::ProviderResultUnknown,

            'ai_response_invalid' => self::AiResponseInvalid,
            'agenthub_upload_input_rejected', 'document_quality' => self::UploadInputRejected,
            'inline_pdf_memory_limit' => self::InlinePdfMemoryLimit,
            'agenthub_upload_access_denied', 'invalid_recipe_configuration' => self::Configuration,
            'agenthub_upload_attempts_exhausted' => self::UploadAttemptsExhausted,

            'provider_error_review',
            'max_failover_hops_reached',
            'policy_review',
            'physical_attempt_budget_exhausted',
            'account_unknown_hold',
            'account_exposure_hold',
            'account_disabled',
            'account_unavailable_remote',
            'account_unavailable',
            'target_disabled',
            'target_unavailable_remote',
            'max_cost_per_document_exceeded',
            'repair_budget_exceeded' => self::PolicyReview,

            default => null,
        };
    }

    public static function fromProcessReason(string $code): ?self
    {
        return match ($code) {
            'provider_unavailable' => self::ProviderUnavailable,
            'provider_upload_unavailable' => self::ProviderUploadUnavailable,
            'provider_budget' => self::ProviderBudget,
            'target_cooldown' => self::TargetCooldown,
            'provider_result_unknown' => self::ProviderResultUnknown,
            'ai_response_invalid' => self::AiResponseInvalid,
            'model_refusal' => self::ModelRefusal,
            'model_response_incomplete' => self::ModelResponseIncomplete,
            'unsupported_provider_outcome' => self::UnsupportedProviderOutcome,
            default => null,
        };
    }
}
