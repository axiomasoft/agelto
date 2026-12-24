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
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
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

    /**
     * @return array{outcome: string, error_code: string, error_summary: ?string}
     */
    public static function describeFailure(AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure): array
    {
        if ($failure instanceof AnalysisSendDenied) {
            $denial = $failure->claim->denial;
            $code = match ($denial) {
                ProviderSendDenial::Network => DeferralReason::NoRoute->value,
                ProviderSendDenial::Financial => DeferralReason::ProviderBudget->value,
                ProviderSendDenial::RateLimit => DeferralReason::RateLimit->value,
                ProviderSendDenial::CapacityWait => DeferralReason::CapacityWait->value,
                ProviderSendDenial::TargetCooldown => DeferralReason::TargetCooldown->value,
                ProviderSendDenial::Dependency => DeferralReason::ProviderUnavailable->value,
                ProviderSendDenial::SliceExhausted => OperationDenialCode::SliceExhausted->value,
                ProviderSendDenial::Paused => BlockedReason::Paused->value,
                ProviderSendDenial::HandlerHold => BlockedReason::HandlerHold->value,
                ProviderSendDenial::PolicyReview, ProviderSendDenial::AlreadyClaimed => BlockedReason::PolicyReview->value,
                ProviderSendDenial::Revoked => 'lease_lost',
                null => BlockedReason::InvalidRecipeConfiguration->value,
                default => $denial->value,
            };
            $outcome = match ($denial) {
                ProviderSendDenial::Network, ProviderSendDenial::Financial, ProviderSendDenial::RateLimit,
                ProviderSendDenial::CapacityWait,
                ProviderSendDenial::TargetCooldown,
                ProviderSendDenial::Dependency => AnalysisAttemptOutcome::Deferred->value,
                ProviderSendDenial::SliceExhausted => AnalysisAttemptOutcome::Partial->value,
                default => AnalysisAttemptOutcome::Blocked->value,
            };

            return [
                'outcome' => $outcome,
                'error_code' => $code,
                'error_summary' => 'Send gate rejected call ('.($denial->value ?? 'unknown').')',
            ];
        }

        if ($failure instanceof OutboundUnavailable) {
            if ($failure->outcome instanceof TransportDeferred) {
                return [
                    'outcome' => AnalysisAttemptOutcome::Deferred->value,
                    'error_code' => $failure->outcome->reason->value,
                    'error_summary' => 'Outbound transport deferred: '.$failure->outcome->reason->value,
                ];
            }

            $blockedCode = match ($failure->outcome->reason) {
                NetworkBlockedReason::AdapterHeld, NetworkBlockedReason::ConfigurationHold => BlockedReason::HandlerHold->value,
                default => $failure->outcome->reason->value,
            };

            return [
                'outcome' => AnalysisAttemptOutcome::Blocked->value,
                'error_code' => $blockedCode,
                'error_summary' => 'Outbound transport blocked: '.$failure->outcome->reason->value,
            ];
        }

        $msg = trim($failure->getMessage());
        $code = $msg !== '' ? $msg : 'operation_denied';
        $denial = OperationDenialCode::tryFrom($code);
        $deferredCodes = [
            OperationDenialCode::ProviderBudget, OperationDenialCode::PricingOrPeriodExpired, OperationDenialCode::PricingOrReservationExpired,
            OperationDenialCode::NoRoute,
            OperationDenialCode::LlmAllRoutesExhausted,
            OperationDenialCode::RateLimit,
            OperationDenialCode::AccountCooldown,
            OperationDenialCode::TargetCooldown,
            OperationDenialCode::CapacityWait,
            OperationDenialCode::PoolBusy,
            OperationDenialCode::ConcurrentJobLimit,
            OperationDenialCode::DirectBatchAccountLimitReached,
            OperationDenialCode::ProviderSendNotSent,
            OperationDenialCode::ProviderUnavailable,
            OperationDenialCode::RouteUnavailable,
            OperationDenialCode::NoEligibleRoute,
            OperationDenialCode::NodeUnavailable,
            OperationDenialCode::ProviderFileProcessing, OperationDenialCode::ProviderUploadUnavailable,
        ];
        $outcome = match (true) {
            $denial === OperationDenialCode::ProviderFailoverRetry => AnalysisAttemptOutcome::FailoverRetry->value,
            in_array($denial, $deferredCodes, true) => AnalysisAttemptOutcome::Deferred->value,
            $denial === OperationDenialCode::SliceExhausted => AnalysisAttemptOutcome::Partial->value,
            in_array($denial, [OperationDenialCode::ProviderResultUnknown, OperationDenialCode::InvalidReceiptCapture], true) => AnalysisAttemptOutcome::Unknown->value,
            default => AnalysisAttemptOutcome::Blocked->value,
        };

        return [
            'outcome' => $outcome,
            'error_code' => $code,
            'error_summary' => 'Operation denied: '.$code,
        ];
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

    public function deniedOutcome(OperationDenied $denied, StageCheckpoint $progress, string $sliceMissingPart = OperationDenialCode::SliceExhausted->value): StageOutcome
    {
        $denial = OperationDenialCode::tryFrom($denied->getMessage());
        if (in_array($denial, [OperationDenialCode::ConsumerSendAuthorityRevoked, OperationDenialCode::ConsumerAuthorityMissing], true)) {
            throw new LeaseLost('Provider send ownership revoked: '.$denied->getMessage());
        }
        $classified = LlmFailure::fromOperationDeniedCode($denied->getMessage());
        if ($classified !== null) {
            FailureClassifier::record($classified);
        }
        $reason = match ($denial) {
            OperationDenialCode::ProviderBudget,
            OperationDenialCode::PricingOrPeriodExpired,
            OperationDenialCode::PricingOrReservationExpired => DeferralReason::ProviderBudget,
            OperationDenialCode::NoRoute, OperationDenialCode::LlmAllRoutesExhausted => DeferralReason::NoRoute,
            OperationDenialCode::RateLimit => DeferralReason::RateLimit,
            OperationDenialCode::ProviderFailoverRetry,
            OperationDenialCode::AccountCooldown,
            OperationDenialCode::TargetCooldown => DeferralReason::TargetCooldown,
            OperationDenialCode::CapacityWait,
            OperationDenialCode::PoolBusy,
            OperationDenialCode::ConcurrentJobLimit,
            OperationDenialCode::DirectBatchAccountLimitReached => DeferralReason::CapacityWait,
            OperationDenialCode::ProviderSendNotSent,
            OperationDenialCode::ProviderUnavailable,
            OperationDenialCode::RouteUnavailable,
            OperationDenialCode::NoEligibleRoute,
            OperationDenialCode::NodeUnavailable,
            OperationDenialCode::ProviderFileProcessing => DeferralReason::ProviderUnavailable,
            OperationDenialCode::ProviderUploadUnavailable => DeferralReason::ProviderUploadUnavailable,
            default => null,
        };
        if ($reason !== null) {
            $delaySeconds = $denied->retryAfterSeconds !== null ? max(0, $denied->retryAfterSeconds) : 30;

            return new StageDeferred($reason, new RetryAt($this->clock->dbNow()->value->modify("+{$delaySeconds} seconds")));
        }
        if ($denial === OperationDenialCode::SliceExhausted) {
            return new StagePartial($progress, new MissingParts([$sliceMissingPart]));
        }

        $blocked = match ($denial) {
            OperationDenialCode::Paused => BlockedReason::Paused,
            OperationDenialCode::HandlerHold => BlockedReason::HandlerHold,
            OperationDenialCode::ContextLengthExceeded => BlockedReason::ModelResponseIncomplete,
            OperationDenialCode::ProviderResultUnknown, OperationDenialCode::InvalidReceiptCapture => BlockedReason::ProviderResultUnknown,
            OperationDenialCode::AiResponseInvalid => BlockedReason::AiResponseInvalid,
            OperationDenialCode::AgentHubUploadInputRejected,
            OperationDenialCode::InlinePdfMemoryLimit,
            OperationDenialCode::DocumentQuality => BlockedReason::DocumentQuality,
            OperationDenialCode::AgentHubUploadAccessDenied,
            OperationDenialCode::InvalidRecipeConfiguration => BlockedReason::InvalidRecipeConfiguration,
            OperationDenialCode::AgentHubUploadAttemptsExhausted,
            OperationDenialCode::ProviderErrorReview,
            OperationDenialCode::MaxFailoverHopsReached,
            OperationDenialCode::PolicyReview,
            OperationDenialCode::PhysicalAttemptBudgetExhausted, OperationDenialCode::AccountUnknownHold, OperationDenialCode::AccountExposureHold,
            OperationDenialCode::BillingGroupBalanceExhausted,
            OperationDenialCode::AccountBalanceExhausted,
            OperationDenialCode::AccountSpendLimitExceeded,
            OperationDenialCode::AccountDisabled, OperationDenialCode::AccountUnavailableRemote, OperationDenialCode::AccountUnavailable,
            OperationDenialCode::TargetDisabled, OperationDenialCode::TargetUnavailableRemote,
            OperationDenialCode::MaxCostPerDocumentExceeded, OperationDenialCode::RepairBudgetExceeded => BlockedReason::PolicyReview,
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
