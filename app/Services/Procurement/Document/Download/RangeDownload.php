<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Services\Procurement\Document\DownloadPolicy;
use Illuminate\Support\Facades\Storage;

final readonly class RangeDownload
{
    public const int MAX_RANGE_RESUME_ATTEMPTS = 3;

    public function __construct(
        private DownloadPolicy $policy,
        private DownloadStreams $streams,
        private DownloadContext $context,
    ) {}

    /**
     * @param  resource  $stagingStream
     *
     * @param-out int|null  $rangeOffset
     * @param-out int|null  $rangeTotal
     */
    public function handleResumedChunk(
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

            return $this->context->defer(DeferralReason::TargetCooldown);
        }

        $encoding = $response->header('Content-Encoding');
        if ($encoding !== null && $encoding !== 'identity') {
            $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

            return $this->context->defer(DeferralReason::TargetCooldown);
        }

        if ($rangeEtag !== null) {
            $responseEtag = $response->header('ETag');
            $strongResponseEtag = $this->strongEtag($responseEtag);
            if ($strongResponseEtag !== $rangeEtag && ($responseEtag !== null || $plan->expectedHash === null)) {
                $this->resetRangeStaging($stagingStream, $rangeOffset, $rangeTotal, $rangeEtag);

                return $this->context->defer(DeferralReason::TargetCooldown);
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

            return $this->context->defer(DeferralReason::TargetCooldown);
        }
        $rangeTotal = $resolvedTotal;

        $chunkStream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
        if (! is_resource($chunkStream)) {
            throw new ArtifactUnavailable('Partial download stream unavailable.');
        }
        try {
            $copied = $this->streams->copyStream($chunkStream, $stagingStream, $execution);
        } finally {
            fclose($chunkStream);
        }
        if ($copied !== $binary->bytes) {
            throw new ArtifactUnavailable('Partial download chunk size mismatch.');
        }
        $rangeOffset += $copied;

        if ($rangeOffset < $rangeTotal) {
            if ($rangeRetries >= self::MAX_RANGE_RESUME_ATTEMPTS) {
                return $this->context->defer(DeferralReason::TargetCooldown);
            }
            $rangeRetries++;

            return 'continue';
        }

        return 'complete';
    }

    public function checkFullResponseTruncation(ResponseEnvelope $response, BinaryBodyArtifact $binary): ?string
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
    public function resetRangeStaging($stagingStream, ?int &$rangeOffset, ?int &$rangeTotal, ?string &$rangeEtag): void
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

    public function canResumeWithRange(DocumentFetchPlan $plan, ResponseEnvelope $response): bool
    {
        return $this->strongEtag($response->header('ETag')) !== null || $plan->expectedHash !== null;
    }

    public function strongEtag(?string $etag): ?string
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
}
