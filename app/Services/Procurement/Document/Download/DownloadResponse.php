<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadReservations;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Files\MimeDetector;
use Illuminate\Support\Facades\Storage;

/** @phpstan-import-type AcquisitionSettings from DownloadHandler */
final readonly class DownloadResponse
{
    public function __construct(
        private BlobStore $blobs,
        private DownloadPolicy $policy,
        private DownloadFallback $fallback,
        private DownloadStreams $streams,
        private DownloadContext $context,
    ) {}

    /**
     * @param  resource  $stagingStream
     * @param  AcquisitionSettings  $settings
     */
    public function finalizeStagedStream(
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
        $finalHash = $this->streams->hashStream($stagingStream);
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

    public function validateResponse(DocumentFetchPlan $plan, ResponseEnvelope $response, BinaryBodyArtifact $binary): ?StageOutcome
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

            return $this->context->defer(DeferralReason::TargetCooldown);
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
     * @param  AcquisitionSettings  $settings
     * @return array{0: string|StageOutcome, 1: string}
     */
    public function detectSafeMime(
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
        $platform = $this->context->resolvePlanPlatform($input, $plan);
        if (in_array($mime, ['text/html', 'application/xhtml+xml'], true) || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix)) {
            if ($this->context->challengeResolver()->isChallengeResponse($prefix, $setCookies, $platform)) {
                return [$this->fallback->handleAntibotChallenge($input, $plan, $progress, $execution, $settings), $prefix];
            }
            if ($this->context->challengeResolver()->isTransientErrorHtml($prefix, $platform)) {
                ProcessLog::deliveryWarning('download_deferred', [
                    'stage' => 'download',
                    'reason' => 'waf_or_transient_html_rejected',
                    'mime' => $mime,
                ]);

                return [$this->context->defer(DeferralReason::TargetCooldown), $prefix];
            }
            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'html_response_rejected',
                'mime' => $mime,
            ]);

            return [new StageBlocked(BlockedReason::PolicyReview), $prefix];
        }

        $filestoreError = FilestoreJsonErrorDetector::detect($prefix, $mime);
        if ($filestoreError !== null) {
            ProcessLog::deliveryWarning('download_deferred', [
                'stage' => 'download',
                'reason' => $filestoreError['reasonCode'],
                'mime' => $mime,
            ]);

            return [$this->context->defer(DeferralReason::TargetCooldown), $prefix];
        }

        return [$mime, $prefix];
    }

    /** @param resource $stream */
    public function persistVerifiedStream(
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
        $safeFallback = $this->context->sanitizeFilename($fallback) ?? 'document';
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
        $candidate = $this->context->sanitizeFilename($raw);

        return $candidate !== null && pathinfo($candidate, PATHINFO_EXTENSION) !== ''
            ? $candidate : $safeFallback;
    }
}
