<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\DownloadTransportMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;

/** @phpstan-import-type AcquisitionSettings from DownloadHandler */
final readonly class DownloadFallback
{
    private const int MAX_VARNISH_EMPTY_RETRIES = 3;

    public function __construct(
        private ProcessClock $clock,
        private DesktopDownload $desktop,
    ) {}

    /**
     * @param  AcquisitionSettings  $settings
     */
    public function handleVarnishEmpty(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
        ?string $failedEgressId = null,
    ): StageOutcome {
        $excludedEgressIds = $progress->excludedEgressIds;
        if ($failedEgressId !== null && $failedEgressId !== '' && ! in_array($failedEgressId, $excludedEgressIds, true)) {
            $excludedEgressIds[] = $failedEgressId;
        }
        $nextRetries = $progress->varnishEmptyRetries + 1;
        $nextProgress = new DownloadProgress(
            httpWafFailures: $progress->httpWafFailures,
            varnishEmptyRetries: $nextRetries,
            desktopTaskId: $progress->desktopTaskId,
            excludedEgressIds: $excludedEgressIds,
            desktopUploadRetries: $progress->desktopUploadRetries,
            ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
        );
        $execution->checkpoint($nextProgress);

        if ($nextRetries <= self::MAX_VARNISH_EMPTY_RETRIES) {
            $delaySeconds = 2 ** ($nextRetries - 1);
            ProcessLog::deliveryWarning('download_deferred', [
                'stage' => 'download',
                'reason' => 'varnish_empty_200_ok',
                'retry' => $nextRetries,
                'delay_seconds' => $delaySeconds,
            ]);

            return new StageDeferred(
                DeferralReason::TargetCooldown,
                new RetryAt($this->clock->dbNow()->value->modify("+{$delaySeconds} seconds")),
            );
        }

        if ($settings['transportMode'] === DownloadTransportMode::HttpThenBrowserFallback) {
            return $this->desktop->escalateToBrowser($input, $plan, $nextProgress, $execution, $settings['routeProfileKey']);
        }

        ProcessLog::deliveryWarning('download_blocked', [
            'stage' => 'download',
            'reason' => 'empty_body_retries_exhausted',
            'http_status' => 200,
            'bytes' => 0,
        ]);

        return new StageBlocked(BlockedReason::PolicyReview);
    }

    /**
     * @param  AcquisitionSettings  $settings
     */
    public function handleAntibotChallenge(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
    ): StageDeferred {
        ProcessLog::deliveryWarning('download_deferred', [
            'stage' => 'download',
            'reason' => 'antibot_challenge_detected',
        ]);

        if ($settings['challengeImmediate'] && $settings['transportMode'] === DownloadTransportMode::HttpThenBrowserFallback) {
            return $this->desktop->escalateToBrowser($input, $plan, $progress, $execution, $settings['routeProfileKey']);
        }

        return new StageDeferred(
            DeferralReason::TargetCooldown,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    /**
     * @param  AcquisitionSettings  $settings
     */
    public function handleWafStatus(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        int $status,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
        ?RetryAt $minimumRetryAt = null,
    ): StageOutcome {
        $nextFailures = $progress->httpWafFailures + 1;
        $nextProgress = new DownloadProgress(
            httpWafFailures: $nextFailures,
            varnishEmptyRetries: $progress->varnishEmptyRetries,
            desktopTaskId: $progress->desktopTaskId,
            excludedEgressIds: $progress->excludedEgressIds,
            desktopUploadRetries: $progress->desktopUploadRetries,
            ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
        );
        $execution->checkpoint($nextProgress);

        if ($nextFailures >= $settings['maxHttpFailures']) {
            if ($settings['transportMode'] === DownloadTransportMode::HttpThenBrowserFallback) {
                return $this->desktop->escalateToBrowser($input, $plan, $nextProgress, $execution, $settings['routeProfileKey']);
            }

            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'waf_retries_exhausted',
                'http_status' => $status,
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        $delaySeconds = [30, 60, 120][min($nextFailures - 1, 2)];
        $retryAt = $this->clock->dbNow()->value->modify("+{$delaySeconds} seconds");
        if ($minimumRetryAt !== null && $minimumRetryAt->value > $retryAt) {
            $retryAt = $minimumRetryAt->value;
        }
        ProcessLog::deliveryWarning('download_deferred', [
            'stage' => 'download',
            'reason' => 'waf_rate_limited',
            'http_status' => $status,
            'waf_failures' => $nextFailures,
            'delay_seconds' => $delaySeconds,
        ]);

        return new StageDeferred(
            DeferralReason::TargetCooldown,
            new RetryAt($retryAt),
        );
    }
}
