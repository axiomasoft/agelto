<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadReservations;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use Illuminate\Support\Facades\Storage;

/** @phpstan-import-type AcquisitionSettings from DownloadHandler */
final readonly class DownloadTransportRecovery
{
    public function __construct(
        private FetchOutcomeBridge $bridge,
        private DownloadPolicy $policy,
        private DownloadFallback $fallback,
        private RangeDownload $ranges,
        private DownloadStreams $streams,
        private DownloadResponse $response,
        private DownloadContext $context,
    ) {}

    /**
     * @param  array<string, string>  $existing
     * @return array<string, string>
     */
    public function mergeSessionCookies(array $existing, ResponseEnvelope $response): array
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
     * @param  AcquisitionSettings  $settings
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
    public function handleTransportDeferred(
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
        $platform = $this->context->resolvePlanPlatform($input, $plan);
        if ($partial !== null && $partial->body instanceof BinaryBodyArtifact) {
            $partialBinary = $partial->body;
            $binary = $partialBinary;
            $sessionCookies = $this->mergeSessionCookies($sessionCookies, $partial);
            $setCookies = implode("\n", $partial->headers['set-cookie'] ?? []);

            if ($this->context->challengeResolver()->isChallengeResponse('', $setCookies !== '' ? $setCookies : null, $platform)
                || ($partial->status === 403 && $partialBinary->bytes > 0
                    && $this->context->challengeResolver()->isChallengeResponse($this->streams->peekHead($partialBinary, 16384), $setCookies !== '' ? $setCookies : null, $platform))) {
                return $this->fallback->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
            }

            if ($partialBinary->bytes > 0 && $partialBinary->bytes < $this->policy->maxBytes && $rangeRetries < RangeDownload::MAX_RANGE_RESUME_ATTEMPTS) {
                $encoding = $partial->header('Content-Encoding');
                $acceptRanges = strtolower(trim($partial->header('Accept-Ranges') ?? ''));
                $canRange = ($encoding === null || $encoding === 'identity') && $acceptRanges !== 'none';

                if ($canRange && $rangeOffset === null && $partial->status === 200 && $partial->header('Content-Range') === null) {
                    $length = $partial->header('Content-Length');
                    $expectedTotal = ($length !== null && ctype_digit($length)) ? (int) $length : null;
                    if (($expectedTotal === null || ($partialBinary->bytes < $expectedTotal && $expectedTotal <= $this->policy->maxBytes))) {
                        if (! $this->ranges->canResumeWithRange($plan, $partial)) {
                            $rangeOffset = null;
                            $rangeTotal = null;
                            $rangeEtag = null;
                            $rangeRetries++;
                            if (! $this->streams->removeBinary($partialBinary)) {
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
                            $this->streams->copyStream($chunkStream, $stagingStream, $execution);
                        } finally {
                            fclose($chunkStream);
                        }
                        $rangeOffset = $partialBinary->bytes;
                        $rangeTotal = $expectedTotal;
                        $rangeEtag = $this->ranges->strongEtag($partial->header('ETag'));
                        $rangeRetries++;
                        if (! $this->streams->removeBinary($partialBinary)) {
                            throw new ArtifactUnavailable('Cannot clean truncated response chunk.');
                        }
                        $binary = null;

                        return null;
                    }
                } elseif ($canRange && $rangeOffset !== null && $rangeOffset > 0 && is_resource($stagingStream) && $partial->status === 206) {
                    $resumeStep = $this->ranges->handleResumedChunk(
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
                        if (! $this->streams->removeBinary($partialBinary)) {
                            throw new ArtifactUnavailable('Cannot clean staged partial chunk.');
                        }
                        $binary = null;

                        return null;
                    }
                    if ($resumeStep === 'complete') {
                        return $this->response->finalizeStagedStream($head, $plan, $reservations, $partial, $stagingStream, $rangeTotal, $setCookies, $input, $progress, $execution, $settings, $published);
                    }
                    if ($resumeStep instanceof StageOutcome) {
                        return $resumeStep;
                    }
                }
            }

            if (! $this->streams->removeBinary($partialBinary)) {
                throw new ArtifactUnavailable('Cannot clean deferred response artifact.');
            }
            $binary = null;
        }

        if ($outcome->finalResponse !== null && $this->context->challengeResolver()->isChallengeHtml($outcome->finalResponse->body->utf8, $platform)) {
            return $this->fallback->handleAntibotChallenge($input, $plan, $progress, $execution, $settings);
        }

        $deferredStatus = $outcome->finalResponse !== null ? $outcome->finalResponse->status : $partialStatus;
        if ($outcome->reason === NetworkDeferralReason::RateLimit || in_array($deferredStatus, [403, 429, 434], true)) {
            $statusCode = $deferredStatus ?? 429;

            return $this->fallback->handleWafStatus($input, $plan, $statusCode, $progress, $execution, $settings, $outcome->retryAt);
        }

        return $this->bridge->failure(new FetchDeferred($outcome->reason, $outcome->retryAt));
    }
}
