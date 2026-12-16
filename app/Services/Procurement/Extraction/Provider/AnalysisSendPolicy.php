<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;

/** Keep the gate's declared reason and retry instant; a slice return retains stage progress. */
final readonly class AnalysisSendPolicy
{
    public function __construct(private ProcessClock $clock) {}

    public function fromFailure(
        AgentHubPending|DirectBatchPending|AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure,
        StageCheckpoint $progress,
        string $sliceMissingPart = 'slice_exhausted',
    ): StageOutcome {
        return match (true) {
            $failure instanceof AgentHubPending, $failure instanceof DirectBatchPending => $failure->outcome,
            $failure instanceof AnalysisSendDenied => $this->outcome($failure, $progress),
            $failure instanceof OutboundUnavailable => $this->networkOutcome($failure->outcome),
            $failure instanceof OperationDenied => $this->deniedOutcome($failure, $progress, $sliceMissingPart),
        };
    }

    public function outcome(AnalysisSendDenied $denied, StageCheckpoint $progress): StageOutcome
    {
        if ($denied->claim->denial !== null && ($classified = LlmFailure::fromProviderSendDenial($denied->claim->denial)) !== null) {
            FailureClassifier::record($classified);
        }

        $reason = match ($denied->claim->denial) {
            ProviderSendDenial::Network => DeferralReason::NoRoute,
            ProviderSendDenial::Financial => DeferralReason::ProviderBudget,
            ProviderSendDenial::RateLimit => DeferralReason::RateLimit,
            ProviderSendDenial::CapacityWait => DeferralReason::CapacityWait,
            ProviderSendDenial::TargetCooldown => DeferralReason::TargetCooldown,
            ProviderSendDenial::Dependency => DeferralReason::ProviderUnavailable,
            default => null,
        };
        if ($reason !== null) {
            return new StageDeferred($reason, new RetryAt($denied->claim->retryAt ?? $this->clock->dbNow()->value->modify('+30 seconds')));
        }

        return match ($denied->claim->denial) {
            ProviderSendDenial::SliceExhausted => new StagePartial($progress, new MissingParts(['slice_exhausted'])),
            ProviderSendDenial::Paused => new StageBlocked(BlockedReason::Paused),
            ProviderSendDenial::HandlerHold => new StageBlocked(BlockedReason::HandlerHold),
            ProviderSendDenial::PolicyReview, ProviderSendDenial::AlreadyClaimed => new StageBlocked(BlockedReason::PolicyReview),
            ProviderSendDenial::Revoked => throw new LeaseLost('Provider send ownership revoked.'),
            default => $this->configurationBlocked($denied->claim->denial),
        };
    }

    private function configurationBlocked(?ProviderSendDenial $denial): StageBlocked
    {
        $classified = $denial !== null
            ? (LlmFailure::fromProviderSendDenial($denial) ?? LlmFailure::Configuration)
            : LlmFailure::Configuration;
        $meta = FailureClassifier::record($classified);

        ProcessLog::deliveryWarning('analysis_send_configuration_blocked', [
            'reason' => BlockedReason::InvalidRecipeConfiguration->value,
            'denial' => $denial?->value,
            'failure_code' => $meta['failure_code'],
            'failure_recovery' => $meta['failure_recovery'],
        ]);

        return new StageBlocked(BlockedReason::InvalidRecipeConfiguration);
    }

    public function deniedOutcome(OperationDenied $denied, StageCheckpoint $progress, string $sliceMissingPart = 'slice_exhausted'): StageOutcome
    {
        if (in_array($denied->getMessage(), ['consumer_send_authority_revoked', 'consumer_authority_missing'], true)) {
            throw new LeaseLost('Provider send ownership revoked: '.$denied->getMessage());
        }
        $classified = LlmFailure::fromOperationDeniedCode($denied->getMessage());
        if ($classified !== null) {
            FailureClassifier::record($classified);
        }
        $reason = match ($denied->getMessage()) {
            'provider_budget', 'pricing_or_period_expired', 'pricing_or_reservation_expired' => DeferralReason::ProviderBudget,
            'no_route', 'llm_all_routes_exhausted' => DeferralReason::NoRoute,
            'rate_limit' => DeferralReason::RateLimit,
            'provider_failover_retry', 'account_cooldown', 'target_cooldown' => DeferralReason::TargetCooldown,
            'capacity_wait', 'direct_batch_account_limit_reached' => DeferralReason::CapacityWait,
            'provider_send_not_sent', 'provider_unavailable', 'provider_file_processing' => DeferralReason::ProviderUnavailable,
            'provider_upload_unavailable' => DeferralReason::ProviderUploadUnavailable,
            default => null,
        };
        if ($reason !== null) {
            $delaySeconds = $denied->retryAfterSeconds !== null ? max(0, $denied->retryAfterSeconds) : 30;

            return new StageDeferred($reason, new RetryAt($this->clock->dbNow()->value->modify("+{$delaySeconds} seconds")));
        }
        if ($denied->getMessage() === 'slice_exhausted') {
            return new StagePartial($progress, new MissingParts([$sliceMissingPart]));
        }

        $blocked = match ($denied->getMessage()) {
            'paused', 'billing_group_balance_exhausted', 'account_balance_exhausted', 'account_spend_limit_exceeded' => BlockedReason::Paused,
            'handler_hold' => BlockedReason::HandlerHold,
            'context_length_exceeded' => BlockedReason::ModelResponseIncomplete,
            'provider_result_unknown', 'invalid_receipt_capture' => BlockedReason::ProviderResultUnknown,
            'ai_response_invalid' => BlockedReason::AiResponseInvalid,
            'agenthub_upload_input_rejected', 'inline_pdf_memory_limit' => BlockedReason::DocumentQuality,
            'agenthub_upload_access_denied' => BlockedReason::InvalidRecipeConfiguration,
            'agenthub_upload_attempts_exhausted', 'provider_error_review', 'max_failover_hops_reached', BlockedReason::PolicyReview->value,
            'physical_attempt_budget_exhausted', 'account_unknown_hold', 'account_exposure_hold',
            'max_cost_per_document_exceeded', 'repair_budget_exceeded' => BlockedReason::PolicyReview,
            default => BlockedReason::InvalidRecipeConfiguration,
        };
        $logClassified = $classified ?? ($blocked === BlockedReason::InvalidRecipeConfiguration ? LlmFailure::Configuration : null);
        $logMeta = $logClassified !== null ? FailureClassifier::record($logClassified) : null;
        $warningContext = [
            'reason' => $blocked->value,
            'denied_message' => $denied->getMessage(),
            'exception_file' => $denied->getFile(),
            'exception_line' => $denied->getLine(),
        ];
        if ($logMeta !== null) {
            $warningContext['failure_code'] = $logMeta['failure_code'];
            $warningContext['failure_recovery'] = $logMeta['failure_recovery'];
        }
        ProcessLog::deliveryWarning('analysis_send_blocked', $warningContext);

        return new StageBlocked($blocked);
    }

    public function networkOutcome(TransportDeferred|TransportBlocked $outcome): StageDeferred|StageBlocked
    {
        if ($outcome instanceof TransportDeferred) {
            $classified = match ($outcome->reason) {
                NetworkDeferralReason::NoRoute => LlmFailure::NoRoute,
                NetworkDeferralReason::RateLimit => LlmFailure::RateLimit,
                NetworkDeferralReason::CapacityWait => LlmFailure::CapacityWait,
                NetworkDeferralReason::TargetCooldown => LlmFailure::TargetCooldown,
                NetworkDeferralReason::DependencyUnavailable => LlmFailure::ProviderUnavailable,
                default => null,
            };
            if ($classified !== null) {
                FailureClassifier::record($classified);
            }

            return new StageDeferred(DeferralReason::from($outcome->reason->value), $outcome->retryAt);
        }

        $classified = match ($outcome->reason) {
            NetworkBlockedReason::PolicyReview, NetworkBlockedReason::UrlPolicyDenied => LlmFailure::PolicyReview,
            NetworkBlockedReason::TargetRetired, NetworkBlockedReason::CredentialHold => LlmFailure::Configuration,
            default => null,
        };
        if ($classified !== null) {
            FailureClassifier::record($classified);
        }

        return new StageBlocked(match ($outcome->reason) {
            NetworkBlockedReason::Paused => BlockedReason::Paused,
            NetworkBlockedReason::AdapterHeld, NetworkBlockedReason::ConfigurationHold => BlockedReason::HandlerHold,
            NetworkBlockedReason::OwnerLost => throw new LeaseLost('Provider send ownership revoked.'),
            NetworkBlockedReason::PolicyReview, NetworkBlockedReason::UrlPolicyDenied => BlockedReason::PolicyReview,
            NetworkBlockedReason::TargetRetired, NetworkBlockedReason::CredentialHold => BlockedReason::InvalidRecipeConfiguration,
        });
    }
}
