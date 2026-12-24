<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DownloadTransportMode;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\DownloadStorageRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Document\Download\DesktopDownload;
use App\Services\Procurement\Document\Download\DownloadContext;
use App\Services\Procurement\Document\Download\DownloadFallback;
use App\Services\Procurement\Document\Download\DownloadResponse;
use App\Services\Procurement\Document\Download\DownloadStreams;
use App\Services\Procurement\Document\Download\DownloadTransportRecovery;
use App\Services\Procurement\Document\Download\RangeDownload;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/**
 * Source access ends at verified immutable bytes. Publication is exclusively WorkFinalizer's job.
 *
 * @phpstan-type AcquisitionSettings array{transportMode: ?DownloadTransportMode, maxHttpFailures: int, challengeImmediate: bool, routeProfileKey: string}
 */
final readonly class DownloadHandler implements StageHandler
{
    private DownloadContext $context;

    private DesktopDownload $desktop;

    private DownloadFallback $fallback;

    private DownloadStreams $streams;

    private RangeDownload $ranges;

    private DownloadResponse $response;

    private DownloadTransportRecovery $transport;

    /** @param AcquisitionSettings|null $acquisitionSettings */
    public function __construct(private DocumentAccessResolver $access, private PlatformOutbound $outbound,
        private DownloadStorageRepository $storage, private DocumentVersionRepository $versions,
        private BlobStore $blobs, private ArtifactGarbageCollector $gc, private FetchOutcomeBridge $bridge,
        private DownloadPolicy $policy, ProcessClock $clock,
        ?PlatformChallengeResolver $challenges = null,
        private ?array $acquisitionSettings = null,
    ) {
        $this->context = new DownloadContext($storage, $clock, $challenges);
        $this->desktop = new DesktopDownload($storage, $blobs, $policy, $clock, $this->context);
        $this->fallback = new DownloadFallback($clock, $this->desktop);
        $this->streams = new DownloadStreams;
        $this->ranges = new RangeDownload($policy, $this->streams, $this->context);
        $this->response = new DownloadResponse($blobs, $policy, $this->fallback, $this->streams, $this->context);
        $this->transport = new DownloadTransportRecovery(
            $bridge,
            $policy,
            $this->fallback,
            $this->ranges,
            $this->streams,
            $this->response,
            $this->context,
        );
    }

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
        $restore = ArtifactRepairRepository::restoreAuthorization($execution->lease()->workId->value, $execution->lease()->generation);
        $head = $this->versions->head($input->documentId);
        $localBytes = null;
        $metadata = null;
        if ($restore !== null && $execution->lease()->checkpoint === null && config('intel.ir.enabled') === true
            && $head->versionId !== null && $restore->blob->sizeBytes <= $this->policy->maxBytes
            && ($metadata = $this->versions->reversibleSource($head, $restore->blob)) !== null) {
            $sha = $restore->blob->hash->hex;
            $localBytes = app(DocumentIrProof::class)->recover($head->versionId, $sha, $sha);
            if ($localBytes === null) {
                return $this->context->defer(DeferralReason::StorageUnavailable);
            }
        }
        $plan = $this->access->resolve($input, $execution);
        if (! $plan instanceof DocumentFetchPlan) {
            return $this->bridge->failure($plan);
        }
        if ($plan->request->profile->maxEntityBytes > $this->policy->maxBytes) {
            throw new \LogicException('Document profile exceeds the reserved stream ceiling.');
        }

        if ($localBytes !== null && (($plan->expectedHash !== null && $plan->expectedHash != $restore->blob->hash)
            || ($plan->expectedBytes !== null && $plan->expectedBytes !== $restore->blob->sizeBytes)
            || $restore->blob->sizeBytes > $plan->request->profile->maxEntityBytes)) {
            $localBytes = null;
        }
        $rawProgress = $execution->lease()->checkpoint?->stageProgress;
        $progress = $rawProgress instanceof DownloadProgress ? $rawProgress : new DownloadProgress;
        $settings = $this->acquisitionSettings ?? DownloadContext::acquisitionSettings();

        $desktopOutcome = $this->desktop->handleDesktopTaskIfPresent($input, $head, $plan, $progress, $execution, $settings);
        if ($desktopOutcome !== null) {
            return $desktopOutcome;
        }

        if ($localBytes === null && $settings['transportMode'] === DownloadTransportMode::BrowserOnly) {
            return $this->desktop->escalateToBrowser($input, $plan, $progress, $execution, $settings['routeProfileKey']);
        }

        if ($settings['transportMode'] === DownloadTransportMode::HttpThenBrowserFallback && $progress->desktopTaskId !== null) {
            $pending = $this->desktop->awaitPendingDesktopTask($progress, $execution);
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
            return $this->context->defer(DeferralReason::StorageUnavailable);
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
            if ($localBytes !== null) {
                $stream = fopen('php://memory', 'w+b');
                if (! is_resource($stream) || fwrite($stream, $localBytes) !== $restore->blob->sizeBytes || ! rewind($stream)) {
                    throw new ArtifactUnavailable('IR source staging failed.');
                }
                $artifact = $this->blobs->put($reservations->durable, $stream, $reservations->temporary, $execution, cleanupTemporary: false);
                if ($artifact->hash != $restore->blob->hash || $artifact->sizeBytes !== $restore->blob->sizeBytes) {
                    throw new ArtifactUnavailable('IR source identity mismatch.');
                }
                $this->blobs->verifyExisting($artifact, $execution, restore: $restore);
                $published = true;

                return new StageSucceeded(new DownloadResult(
                    $head, $artifact, $metadata, accessDescriptorVersion: $plan->accessDescriptorVersion));
            }
            $initialSends = $this->storage->sends($execution->lease());
            $sendCeiling = $plan->request->sendLimit ?? $plan->request->maxAttempts() * ($plan->request->profile->redirects + 1);
            while (true) {
                $remaining = $sendCeiling - ($this->storage->sends($execution->lease()) - $initialSends);
                if ($remaining < 1) {
                    return $this->context->defer(DeferralReason::TargetCooldown);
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
                if (! app(DocumentBackpressure::class)->transferReady()) {
                    return $this->context->defer(DeferralReason::DependencyUnavailable);
                }
                $outcome = $this->outbound->execute($bounded, $execution, $payload);
                if ($outcome instanceof TransportDeferred) {
                    $deferredStep = $this->transport->handleTransportDeferred(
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
                $sessionCookies = $this->transport->mergeSessionCookies($sessionCookies, $response);
                $setCookies = implode("\n", $response->headers['set-cookie'] ?? []);
                $platform = $this->context->resolvePlanPlatform($input, $plan);

                if ($this->context->challengeResolver()->isChallengeResponse('', $setCookies !== '' ? $setCookies : null, $platform)) {
                    return $this->fallback->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
                }

                if ($response->status === 403 && $binary->bytes > 0) {
                    $peek = $this->streams->peekHead($binary, 16384);
                    if ($this->context->challengeResolver()->isChallengeResponse($peek, $setCookies !== '' ? $setCookies : null, $platform)) {
                        return $this->fallback->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
                    }
                }

                if (! $refreshed && in_array($response->status, [401, 403, 410], true)) {
                    if (! $this->streams->removeBinary($binary)) {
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
                                $this->ranges->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);
                            }
                            $plan = $resolved;
                            $refreshed = true;
                            $refreshedFrom403 = ($response->status === 403);

                            continue;
                        }
                    }
                    if ($response->status === 403 && ($resolved instanceof DocumentFetchPlan || ($resolved instanceof FetchBlocked && $resolved->reason === NetworkBlockedReason::PolicyReview))) {
                        return $this->fallback->handleWafStatus($input, $plan, 403, $progress, $execution, $settings);
                    }

                    return $this->bridge->failure($resolved);
                }

                if ($response->status === 200 && $binary->bytes === 0) {
                    return $this->fallback->handleVarnishEmpty($input, $plan, $progress, $execution, $settings, $outcome->egressId);
                }

                if (in_array($response->status, [429, 434], true) || ($response->status === 403 && ! $refreshedFrom403)) {
                    return $this->fallback->handleWafStatus($input, $plan, $response->status, $progress, $execution, $settings);
                }

                if (in_array($response->status, [500, 502, 503, 504], true)) {
                    ProcessLog::deliveryWarning('download_deferred', [
                        'stage' => 'download',
                        'reason' => 'transient_server_error',
                        'http_status' => $response->status,
                    ]);

                    return $this->context->defer(DeferralReason::TargetCooldown);
                }

                // A 416 cannot certify the staged prefix. A 200 carrying a range may itself be a fragment.
                if (($response->status === 416 && $rangeOffset !== null)
                    || ($response->status === 200 && $response->header('Content-Range') !== null)) {
                    if (is_resource($stagingStream)) {
                        $this->ranges->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);
                    }
                    if ($rangeRetries >= RangeDownload::MAX_RANGE_RESUME_ATTEMPTS) {
                        return $this->context->defer(DeferralReason::TargetCooldown);
                    }
                    if (! $this->streams->removeBinary($binary)) {
                        throw new ArtifactUnavailable('Cannot clean rejected range response.');
                    }
                    $binary = null;
                    $rangeRetries++;

                    continue;
                }

                if ($rangeOffset !== null && $rangeOffset > 0 && is_resource($stagingStream)) {
                    $resumeStep = $this->ranges->handleResumedChunk(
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
                        if (! $this->streams->removeBinary($binary)) {
                            throw new ArtifactUnavailable('Cannot clean staged partial chunk.');
                        }
                        $binary = null;

                        continue;
                    }
                    if ($resumeStep instanceof StageOutcome) {
                        return $resumeStep;
                    }
                    if ($resumeStep === 'complete') {
                        return $this->response->finalizeStagedStream($head, $plan, $reservations, $response, $stagingStream, $rangeTotal, $setCookies, $input, $progress, $execution, $settings, $published);
                    }
                    // 'full_200' falls through to standard 200 validation below.
                }

                $truncation = $this->ranges->checkFullResponseTruncation($response, $binary);
                if ($truncation === 'resume') {
                    if ($rangeRetries < RangeDownload::MAX_RANGE_RESUME_ATTEMPTS && $binary->bytes < $this->policy->maxBytes) {
                        $expectedTotal = (int) $response->header('Content-Length');
                        if ($expectedTotal <= $this->policy->maxBytes) {
                            if (! $this->ranges->canResumeWithRange($plan, $response)) {
                                $rangeOffset = null;
                                $rangeTotal = null;
                                $rangeEtag = null;
                                $rangeRetries++;
                                if (! $this->streams->removeBinary($binary)) {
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
                                $this->streams->copyStream($chunkStream, $stagingStream, $execution);
                            } finally {
                                fclose($chunkStream);
                            }
                            $rangeOffset = $binary->bytes;
                            $rangeTotal = $expectedTotal;
                            $rangeEtag = $this->ranges->strongEtag($response->header('ETag'));
                            $rangeRetries++;
                            if (! $this->streams->removeBinary($binary)) {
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

                    return $this->context->defer(DeferralReason::TargetCooldown);
                }

                $validationFailure = $this->response->validateResponse($plan, $response, $binary);
                if ($validationFailure !== null) {
                    return $validationFailure;
                }
                $stream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
                if (! is_resource($stream)) {
                    throw new ArtifactUnavailable('Downloaded stream unavailable.');
                }
                [$mime, $prefix] = $this->response->detectSafeMime($stream, $setCookies !== '' ? $setCookies : null, $input, $plan, $progress, $execution, $settings);
                if ($mime instanceof StageOutcome) {
                    return $mime;
                }

                return $this->response->persistVerifiedStream($head, $plan, $reservations, $response, $stream, $binary->bytes, $binary->artifact->sha256->hex, $mime, $prefix, $execution, $published);
            }
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return $this->context->defer(DeferralReason::StorageUnavailable);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_resource($stagingStream)) {
                fclose($stagingStream);
            }
            // A failed delete retains the temporary charge. An uncertain writer is never released.
            try {
                if ($binary === null || $this->streams->removeBinary($binary)) {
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
}
