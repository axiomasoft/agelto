<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadReservations;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\DownloadStorageRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\MimeDetector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** Source access ends at verified immutable bytes. Publication is exclusively WorkFinalizer's job. */
final readonly class DownloadHandler implements StageHandler
{
    private const int MAX_VARNISH_EMPTY_RETRIES = 3;

    private const int MAX_RANGE_RESUME_ATTEMPTS = 3;

    private const int MAX_DESKTOP_UPLOAD_RETRIES = 2;

    public function __construct(private DocumentAccessResolver $access, private PlatformOutbound $outbound,
        private DownloadStorageRepository $storage, private DocumentVersionRepository $versions,
        private BlobStore $blobs, private ArtifactGarbageCollector $gc, private FetchOutcomeBridge $bridge,
        private DownloadPolicy $policy, private ProcessClock $clock,
        private ?PlatformChallengeResolver $challenges = null) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        try {
            return $this->download($input, $execution);
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, $failure);
        }
    }

    private function download(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DownloadInput) {
            throw new \InvalidArgumentException('Download input required.');
        }
        $execution->tick();
        ArtifactRepairRepository::restoreAuthorization($execution->lease()->workId->value, $execution->lease()->generation);
        $head = $this->versions->head($input->documentId);
        $plan = $this->access->resolve($input, $execution);
        if (! $plan instanceof DocumentFetchPlan) {
            return $this->bridge->failure($plan);
        }
        if ($plan->request->profile->maxEntityBytes > $this->policy->maxBytes) {
            throw new \LogicException('Document profile exceeds the reserved stream ceiling.');
        }

        $rawProgress = $execution->lease()->checkpoint?->stageProgress;
        $progress = $rawProgress instanceof DownloadProgress ? $rawProgress : new DownloadProgress;
        $settings = $this->acquisitionSettings();

        $desktopOutcome = $this->handleDesktopTaskIfPresent($input, $head, $plan, $progress, $execution, $settings);
        if ($desktopOutcome !== null) {
            return $desktopOutcome;
        }

        if ($settings['transportMode'] === 'browser_only') {
            return $this->escalateToBrowser($input, $plan, $progress, $execution, $settings['routeProfileKey']);
        }

        if ($settings['transportMode'] === 'http_then_browser_fallback' && $progress->desktopTaskId !== null) {
            $pending = $this->awaitPendingDesktopTask($progress, $execution);
            if ($pending !== null) {
                return $pending;
            }
            $progress = new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                desktopTaskId: null,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: $progress->desktopUploadRetries,
                ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
            );
            $execution->checkpoint($progress);
        }

        $reservations = $this->storage->reserve($execution->lease());
        if ($reservations instanceof StageBlocked) {
            return $reservations;
        }
        if ($reservations === null) {
            return $this->defer(DeferralReason::StorageUnavailable);
        }
        $binary = null;
        $stream = null;
        $stagingStream = null;
        $published = false;
        $refreshed = false;
        $refreshedFrom403 = false;
        $rangeOffset = null;
        $rangeTotal = null;
        $rangeEtag = null;
        $rangeRetries = 0;
        $sessionCookies = [];
        $usedRequestIds = [];

        try {
            $initialSends = $this->storage->sends($execution->lease());
            $sendCeiling = $plan->request->sendLimit ?? $plan->request->maxAttempts() * ($plan->request->profile->redirects + 1);
            while (true) {
                $remaining = $sendCeiling - ($this->storage->sends($execution->lease()) - $initialSends);
                if ($remaining < 1) {
                    return $this->defer(DeferralReason::TargetCooldown);
                }
                $request = $plan->request;
                $physicalRequestId = isset($usedRequestIds[$request->physicalRequestId->value])
                    ? ProcessUuid::random()
                    : $request->physicalRequestId;
                $usedRequestIds[$physicalRequestId->value] = true;
                $bounded = new OutboundRequestPlan($physicalRequestId, $request->targetId, $request->method, $request->url,
                    $request->profile, $request->trafficClass, $request->idempotency, $request->bodyHash,
                    min($remaining, $request->sendLimit ?? $remaining), $request->adapterClaim, $progress->excludedEgressIds);
                $payload = $this->buildRequestPayload($plan, $rangeOffset, $rangeEtag, $sessionCookies);
                $outcome = $this->outbound->execute($bounded, $execution, $payload);
                if ($outcome instanceof TransportDeferred) {
                    $deferredStep = $this->handleTransportDeferred(
                        $outcome,
                        $head,
                        $input,
                        $plan,
                        $reservations,
                        $progress,
                        $execution,
                        $settings,
                        $binary,
                        $stagingStream,
                        $rangeOffset,
                        $rangeTotal,
                        $rangeEtag,
                        $rangeRetries,
                        $sessionCookies,
                        $published,
                    );
                    if ($deferredStep === null) {
                        continue;
                    }

                    return $deferredStep;
                }
                if ($outcome instanceof TransportBlocked) {
                    return $this->bridge->failure(new FetchBlocked($outcome->reason));
                }
                if (! $outcome instanceof TransportSucceeded || ! $outcome->response->body instanceof BinaryBodyArtifact) {
                    throw new \LogicException('Download requires bounded binary transport.');
                }
                $binary = $outcome->response->body;
                $response = $outcome->response;
                $sessionCookies = $this->mergeSessionCookies($sessionCookies, $response);
                $setCookies = implode("\n", $response->headers['set-cookie'] ?? []);
                $platform = $this->resolvePlanPlatform($input, $plan);

                if ($this->challengeResolver()->isChallengeResponse('', $setCookies !== '' ? $setCookies : null, $platform)) {
                    return $this->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
                }

                if ($response->status === 403 && $binary->bytes > 0) {
                    $peek = $this->peekHead($binary, 16384);
                    if ($this->challengeResolver()->isChallengeResponse($peek, $setCookies !== '' ? $setCookies : null, $platform)) {
                        return $this->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
                    }
                }

                if (! $refreshed && in_array($response->status, [401, 403, 410], true)) {
                    if (! $this->removeBinary($binary)) {
                        throw new ArtifactUnavailable('Cannot clean expired reference response.');
                    }
                    $binary = null;
                    $resolved = $this->access->resolve($input, $execution, refresh: true);
                    if ($resolved instanceof DocumentFetchPlan) {
                        if ($resolved->request->profile != $plan->request->profile) {
                            throw new \LogicException('Signed reference refresh cannot change the download resource policy.');
                        }
                        if ($response->status !== 403 || $resolved->request->url->reveal() !== $plan->request->url->reveal()) {
                            if ($resolved->accessDescriptorVersion !== $plan->accessDescriptorVersion && is_resource($stagingStream)) {
                                $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);
                            }
                            $plan = $resolved;
                            $refreshed = true;
                            $refreshedFrom403 = ($response->status === 403);

                            continue;
                        }
                    }
                    if ($response->status === 403 && ($resolved instanceof DocumentFetchPlan || ($resolved instanceof FetchBlocked && $resolved->reason === NetworkBlockedReason::PolicyReview))) {
                        return $this->handleWafStatus($input, $plan, 403, $progress, $execution, $settings);
                    }

                    return $this->bridge->failure($resolved);
                }

                if ($response->status === 200 && $binary->bytes === 0) {
                    return $this->handleVarnishEmpty($input, $plan, $progress, $execution, $settings, $outcome->egressId);
                }

                if (in_array($response->status, [429, 434], true) || ($response->status === 403 && ! $refreshedFrom403)) {
                    return $this->handleWafStatus($input, $plan, $response->status, $progress, $execution, $settings);
                }

                if (in_array($response->status, [500, 502, 503, 504], true)) {
                    ProcessLog::deliveryWarning('download_deferred', [
                        'stage' => 'download',
                        'reason' => 'transient_server_error',
                        'http_status' => $response->status,
                    ]);

                    return $this->defer(DeferralReason::TargetCooldown);
                }

                // A 416 cannot certify the staged prefix. A 200 carrying a range may itself be a fragment.
                if (($response->status === 416 && $rangeOffset !== null)
                    || ($response->status === 200 && $response->header('Content-Range') !== null)) {
                    if (is_resource($stagingStream)) {
                        $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);
                    }
                    if ($rangeRetries >= self::MAX_RANGE_RESUME_ATTEMPTS) {
                        return $this->defer(DeferralReason::TargetCooldown);
                    }
                    if (! $this->removeBinary($binary)) {
                        throw new ArtifactUnavailable('Cannot clean rejected range response.');
                    }
                    $binary = null;
                    $rangeRetries++;

                    continue;
                }

                if ($rangeOffset !== null && $rangeOffset > 0 && is_resource($stagingStream)) {
                    $resumeStep = $this->handleResumedChunk(
                        $plan,
                        $response,
                        $binary,
                        $stagingStream,
                        $rangeOffset,
                        $rangeTotal,
                        $rangeEtag,
                        $rangeRetries,
                        $execution,
                    );
                    if ($resumeStep === 'continue') {
                        if (! $this->removeBinary($binary)) {
                            throw new ArtifactUnavailable('Cannot clean staged partial chunk.');
                        }
                        $binary = null;

                        continue;
                    }
                    if ($resumeStep instanceof StageOutcome) {
                        return $resumeStep;
                    }
                    if ($resumeStep === 'complete') {
                        return $this->finalizeStagedStream($head, $plan, $reservations, $response, $stagingStream, $rangeTotal, $setCookies, $input, $progress, $execution, $settings, $published);
                    }
                    // 'full_200' falls through to standard 200 validation below.
                }

                $truncation = $this->checkFullResponseTruncation($response, $binary);
                if ($truncation === 'resume') {
                    if ($rangeRetries < self::MAX_RANGE_RESUME_ATTEMPTS && $binary->bytes < $this->policy->maxBytes) {
                        $expectedTotal = (int) $response->header('Content-Length');
                        if ($expectedTotal <= $this->policy->maxBytes) {
                            if (! $this->canResumeWithRange($plan, $response)) {
                                $rangeOffset = null;
                                $rangeTotal = null;
                                $rangeEtag = null;
                                $rangeRetries++;
                                if (! $this->removeBinary($binary)) {
                                    throw new ArtifactUnavailable('Cannot clean truncated response chunk.');
                                }
                                $binary = null;

                                continue;
                            }
                            if (! is_resource($stagingStream)) {
                                $stagingStream = fopen('php://temp/maxmemory:2097152', 'r+b');
                                if (! is_resource($stagingStream)) {
                                    throw new ArtifactUnavailable('Cannot open download staging stream.');
                                }
                            } else {
                                ftruncate($stagingStream, 0);
                                rewind($stagingStream);
                            }
                            $chunkStream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
                            if (! is_resource($chunkStream)) {
                                throw new ArtifactUnavailable('Downloaded stream unavailable.');
                            }
                            try {
                                $this->copyStream($chunkStream, $stagingStream, $execution);
                            } finally {
                                fclose($chunkStream);
                            }
                            $rangeOffset = $binary->bytes;
                            $rangeTotal = $expectedTotal;
                            $rangeEtag = $this->strongEtag($response->header('ETag'));
                            $rangeRetries++;
                            if (! $this->removeBinary($binary)) {
                                throw new ArtifactUnavailable('Cannot clean truncated response chunk.');
                            }
                            $binary = null;

                            continue;
                        }
                    }

                    ProcessLog::deliveryWarning('download_deferred', [
                        'stage' => 'download',
                        'reason' => 'content_length_mismatch',
                        'bytes' => $binary->bytes,
                    ]);

                    return $this->defer(DeferralReason::TargetCooldown);
                }

                $validationFailure = $this->validateResponse($plan, $response, $binary);
                if ($validationFailure !== null) {
                    return $validationFailure;
                }
                $stream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
                if (! is_resource($stream)) {
                    throw new ArtifactUnavailable('Downloaded stream unavailable.');
                }
                [$mime, $prefix] = $this->detectSafeMime($stream, $setCookies !== '' ? $setCookies : null, $input, $plan, $progress, $execution, $settings);
                if ($mime instanceof StageOutcome) {
                    return $mime;
                }

                return $this->persistVerifiedStream($head, $plan, $reservations, $response, $stream, $binary->bytes, $binary->artifact->sha256->hex, $mime, $prefix, $execution, $published);
            }
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return $this->defer(DeferralReason::StorageUnavailable);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_resource($stagingStream)) {
                fclose($stagingStream);
            }
            // A failed delete retains the temporary charge. An uncertain writer is never released.
            try {
                if ($binary === null || $this->removeBinary($binary)) {
                    $this->gc->cleanup($reservations->temporary);
                }
            } catch (\Throwable $failure) {
                ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
            }
            if (! $published) {
                try {
                    $this->gc->cleanup($reservations->durable);
                } catch (\Throwable $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                }
            }
            // Successful staged original remains charged until guarded transfer or orphan GC.
        }
    }

    /**
     * @param  array<string, string>  $sessionCookies
     */
    private function buildRequestPayload(DocumentFetchPlan $plan, ?int $rangeOffset, ?string $rangeEtag, array $sessionCookies): HttpRequestPayload
    {
        $headers = [
            'user-agent' => config()->string('outbound.http.user_agent'),
            'accept' => '*/*',
        ];
        if ($plan->refererUrl !== null && $plan->refererUrl !== '') {
            $headers['referer'] = $plan->refererUrl;
        }
        if ($rangeOffset !== null && $rangeOffset > 0) {
            $headers['range'] = 'bytes='.$rangeOffset.'-';
            if ($rangeEtag !== null && $rangeEtag !== '') {
                $headers['if-range'] = $rangeEtag;
            }
        }
        if ($sessionCookies !== []) {
            $pairs = [];
            foreach ($sessionCookies as $name => $value) {
                $pairs[] = $name.'='.$value;
            }
            $headers['cookie'] = implode('; ', $pairs);
        }

        return new HttpRequestPayload(headers: $headers);
    }

    /**
     * @param  array<string, string>  $existing
     * @return array<string, string>
     */
    private function mergeSessionCookies(array $existing, ResponseEnvelope $response): array
    {
        foreach ($response->headers['set-cookie'] ?? [] as $line) {
            $cookiePart = explode(';', $line, 2)[0];
            $eqPos = strpos($cookiePart, '=');
            if ($eqPos === false || $eqPos === 0) {
                continue;
            }
            $name = trim(substr($cookiePart, 0, $eqPos));
            $value = trim(substr($cookiePart, $eqPos + 1));
            if ($name !== '' && preg_match('/[\r\n\x00]/', $name.$value) !== 1) {
                $existing[$name] = $value;
            }
        }

        return $existing;
    }

    /**
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     */
    private function handleVarnishEmpty(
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

        if ($settings['transportMode'] === 'http_then_browser_fallback') {
            return $this->escalateToBrowser($input, $plan, $nextProgress, $execution, $settings['routeProfileKey']);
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
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     */
    private function handleAntibotChallenge(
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

        if ($settings['challengeImmediate'] && $settings['transportMode'] === 'http_then_browser_fallback') {
            return $this->escalateToBrowser($input, $plan, $progress, $execution, $settings['routeProfileKey']);
        }

        return new StageDeferred(
            DeferralReason::TargetCooldown,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    /**
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     */
    private function handleWafStatus(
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
            if ($settings['transportMode'] === 'http_then_browser_fallback') {
                return $this->escalateToBrowser($input, $plan, $nextProgress, $execution, $settings['routeProfileKey']);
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

    private function awaitPendingDesktopTask(DownloadProgress $progress, ExecutionContext $execution): ?StageOutcome
    {
        $status = app(AgeltoBrowseHubTasks::class)->taskStatus(
            $progress->desktopTaskId,
            $execution->lease()->workId->value->value,
        );

        if (is_string($status)) {
            if (in_array($status, ['pending', 'leased', 'uploaded'], true)) {
                return new StageDeferred(
                    DeferralReason::WaitingRemoteJob,
                    new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
                );
            }

            return null;
        }

        // In unit tests without a persisted prc_process_work row, preserve the checkpointed handoff.
        if (! $this->storage->workExists($execution->lease()->workId->value->value)) {
            return new StageDeferred(
                DeferralReason::WaitingRemoteJob,
                new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
            );
        }

        return null;
    }

    /** @param array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string} $settings */
    private function handleDesktopTaskIfPresent(
        DownloadInput $input,
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
    ): ?StageOutcome {
        $workId = $execution->lease()->workId->value->value;
        $task = app(AgeltoBrowseHubTasks::class)->latestTaskForWork($workId);

        if ($task === null) {
            return null;
        }

        $status = $task->string('status');
        $taskId = $task->string('id');
        // A task can outlive the signed URL that was current when it was queued.
        // Legacy tasks lack the counter. Only the initial, matching URL is unambiguous.
        $version = $task->nullableString('descriptor_version');
        if ($plan->accessDescriptorVersion !== null && $status !== 'leased'
            && ($version !== null
                ? $version !== (string) $plan->accessDescriptorVersion
                : $plan->accessDescriptorVersion !== 1 || $task->string('source_url') !== $plan->request->url->reveal())) {
            if ($status !== 'failed' && ! app(AgeltoBrowseHubTasks::class)->retireChangedDocumentTask(
                $taskId, $input->documentId, $execution->lease(),
            )) {
                return $this->defer(DeferralReason::WaitingRemoteJob);
            }

            return $this->escalateToBrowser($input, $plan, new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: $progress->desktopUploadRetries,
                ignoredFailedDesktopTaskId: $taskId,
            ), $execution, $task->nullableString('route_profile_key') ?? $settings['routeProfileKey']);
        }
        if ($status === 'uploaded') {
            return $this->consumeDesktopUploadedTask($input, $head, $plan, $progress, $task, $execution, $settings);
        }

        if (in_array($status, ['pending', 'leased'], true)) {
            if ($progress->desktopTaskId !== $taskId) {
                $execution->checkpoint(new DownloadProgress(
                    httpWafFailures: $progress->httpWafFailures,
                    varnishEmptyRetries: $progress->varnishEmptyRetries,
                    desktopTaskId: $taskId,
                    excludedEgressIds: $progress->excludedEgressIds,
                    desktopUploadRetries: $progress->desktopUploadRetries,
                    ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
                ));
            }

            return new StageDeferred(
                DeferralReason::WaitingRemoteJob,
                new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
            );
        }

        if ($status === 'failed') {
            if ($progress->ignoredFailedDesktopTaskId === $taskId) {
                return null;
            }

            $execution->checkpoint(new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                desktopTaskId: null,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: 0,
                ignoredFailedDesktopTaskId: $taskId,
            ));

            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'desktop_download_failed',
                'error_code' => $task->nullableString('error_code') ?? 'unknown',
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        return null;
    }

    /** @param array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string} $settings */
    private function consumeDesktopUploadedTask(
        DownloadInput $input,
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        LedgerRow $task,
        ExecutionContext $execution,
        array $settings,
    ): StageOutcome {
        $blobId = $task->nullableString('uploaded_blob_id');
        if ($blobId === null) {
            return $this->defer(DeferralReason::StorageUnavailable);
        }

        $blob = $this->storage->availableBlob($blobId);
        if ($blob === null) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, new ArtifactUnavailable('Desktop uploaded blob missing.'));

            return $this->defer(DeferralReason::StorageUnavailable);
        }

        $taskId = $task->string('id');
        $routeProfileKey = $task->nullableString('route_profile_key') ?? $settings['routeProfileKey'];
        $recordedSize = $task->nullableInt('uploaded_size_bytes');
        $recordedSha = $task->nullableString('uploaded_sha256_hex');
        if (
            $recordedSize === null
            || $recordedSha === null
            || $blob->sizeBytes !== $recordedSize
            || $blob->hash->hex !== $recordedSha
            || $blob->sizeBytes < 1
            || $blob->sizeBytes > $this->policy->maxBytes
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'uploaded_blob_integrity_mismatch',
                'Uploaded blob metadata disagreed with task record or policy max_bytes.',
            );
        }

        if (
            ($plan->expectedBytes !== null && $plan->expectedBytes !== $blob->sizeBytes)
            || ($plan->expectedHash !== null && $plan->expectedHash->hex !== $blob->hash->hex)
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'expected_digest_or_size_mismatch',
                'Uploaded blob disagreed with fetch plan expected size or SHA-256.',
            );
        }

        try {
            $prefix = $this->blobs->verifyBlobReference($blob, $execution);
        } catch (BlobIntegrityMismatchException $mismatch) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'stored_blob_integrity_mismatch',
                $mismatch->getMessage(),
            );
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return $this->defer(DeferralReason::StorageUnavailable);
        }

        $platform = $this->resolvePlanPlatform($input, $plan);
        $mime = MimeDetector::of($prefix);
        if (
            in_array($mime, ['text/html', 'application/xhtml+xml'], true)
            || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix) === 1
            || $this->challengeResolver()->isChallengeHtml($prefix, $platform)
            || $this->challengeResolver()->isTransientErrorHtml($prefix, $platform)
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'antibot_or_html_payload',
                'Uploaded blob failed HTML/antibot challenge content inspection.',
            );
        }

        $resolvedFilename = $this->sanitizeFilename($task->nullableString('uploaded_filename') ?? $plan->filename) ?? 'document';
        $detectedExtension = DocumentExtensionDetector::fromContent($mime, $prefix, $resolvedFilename);

        $lease = $execution->lease();
        $artifact = new VerifiedArtifact(
            reservation: new StorageReservationRequest(
                id: $blob->id,
                domainId: $blob->domainId,
                ownerToken: $lease->token,
                generation: $lease->generation,
                byteUpperBound: max(1, $blob->sizeBytes),
                phase: StoragePhase::Download,
                disk: $blob->disk,
                workId: $lease->workId->value,
                attemptId: $lease->attemptId,
            ),
            hash: $blob->hash,
            sizeBytes: $blob->sizeBytes,
        );

        return new StageSucceeded(new DownloadResult(
            head: $head,
            artifact: $artifact,
            metadata: new SourceDocumentMetadata(
                filename: $resolvedFilename,
                mime: $mime,
                etag: null,
                lastModified: null,
                detectedExtension: $detectedExtension,
            ),
            preCataloguedBlob: $blob,
            accessDescriptorVersion: $plan->accessDescriptorVersion,
        ));
    }

    private function rejectUploadedDesktopTask(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        string $taskId,
        string $routeProfileKey,
        string $errorCode,
        string $detail,
    ): StageOutcome {
        app(AgeltoBrowseHubTasks::class)->markUploadedRejected($taskId, $errorCode, $detail);

        $nextRetries = $progress->desktopUploadRetries + 1;
        if ($nextRetries > self::MAX_DESKTOP_UPLOAD_RETRIES) {
            $execution->checkpoint(new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                desktopTaskId: null,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: 0,
                ignoredFailedDesktopTaskId: $taskId,
            ));

            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'desktop_upload_rejected_retries_exhausted',
                'error_code' => $errorCode,
                'retries' => $progress->desktopUploadRetries,
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        $retryTaskId = $this->enqueueDesktopTask(
            $input,
            $plan,
            $execution,
            $routeProfileKey,
            (string) Str::uuid(),
        );

        $execution->checkpoint(new DownloadProgress(
            httpWafFailures: $progress->httpWafFailures,
            varnishEmptyRetries: $progress->varnishEmptyRetries,
            desktopTaskId: $retryTaskId,
            excludedEgressIds: $progress->excludedEgressIds,
            desktopUploadRetries: $nextRetries,
            ignoredFailedDesktopTaskId: $taskId,
        ));

        ProcessLog::deliveryWarning('download_deferred', [
            'stage' => 'download',
            'reason' => 'desktop_upload_rejected_retrying',
            'error_code' => $errorCode,
            'retry' => $nextRetries,
        ]);

        return new StageDeferred(
            DeferralReason::WaitingRemoteJob,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    /**
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     * @param  resource|null  $stagingStream
     * @param  array<string, string>  $sessionCookies
     *
     * @param-out BinaryBodyArtifact|null  $binary
     * @param-out resource|null  $stagingStream
     * @param-out int|null  $rangeOffset
     * @param-out int|null  $rangeTotal
     * @param-out string|null  $rangeEtag
     * @param-out array<string, string>  $sessionCookies
     */
    private function handleTransportDeferred(
        TransportDeferred $outcome,
        DocumentHead $head,
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadReservations $reservations,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
        ?BinaryBodyArtifact &$binary,
        &$stagingStream,
        ?int &$rangeOffset,
        ?int &$rangeTotal,
        ?string &$rangeEtag,
        int &$rangeRetries,
        array &$sessionCookies,
        bool &$published,
    ): ?StageOutcome {
        $partial = $outcome->partialResponse;
        $partialStatus = $partial?->status;
        $platform = $this->resolvePlanPlatform($input, $plan);
        if ($partial !== null && $partial->body instanceof BinaryBodyArtifact) {
            $partialBinary = $partial->body;
            $binary = $partialBinary;
            $sessionCookies = $this->mergeSessionCookies($sessionCookies, $partial);
            $setCookies = implode("\n", $partial->headers['set-cookie'] ?? []);

            if ($this->challengeResolver()->isChallengeResponse('', $setCookies !== '' ? $setCookies : null, $platform)
                || ($partial->status === 403 && $partialBinary->bytes > 0
                    && $this->challengeResolver()->isChallengeResponse($this->peekHead($partialBinary, 16384), $setCookies !== '' ? $setCookies : null, $platform))) {
                return $this->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
            }

            if ($partialBinary->bytes > 0 && $partialBinary->bytes < $this->policy->maxBytes && $rangeRetries < self::MAX_RANGE_RESUME_ATTEMPTS) {
                $encoding = $partial->header('Content-Encoding');
                $acceptRanges = strtolower(trim($partial->header('Accept-Ranges') ?? ''));
                $canRange = ($encoding === null || $encoding === 'identity') && $acceptRanges !== 'none';

                if ($canRange && $rangeOffset === null && $partial->status === 200 && $partial->header('Content-Range') === null) {
                    $length = $partial->header('Content-Length');
                    $expectedTotal = ($length !== null && ctype_digit($length)) ? (int) $length : null;
                    if (($expectedTotal === null || ($partialBinary->bytes < $expectedTotal && $expectedTotal <= $this->policy->maxBytes))) {
                        if (! $this->canResumeWithRange($plan, $partial)) {
                            $rangeOffset = null;
                            $rangeTotal = null;
                            $rangeEtag = null;
                            $rangeRetries++;
                            if (! $this->removeBinary($partialBinary)) {
                                throw new ArtifactUnavailable('Cannot clean truncated response chunk.');
                            }
                            $binary = null;

                            return null;
                        }
                        if (! is_resource($stagingStream)) {
                            $openedStream = fopen('php://temp/maxmemory:2097152', 'r+b');
                            if (! is_resource($openedStream)) {
                                throw new ArtifactUnavailable('Cannot open download staging stream.');
                            }
                            $stagingStream = $openedStream;
                        } else {
                            ftruncate($stagingStream, 0);
                            rewind($stagingStream);
                        }
                        $chunkStream = Storage::disk($partialBinary->artifact->disk)->readStream($partialBinary->artifact->key);
                        if (! is_resource($chunkStream)) {
                            throw new ArtifactUnavailable('Downloaded stream unavailable.');
                        }
                        try {
                            $this->copyStream($chunkStream, $stagingStream, $execution);
                        } finally {
                            fclose($chunkStream);
                        }
                        $rangeOffset = $partialBinary->bytes;
                        $rangeTotal = $expectedTotal;
                        $rangeEtag = $this->strongEtag($partial->header('ETag'));
                        $rangeRetries++;
                        if (! $this->removeBinary($partialBinary)) {
                            throw new ArtifactUnavailable('Cannot clean truncated response chunk.');
                        }
                        $binary = null;

                        return null;
                    }
                } elseif ($canRange && $rangeOffset !== null && $rangeOffset > 0 && is_resource($stagingStream) && $partial->status === 206) {
                    $resumeStep = $this->handleResumedChunk(
                        $plan,
                        $partial,
                        $partialBinary,
                        $stagingStream,
                        $rangeOffset,
                        $rangeTotal,
                        $rangeEtag,
                        $rangeRetries,
                        $execution,
                        interrupted: true,
                    );
                    if ($resumeStep === 'continue') {
                        if (! $this->removeBinary($partialBinary)) {
                            throw new ArtifactUnavailable('Cannot clean staged partial chunk.');
                        }
                        $binary = null;

                        return null;
                    }
                    if ($resumeStep === 'complete') {
                        return $this->finalizeStagedStream($head, $plan, $reservations, $partial, $stagingStream, $rangeTotal, $setCookies, $input, $progress, $execution, $settings, $published);
                    }
                    if ($resumeStep instanceof StageOutcome) {
                        return $resumeStep;
                    }
                }
            }

            if (! $this->removeBinary($partialBinary)) {
                throw new ArtifactUnavailable('Cannot clean deferred response artifact.');
            }
            $binary = null;
        }

        if ($outcome->finalResponse !== null && $this->challengeResolver()->isChallengeHtml($outcome->finalResponse->body->utf8, $platform)) {
            return $this->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
        }

        $deferredStatus = $outcome->finalResponse !== null ? $outcome->finalResponse->status : $partialStatus;
        if ($outcome->reason === NetworkDeferralReason::RateLimit || in_array($deferredStatus, [403, 429, 434], true)) {
            $statusCode = $deferredStatus ?? 429;

            return $this->handleWafStatus($input, $plan, $statusCode, $progress, $execution, $settings, $outcome->retryAt);
        }

        return $this->bridge->failure(new FetchDeferred($outcome->reason, $outcome->retryAt));
    }

    /**
     * @param  resource  $stagingStream
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     */
    private function finalizeStagedStream(
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadReservations $reservations,
        ResponseEnvelope $response,
        $stagingStream,
        ?int $rangeTotal,
        string $setCookies,
        DownloadInput $input,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
        bool &$published,
    ): StageOutcome {
        if (! is_int($rangeTotal)) {
            throw new ArtifactUnavailable('Partial download total size missing.');
        }
        $finalBytes = $rangeTotal;
        $finalHash = $this->hashStream($stagingStream);
        if (($plan->expectedBytes !== null && $plan->expectedBytes !== $finalBytes)
            || ($plan->expectedHash !== null && $plan->expectedHash->hex !== $finalHash)) {
            return new StageBlocked(BlockedReason::PolicyReview);
        }
        if (! @rewind($stagingStream)) {
            throw new ArtifactUnavailable('Staged stream cannot be rewound.');
        }
        [$mime, $prefix] = $this->detectSafeMime($stagingStream, $setCookies !== '' ? $setCookies : null, $input, $plan, $progress, $execution, $settings);
        if ($mime instanceof StageOutcome) {
            return $mime;
        }

        return $this->persistVerifiedStream($head, $plan, $reservations, $response, $stagingStream, $finalBytes, $finalHash, $mime, $prefix, $execution, $published);
    }

    private function escalateToBrowser(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        string $routeProfileKey,
    ): StageDeferred {
        $candidateTaskId = $progress->desktopTaskId !== null && $progress->desktopTaskId !== $progress->ignoredFailedDesktopTaskId
            ? $progress->desktopTaskId
            : (string) Str::uuid();
        $taskId = $this->enqueueDesktopTask($input, $plan, $execution, $routeProfileKey, $candidateTaskId);

        $execution->checkpoint(new DownloadProgress(
            httpWafFailures: $progress->httpWafFailures,
            varnishEmptyRetries: $progress->varnishEmptyRetries,
            desktopTaskId: $taskId,
            excludedEgressIds: $progress->excludedEgressIds,
            desktopUploadRetries: $progress->desktopUploadRetries,
            ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
        ));

        return new StageDeferred(
            DeferralReason::WaitingRemoteJob,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    private function enqueueDesktopTask(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        ExecutionContext $execution,
        string $routeProfileKey,
        string $taskId,
    ): string {
        $workId = $execution->lease()->workId->value->value;

        if ($this->storage->workExists($workId)) {
            $task = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
                workId: $execution->lease()->workId->value,
                documentId: $input->documentId,
                sourceUrl: $plan->request->url->reveal(),
                refererUrl: $plan->refererUrl,
                expectedFilename: $plan->filename,
                routeProfileKey: $routeProfileKey,
                maxBytes: $plan->request->profile->maxEntityBytes,
                taskId: $taskId,
                lease: $execution->lease(),
                accessDescriptorVersion: $plan->accessDescriptorVersion,
            );

            return $task->id;
        }

        return $taskId;
    }

    /**
     * @param  resource  $stagingStream
     *
     * @param-out int|null  $rangeOffset
     * @param-out int|null  $rangeTotal
     */
    private function handleResumedChunk(
        DocumentFetchPlan $plan,
        ResponseEnvelope $response,
        BinaryBodyArtifact $binary,
        $stagingStream,
        ?int &$rangeOffset,
        ?int &$rangeTotal,
        ?string &$rangeEtag,
        int &$rangeRetries,
        ExecutionContext $execution,
        bool $interrupted = false,
    ): string|StageOutcome {
        if ($response->status === 200) {
            $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

            return 'full_200';
        }

        if ($response->status !== 206 || $binary->bytes < 1 || $rangeOffset === null || $rangeOffset < 1) {
            $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

            return $this->defer(DeferralReason::TargetCooldown);
        }

        $encoding = $response->header('Content-Encoding');
        if ($encoding !== null && $encoding !== 'identity') {
            $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

            return $this->defer(DeferralReason::TargetCooldown);
        }

        if ($rangeEtag !== null) {
            $responseEtag = $response->header('ETag');
            $strongResponseEtag = $this->strongEtag($responseEtag);
            if ($strongResponseEtag !== $rangeEtag && ($responseEtag !== null || $plan->expectedHash === null)) {
                $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

                return $this->defer(DeferralReason::TargetCooldown);
            }
        }

        $resolvedTotal = $this->resolveResumedRangeTotal($plan, $response, $binary, $rangeOffset, $rangeTotal, $interrupted);
        if ($resolvedTotal === null) {
            $unverifiedRange = $response->header('Content-Range') === null
                && ($plan->expectedHash === null || ($rangeTotal === null && $plan->expectedBytes === null));
            $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);
            if ($unverifiedRange && $rangeRetries < self::MAX_RANGE_RESUME_ATTEMPTS) {
                // Новый GET без Range проходит через общий лимит отправок.
                $rangeRetries++;

                return 'continue';
            }

            return $this->defer(DeferralReason::TargetCooldown);
        }
        $rangeTotal = $resolvedTotal;

        $chunkStream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
        if (! is_resource($chunkStream)) {
            throw new ArtifactUnavailable('Partial download stream unavailable.');
        }
        try {
            $copied = $this->copyStream($chunkStream, $stagingStream, $execution);
        } finally {
            fclose($chunkStream);
        }
        if ($copied !== $binary->bytes) {
            throw new ArtifactUnavailable('Partial download chunk size mismatch.');
        }
        $rangeOffset += $copied;

        if ($rangeOffset < $rangeTotal) {
            if ($rangeRetries >= self::MAX_RANGE_RESUME_ATTEMPTS) {
                return $this->defer(DeferralReason::TargetCooldown);
            }
            $rangeRetries++;

            return 'continue';
        }

        return 'complete';
    }

    private function checkFullResponseTruncation(ResponseEnvelope $response, BinaryBodyArtifact $binary): ?string
    {
        if ($response->status !== 200 || $binary->bytes < 1) {
            return null;
        }
        $encoding = $response->header('Content-Encoding');
        if ($encoding !== null && $encoding !== 'identity') {
            return null;
        }
        $length = $response->header('Content-Length');
        if ($length === null || ! ctype_digit($length)) {
            return null;
        }
        $expectedTotal = (int) $length;
        if ($binary->bytes < $expectedTotal) {
            $acceptRanges = strtolower(trim($response->header('Accept-Ranges') ?? ''));

            return $acceptRanges !== 'none' ? 'resume' : null;
        }

        return null;
    }

    /**
     * @param  resource  $stagingStream
     *
     * @param-out null  $rangeOffset
     * @param-out null  $rangeTotal
     * @param-out null  $rangeEtag
     */
    private function resetRangeStaging($stagingStream, ?int &$rangeOffset, ?int &$rangeTotal, ?string &$rangeEtag): void
    {
        ftruncate($stagingStream, 0);
        rewind($stagingStream);
        $rangeOffset = null;
        $rangeTotal = null;
        $rangeEtag = null;
    }

    private function resolveResumedRangeTotal(
        DocumentFetchPlan $plan,
        ResponseEnvelope $response,
        BinaryBodyArtifact $binary,
        int $rangeOffset,
        ?int $rangeTotal,
        bool $interrupted,
    ): ?int {
        // Content-Length у 206 описывает только часть. Полную длину подтверждают
        // исходный 200, метаданные документа или Content-Range текущего ответа.
        $total = $rangeTotal ?? $plan->expectedBytes;
        $rawLength = $response->header('Content-Length');
        if ($rawLength !== null && ! ctype_digit($rawLength)) {
            return null;
        }
        $partLength = $rawLength === null ? null : (int) $rawLength;
        $rawContentRange = $response->header('Content-Range');
        // A strong ETag identifies a version, but cannot prove which bytes the server sent.
        if ($rawContentRange === null && $plan->expectedHash === null) {
            return null;
        }
        if ($rawContentRange !== null) {
            $contentRange = $this->parseContentRange($rawContentRange);
            if ($contentRange === null
                || $contentRange['start'] !== $rangeOffset
                || ($total !== null && $contentRange['total'] !== $total)
                || $contentRange['end'] < $rangeOffset
                || $contentRange['end'] >= $contentRange['total']) {
                return null;
            }
            $span = $contentRange['end'] - $rangeOffset + 1;
            if ($partLength !== null && $partLength !== $span) {
                return null;
            }
            $total = $contentRange['total'];
            $partLength = $span;
        }

        if ($total === null || $total > $this->policy->maxBytes
            || ($partLength ?? $binary->bytes) > $total - $rangeOffset
            || ($partLength !== null && ($binary->bytes > $partLength || (! $interrupted && $binary->bytes !== $partLength)))) {
            return null;
        }

        return $total;
    }

    private function canResumeWithRange(DocumentFetchPlan $plan, ResponseEnvelope $response): bool
    {
        return $this->strongEtag($response->header('ETag')) !== null || $plan->expectedHash !== null;
    }

    private function strongEtag(?string $etag): ?string
    {
        if ($etag === null) {
            return null;
        }
        $trimmed = trim($etag);
        if ($trimmed === '' || str_starts_with($trimmed, 'W/') || str_starts_with($trimmed, 'w/')) {
            return null;
        }

        return $trimmed;
    }

    /** @return array{start: int, end: int, total: int}|null */
    private function parseContentRange(?string $header): ?array
    {
        if ($header === null || preg_match('~^bytes\s+(\d+)-(\d+)/(\d+)$~i', trim($header), $m) !== 1) {
            return null;
        }

        return [
            'start' => (int) $m[1],
            'end' => (int) $m[2],
            'total' => (int) $m[3],
        ];
    }

    /**
     * @param  resource  $source
     * @param  resource  $destination
     */
    private function copyStream($source, $destination, ExecutionContext $execution): int
    {
        $total = 0;
        while (! feof($source)) {
            $execution->tick();
            $chunk = fread($source, 65536);
            if ($chunk === false) {
                throw new ArtifactUnavailable('Failed reading download chunk.');
            }
            if ($chunk === '') {
                continue;
            }
            if (fwrite($destination, $chunk) !== strlen($chunk)) {
                throw new ArtifactUnavailable('Failed writing staging chunk.');
            }
            $total += strlen($chunk);
        }

        return $total;
    }

    /** @param resource $stream */
    private function hashStream($stream): string
    {
        if (! @rewind($stream)) {
            throw new ArtifactUnavailable('Staging stream cannot be rewound.');
        }
        $ctx = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new ArtifactUnavailable('Failed hashing staging stream.');
            }
            if ($chunk !== '') {
                hash_update($ctx, $chunk);
            }
        }

        return hash_final($ctx);
    }

    /** @param int<1, max> $maxBytes */
    private function peekHead(BinaryBodyArtifact $binary, int $maxBytes = 16384): string
    {
        $stream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
        if (! is_resource($stream)) {
            return '';
        }
        try {
            $head = fread($stream, $maxBytes);

            return is_string($head) ? $head : '';
        } finally {
            fclose($stream);
        }
    }

    private function validateResponse(DocumentFetchPlan $plan, ResponseEnvelope $response, BinaryBodyArtifact $binary): ?StageOutcome
    {
        if ($response->status !== 200 || $binary->bytes < 1 || $binary->bytes > $this->policy->maxBytes) {
            $reason = $response->status !== 200 ? 'http_status_rejected' : ($binary->bytes < 1 ? 'empty_body' : 'max_bytes_exceeded');
            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => $reason,
                'http_status' => $response->status,
                'bytes' => $binary->bytes,
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }
        $length = $response->header('Content-Length');
        // Content-Length describes encoded transfer bytes when Content-Encoding is present.
        if (($response->header('Content-Encoding') === null || $response->header('Content-Encoding') === 'identity')
            && $length !== null && (! ctype_digit($length) || (int) $length !== $binary->bytes)) {
            ProcessLog::deliveryWarning('download_deferred', [
                'stage' => 'download',
                'reason' => 'content_length_mismatch',
                'bytes' => $binary->bytes,
            ]);

            return $this->defer(DeferralReason::TargetCooldown);
        }
        if (($plan->expectedBytes !== null && $plan->expectedBytes !== $binary->bytes)
            || ($plan->expectedHash !== null && $plan->expectedHash->hex !== $binary->artifact->sha256->hex)) {
            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => ($plan->expectedBytes !== null && $plan->expectedBytes !== $binary->bytes) ? 'expected_bytes_mismatch' : 'expected_hash_mismatch',
                'bytes' => $binary->bytes,
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        return null;
    }

    /**
     * @param  resource  $stream
     * @param  array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}  $settings
     * @return array{0: string|StageOutcome, 1: string}
     */
    private function detectSafeMime(
        $stream,
        ?string $setCookies,
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
    ): array {
        $prefix = fread($stream, 16384);
        if ($prefix === false) {
            throw new ArtifactUnavailable('Downloaded stream unreadable.');
        }
        if (! @rewind($stream)) {
            throw new ArtifactUnavailable('Downloaded stream cannot be rewound.');
        }
        $mime = MimeDetector::of($prefix);
        $platform = $this->resolvePlanPlatform($input, $plan);
        if (in_array($mime, ['text/html', 'application/xhtml+xml'], true) || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix)) {
            if ($this->challengeResolver()->isChallengeResponse($prefix, $setCookies, $platform)) {
                return [$this->handleAntibotChallenge($input, $plan, $progress, $execution, $settings), $prefix];
            }
            if ($this->challengeResolver()->isTransientErrorHtml($prefix, $platform)) {
                ProcessLog::deliveryWarning('download_deferred', [
                    'stage' => 'download',
                    'reason' => 'waf_or_transient_html_rejected',
                    'mime' => $mime,
                ]);

                return [$this->defer(DeferralReason::TargetCooldown), $prefix];
            }
            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'html_response_rejected',
                'mime' => $mime,
            ]);

            return [new StageBlocked(BlockedReason::PolicyReview), $prefix];
        }

        return [$mime, $prefix];
    }

    /** @param resource $stream */
    private function persistVerifiedStream(
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadReservations $reservations,
        ResponseEnvelope $response,
        $stream,
        int $expectedBytes,
        string $expectedSha256,
        string $mime,
        string $prefix,
        ExecutionContext $execution,
        bool &$published,
    ): StageSucceeded {
        $artifact = $this->blobs->put($reservations->durable, $stream, $reservations->temporary, $execution, cleanupTemporary: false);
        if ($artifact->sizeBytes !== $expectedBytes || $artifact->hash->hex !== $expectedSha256) {
            throw new ArtifactUnavailable('Transport artifact checksum or size mismatch.');
        }
        $restore = ArtifactRepairRepository::restoreAuthorization($execution->lease()->workId->value, $execution->lease()->generation);
        $this->blobs->verifyExisting($artifact, $execution, restore: $restore);
        $modified = $response->header('Last-Modified');
        $lastModified = $modified === null ? false : \DateTimeImmutable::createFromFormat(DATE_RFC7231, $modified);
        $resolvedFilename = $this->filename($plan->filename, $response->header('Content-Disposition'));
        $streamMeta = stream_get_meta_data($stream);
        $streamUri = is_string($streamMeta['uri'] ?? null) && $streamMeta['uri'] !== '' && is_file($streamMeta['uri'])
            ? $streamMeta['uri']
            : null;
        if ($streamMeta['seekable'] === true) {
            @rewind($stream);
        }
        $spoolPath = Storage::disk($reservations->temporary->disk)->path($reservations->temporary->objectKey());
        $localPath = $streamUri ?? (is_file($spoolPath) ? $spoolPath : null);
        $detectedExtension = DocumentExtensionDetector::fromContent(
            mime: $mime,
            contentHead: $prefix,
            filename: $resolvedFilename,
            localPath: $localPath,
            stream: $stream,
        );

        $published = true;

        return new StageSucceeded(new DownloadResult($head, $artifact, new SourceDocumentMetadata(
            $resolvedFilename, $mime,
            $response->header('ETag'), $lastModified === false ? null : $lastModified,
            detectedExtension: $detectedExtension), accessDescriptorVersion: $plan->accessDescriptorVersion));
    }

    private function filename(string $fallback, ?string $disposition): string
    {
        $safeFallback = $this->sanitizeFilename($fallback) ?? 'document';
        if ($disposition === null || $disposition === '') {
            return $safeFallback;
        }
        $raw = '';
        if (preg_match('/filename\*\s*=\s*(?:UTF-8|utf-8)\'[^\']*\'([^;\r\n]+)/i', $disposition, $m) === 1) {
            $raw = rawurldecode(trim($m[1], " \t\"'"));
        } elseif (preg_match('/filename\s*=\s*"([^"\r\n]+)"/i', $disposition, $m) === 1
            || preg_match('/filename\s*=\s*([^;\s\r\n]+)/i', $disposition, $m) === 1) {
            $raw = trim($m[1], " \t\"'");
            if (preg_match('/%[0-9A-Fa-f]{2}/', $raw) === 1) {
                $decoded = rawurldecode($raw);
                if (mb_check_encoding($decoded, 'UTF-8')) {
                    $raw = $decoded;
                }
            }
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
        }
        $candidate = $this->sanitizeFilename($raw);

        return $candidate !== null && pathinfo($candidate, PATHINFO_EXTENSION) !== ''
            ? $candidate : $safeFallback;
    }

    private function sanitizeFilename(string $raw): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($raw)) ?? '';
        $candidate = basename(str_replace('\\', '/', $cleaned));
        if ($candidate === '' || $candidate === '.' || $candidate === '..' || strlen($candidate) > 255 || ! mb_check_encoding($candidate, 'UTF-8')) {
            return null;
        }

        return $candidate;
    }

    private function removeBinary(BinaryBodyArtifact $body): bool
    {
        $disk = Storage::disk($body->artifact->disk);

        return $disk->delete($body->artifact->key) && ! $disk->exists($body->artifact->key);
    }

    private function defer(DeferralReason $reason): StageDeferred
    {
        return new StageDeferred($reason, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds')));
    }

    private function challengeResolver(): PlatformChallengeResolver
    {
        return $this->challenges ?? app(PlatformChallengeResolver::class);
    }

    private function resolvePlanPlatform(DownloadInput $input, DocumentFetchPlan $plan): ?PlatformCode
    {
        if ($plan->platform !== null) {
            return $plan->platform;
        }
        $code = $this->storage->platformCode($input->documentId);

        return $code !== null && $code !== '' ? new PlatformCode($code) : null;
    }

    /** @return array{transportMode: string, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string} */
    private function acquisitionSettings(): array
    {
        try {
            $settings = app(DocumentAcquisitionSettings::class);

            return [
                'transportMode' => $settings->eis_download_transport_mode,
                'maxHttpFailures' => $settings->eis_http_failures_before_browser_fallback,
                'challengeImmediate' => $settings->eis_anubis_immediate_browser_fallback,
                'routeProfileKey' => $settings->eis_download_route_profile,
            ];
        } catch (MissingSettings|QueryException) {
            // Fall back to safe defaults in isolated unit contexts without seeded settings.
        }

        return [
            'transportMode' => 'http_then_browser_fallback',
            'maxHttpFailures' => 3,
            'challengeImmediate' => true,
            'routeProfileKey' => config()->string('outbound.routing.default_profile', 'default'),
        ];
    }
}
