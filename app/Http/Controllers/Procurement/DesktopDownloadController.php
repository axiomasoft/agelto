<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Repositories\Procurement\Document\DesktopDownloadTaskRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use App\Services\Storage\FileLocationResolver;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\MimeDetector;
use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** HTTP-контроллер задач резервного скачивания документов для desktop-worker (`/api/desktop/v1/downloads/*`). */
final readonly class DesktopDownloadController
{
    private const int DEFAULT_LEASE_SECONDS = 180;

    private const int STREAM_CHUNK_BYTES = 65536;

    /** @var array<string, string> */
    private const array NO_STORE = ['Cache-Control' => 'no-store'];

    /** @var list<string> */
    private const array ALLOWED_TRANSFER_MODES = [
        'mv3_loopback',
        'chrome_downloads',
        'session_broker',
        'browser_fetch',
        'browser_download',
    ];

    public function __construct(
        private DesktopWorkstationSyncService $sync,
        private DesktopDownloadTaskRepository $tasks,
        private StorageCapacityRepository $capacity,
        private BlobStore $blobs,
        private ArtifactGarbageCollector $gc,
        private FileLocationResolver $locations,
        private ?PlatformChallengeResolver $challenges = null,
    ) {}

    public function next(Request $request): Response|JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'route_profile_key' => ['required', 'string', 'min:1', 'max:128'],
            'lease_seconds' => ['nullable', 'integer', 'min:60', 'max:600'],
        ]);

        $profileName = is_string($validated['profile_name'] ?? null) ? $validated['profile_name'] : '';
        $routeProfileKey = is_string($validated['route_profile_key'] ?? null) ? $validated['route_profile_key'] : '';
        $leaseSeconds = self::nullableInt($validated['lease_seconds'] ?? null) ?? $this->defaultLeaseSeconds();

        try {
            $claimed = $this->tasks->claimNext($workstation['id'], $profileName, $routeProfileKey, $leaseSeconds);
        } catch (\DomainException $e) {
            return $this->jsonError($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonError($e->getMessage(), 422);
        }

        if ($claimed === null) {
            return response()->noContent(204, self::NO_STORE);
        }

        return response()->json([
            'task' => [
                'id' => $claimed['id'],
                'task_kind' => $claimed['task_kind'],
                'document_id' => $claimed['document_id'],
                'source_url' => $claimed['source_url'],
                'referer_url' => $claimed['referer_url'],
                'expected_filename' => $claimed['expected_filename'],
                'allowed_redirect_hosts' => $this->allowedRedirectHosts($claimed['source_url']),
                'max_bytes' => $claimed['max_bytes'],
                'lease_until' => $claimed['lease_until'],
                'lease_attempt' => $claimed['attempts'],
                'preferred_tier' => 'mv3_loopback',
            ],
        ], 200, self::NO_STORE);
    }

    public function heartbeat(Request $request, string $task): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'lease_attempt' => ['required', 'integer', 'min:1'],
            'bytes_transferred' => ['nullable', 'integer', 'min:0'],
            'lease_seconds' => ['nullable', 'integer', 'min:60', 'max:600'],
        ]);

        $canonicalTaskId = strtolower(trim($task));
        $profileName = is_string($validated['profile_name'] ?? null) ? $validated['profile_name'] : '';
        $leaseAttempt = self::nullableInt($validated['lease_attempt'] ?? null) ?? 0;
        $bytesTransferred = self::nullableInt($validated['bytes_transferred'] ?? null);
        $leaseSeconds = self::nullableInt($validated['lease_seconds'] ?? null) ?? $this->defaultLeaseSeconds();

        $result = $this->tasks->renewLease($canonicalTaskId, $workstation['id'], $profileName, $leaseAttempt, $leaseSeconds, $bytesTransferred);

        return match ($result['outcome']) {
            'not_found' => $this->jsonError('Download task not found.', 404),
            'forbidden' => $this->jsonError('Download task belongs to another workstation or profile.', 403),
            'conflict' => $this->jsonError('Download task lease is inactive or expired.', 409),
            'renewed' => response()->json([
                'task_id' => $canonicalTaskId,
                'lease_until' => $result['lease_until'] ?? null,
            ], 200, self::NO_STORE),
        };
    }

    public function upload(Request $request, string $task): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }

        $contentType = strtolower(trim((string) $request->header('Content-Type', '')));
        if (! str_starts_with($contentType, 'application/octet-stream')) {
            return $this->jsonError('Content-Type must be application/octet-stream.', 422, 'invalid_content_type');
        }

        $headerSha256 = (string) $request->header('X-Content-SHA256', '');
        if (preg_match('/^[0-9a-f]{64}$/D', $headerSha256) !== 1) {
            return $this->jsonError('Valid lowercase X-Content-SHA256 header is required.', 422, 'invalid_sha256_header');
        }

        $transferMode = (string) $request->header('X-Transfer-Mode', '');
        if (! in_array($transferMode, self::ALLOWED_TRANSFER_MODES, true)) {
            return $this->jsonError(
                'X-Transfer-Mode must be one of: '.implode(', ', self::ALLOWED_TRANSFER_MODES).'.',
                422,
                'invalid_transfer_mode',
            );
        }

        $rawProfile = $request->header('X-Profile-Name');
        if (! is_string($rawProfile) || preg_match('/^[a-z0-9-]{1,48}$/', $rawProfile) !== 1) {
            return $this->jsonError('Valid X-Profile-Name header is required.', 422, 'invalid_profile_name');
        }
        $profileName = $rawProfile;

        $rawLeaseAttempt = $request->header('X-Desktop-Lease-Attempt');
        $trimmedLeaseAttempt = is_string($rawLeaseAttempt) ? trim($rawLeaseAttempt) : '';
        if ($trimmedLeaseAttempt === '' || ! ctype_digit($trimmedLeaseAttempt) || (int) $trimmedLeaseAttempt < 1) {
            return $this->jsonError('Valid positive X-Desktop-Lease-Attempt header is required.', 422, 'invalid_lease_attempt');
        }
        $leaseAttempt = (int) $trimmedLeaseAttempt;

        $decodedFilename = null;
        $rawFilenameB64 = $request->header('X-Filename-Base64');
        if (is_string($rawFilenameB64) && $rawFilenameB64 !== '') {
            $decoded = base64_decode($rawFilenameB64, true);
            if ($decoded === false) {
                return $this->jsonError('Invalid X-Filename-Base64 header.', 422, 'invalid_filename_header');
            }
            $decodedFilename = $this->sanitizeFilename($decoded);
        }

        $canonicalTaskId = strtolower(trim($task));

        // Атомарная сериализация upload по каноническому task_id до чтения потока и S3 PUT (исключает двойной S3 PUT при перекрытии запросов).
        $lockAcquired = LedgerRow::one(
            "SELECT pg_try_advisory_lock(hashtextextended('agelto.desktop_upload:' || ?, 0)) AS acquired",
            [$canonicalTaskId],
        )?->bool('acquired') === true;
        if (! $lockAcquired) {
            return $this->jsonError('Another upload is already in progress for this task.', 409, 'upload_in_progress');
        }

        $inputStream = null;
        $spool = null;
        $reservation = null;
        try {
            $preCheck = $this->tasks->checkUploadOwnership($canonicalTaskId, $workstation['id'], $profileName, $leaseAttempt);
            if ($preCheck['outcome'] !== 'ok') {
                return match ($preCheck['outcome']) {
                    'not_found' => $this->jsonError('Download task not found.', 404),
                    'forbidden' => $this->jsonError('Download task belongs to another workstation or profile.', 403),
                    'conflict' => $this->jsonError('Download task lease is inactive or expired.', 409),
                };
            }

            $taskMaxBytes = $preCheck['max_bytes'] ?? $this->maxDownloadBytes();
            $effectiveMaxBytes = min($taskMaxBytes, $this->maxDownloadBytes());

            $contentLengthHeader = $request->header('Content-Length');
            if (is_string($contentLengthHeader) && $contentLengthHeader !== '') {
                $trimmedLen = trim($contentLengthHeader);
                if (! ctype_digit($trimmedLen)) {
                    return $this->jsonError('Invalid Content-Length header.', 422, 'invalid_content_length');
                }
                $declaredLength = (int) $trimmedLen;
                if ($declaredLength === 0) {
                    return $this->jsonError('Empty upload payload.', 422, 'empty_payload');
                }
                if ($declaredLength > $effectiveMaxBytes) {
                    return $this->jsonError('Payload exceeds max_bytes ceiling.', 413, 'payload_too_large');
                }
            }

            // getContent(asResource: true) открывает php://input без буферизации в RAM в prod,
            // а в HTTP-тестах Laravel отдаёт потоковый ресурс тестового тела.
            $inputStream = $request->getContent(asResource: true);
            if (! is_resource($inputStream)) {
                return $this->jsonError('Request input stream unavailable.', 422, 'stream_unavailable');
            }

            $spool = tmpfile();
            if (! is_resource($spool)) {
                return $this->jsonError('Temporary upload spool unavailable.', 503, 'spool_unavailable');
            }

            try {
                $hashed = BoundedStreamHasher::process(
                    source: $inputStream,
                    maxBytes: $effectiveMaxBytes,
                    sink: $spool,
                    chunkSize: self::STREAM_CHUNK_BYTES,
                    hash: true,
                    capReadLength: true,
                );
            } catch (BoundedStreamException $e) {
                if ($e->reason === BoundedStreamException::REASON_OVERFLOW) {
                    return $this->jsonError('Payload exceeds max_bytes ceiling.', 413, 'payload_too_large');
                }

                return $this->jsonError('Failed reading upload stream.', 422, 'stream_read_failed');
            }

            if ($hashed->bytes === 0) {
                return $this->jsonError('Empty upload payload.', 422, 'empty_payload');
            }

            if (! hash_equals($headerSha256, $hashed->sha256)) {
                return $this->jsonError('Payload SHA-256 mismatch.', 422, 'sha256_mismatch');
            }

            if (! rewind($spool)) {
                return $this->jsonError('Temporary upload spool cannot be rewound.', 500, 'spool_rewind_failed');
            }

            $prefix = fread($spool, 8192);
            if ($prefix === false) {
                return $this->jsonError('Failed reading payload prefix.', 500, 'spool_read_failed');
            }
            if (! rewind($spool)) {
                return $this->jsonError('Temporary upload spool cannot be rewound.', 500, 'spool_rewind_failed');
            }

            $taskKind = $preCheck['task_kind'] ?? 'document';
            $isTextTask = in_array($taskKind, ['listing_csv', 'detail_part'], true);
            $allowHtml = $taskKind === 'detail_part';
            $detectedMime = MimeDetector::of($prefix);
            $rawPlatform = $preCheck['platform_code'] ?? null;
            $platform = is_string($rawPlatform) && $rawPlatform !== '' ? new PlatformCode($rawPlatform) : null;
            if ($this->isDisallowedHtmlOrAnubis($detectedMime, $prefix, $platform, $allowHtml)) {
                return $this->jsonError('HTML or Anubis challenge payload rejected.', 422, 'anubis_or_html_payload');
            }
            if ($isTextTask && str_contains($prefix, "\0")) {
                return $this->jsonError('Binary payload rejected for text acquisition task.', 422, 'invalid_csv_payload');
            }

            $disk = $this->locations->currentDocumentsDisk();
            $reservation = $this->capacity->reserveStoredUpload(disk: $disk, sizeBytes: $hashed->bytes);
            $verified = $this->blobs->put(
                reservation: new StoredBlobUpload(
                    reservation: $reservation,
                    hash: new ContentHash($hashed->sha256),
                    sizeBytes: $hashed->bytes,
                ),
                source: $spool,
            );

            $resolvedFilename = $decodedFilename
                ?? $this->sanitizeFilename($preCheck['expected_filename'] ?? '')
                ?? match ($taskKind) {
                    'listing_csv' => 'listing.csv',
                    'detail_part' => 'detail-part.html',
                    default => 'document',
                };
            $detectedExtension = DocumentExtensionDetector::fromContent($detectedMime, $prefix, $resolvedFilename);
            $storedMime = $detectedMime;
            if ($isTextTask) {
                $httpContentType = (string) $request->header('X-Http-Content-Type', '');
                if (preg_match('/\bcharset\s*=\s*["\']?([a-zA-Z0-9_.:-]{1,32})["\']?/i', $httpContentType, $charsetMatch) === 1) {
                    $storedMime .= '; charset='.$charsetMatch[1];
                }
            }

            $persisted = $this->tasks->markUploadedAndWakeWork(
                taskId: $canonicalTaskId,
                workstationId: $workstation['id'],
                profileName: $profileName,
                leaseAttempt: $leaseAttempt,
                verified: $verified,
                filename: $resolvedFilename,
                mime: $storedMime,
                transportTier: $transferMode,
            );

            if ($persisted['outcome'] !== 'uploaded' || ! isset($persisted['blob'])) {
                return match ($persisted['outcome']) {
                    'not_found' => $this->jsonError('Download task not found.', 404),
                    'forbidden' => $this->jsonError('Download task belongs to another workstation or profile.', 403),
                    default => $this->jsonError('Download task lease expired before upload commit.', 409),
                };
            }

            $blob = $persisted['blob'];

            return response()->json([
                'task_id' => $canonicalTaskId,
                'blob_id' => $blob->id->value,
                'size_bytes' => $blob->sizeBytes,
                'sha256' => $blob->hash->hex,
                'detected_extension' => $detectedExtension,
            ], 200, self::NO_STORE);
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
            if (is_resource($inputStream)) {
                fclose($inputStream);
            }
            if ($reservation !== null) {
                try {
                    $this->gc->cleanup($reservation);
                } catch (\Throwable $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                }
            }
            DB::select("SELECT pg_advisory_unlock(hashtextextended('agelto.desktop_upload:' || ?, 0))", [$canonicalTaskId]);
        }
    }

    public function fail(Request $request, string $task): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'error_code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_.-]+$/'],
            'detail' => ['nullable', 'string', 'max:2000'],
            'retryable' => ['required', 'boolean'],
            'recommend_tier2' => ['nullable', 'boolean'],
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'lease_attempt' => ['required', 'integer', 'min:1'],
        ]);

        $canonicalTaskId = strtolower(trim($task));
        $errorCode = is_string($validated['error_code'] ?? null) ? $validated['error_code'] : '';
        $detail = is_string($validated['detail'] ?? null) ? $validated['detail'] : null;
        $retryable = (bool) ($validated['retryable'] ?? false);
        $profileName = is_string($validated['profile_name'] ?? null) ? $validated['profile_name'] : '';
        $leaseAttempt = self::nullableInt($validated['lease_attempt'] ?? null) ?? 0;

        $result = $this->tasks->markFailOrRequeue(
            taskId: $canonicalTaskId,
            workstationId: $workstation['id'],
            profileName: $profileName,
            leaseAttempt: $leaseAttempt,
            errorCode: $errorCode,
            detail: $detail,
            retryable: $retryable,
        );

        return match ($result['outcome']) {
            'not_found' => $this->jsonError('Download task not found.', 404),
            'forbidden' => $this->jsonError('Download task belongs to another workstation or profile.', 403),
            'conflict' => $this->jsonError('Download task lease is inactive or expired.', 409),
            'requeued', 'failed' => response()->json([
                'task_id' => $canonicalTaskId,
                'status' => $result['status'] ?? null,
                'attempts' => $result['attempts'] ?? null,
            ], 200, self::NO_STORE),
        };
    }

    private function isDisallowedHtmlOrAnubis(
        string $detectedMime,
        string $prefix,
        ?PlatformCode $platform = null,
        bool $allowHtml = false,
    ): bool {
        if (! $allowHtml) {
            if (in_array($detectedMime, ['text/html', 'application/xhtml+xml'], true)) {
                return true;
            }
            if (preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix) === 1) {
                return true;
            }
        }

        $challenges = $this->challenges ?? app(PlatformChallengeResolver::class);

        return $challenges->isChallengeHtml($prefix, $platform)
            || $challenges->isTransientErrorHtml($prefix, $platform);
    }

    private function jsonError(string $message, int $status, ?string $code = null): JsonResponse
    {
        $payload = ['error' => $message];
        if ($code !== null) {
            $payload['code'] = $code;
        }

        return response()->json($payload, $status, self::NO_STORE);
    }

    private function defaultLeaseSeconds(): int
    {
        try {
            return app(DocumentAcquisitionSettings::class)->desktop_download_lease_seconds;
        } catch (MissingSettings|QueryException) {
            // Fallback when settings are unseeded.
        }

        return self::DEFAULT_LEASE_SECONDS;
    }

    private function maxDownloadBytes(): int
    {
        $configCeiling = config()->integer('documents.download.max_bytes');
        try {
            $settingsMb = app(DocumentAcquisitionSettings::class)->download_max_mb;

            return min($configCeiling, $settingsMb * 1024 * 1024);
        } catch (MissingSettings|QueryException) {
            // Fallback when settings are unseeded.
        }

        return $configCeiling;
    }

    /** @return list<string> */
    private function allowedRedirectHosts(string $sourceUrl): array
    {
        $hosts = [];
        $sourceHost = parse_url($sourceUrl, PHP_URL_HOST);
        if (is_string($sourceHost) && $sourceHost !== '') {
            $hosts[] = strtolower($sourceHost);
        }

        $configured = config('documents.allowed_hosts', []);
        if (is_array($configured)) {
            foreach ($configured as $host) {
                if (is_string($host) && $host !== '') {
                    $hosts[] = strtolower($host);
                }
            }
        }

        if (
            in_array('zakupki.gov.ru', $hosts, true)
            || (is_string($sourceHost) && str_ends_with(strtolower($sourceHost), '.zakupki.gov.ru'))
        ) {
            array_push(
                $hosts,
                'zakupki.gov.ru',
                'filestore.zakupki.gov.ru',
                'epz.zakupki.gov.ru',
                'storage.zakupki.gov.ru',
            );
        }

        return array_values(array_unique($hosts));
    }

    private function sanitizeFilename(string $raw): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($raw)) ?? '';
        $candidate = basename(str_replace('\\', '/', $cleaned));
        if (
            $candidate === ''
            || $candidate === '.'
            || $candidate === '..'
            || strlen($candidate) > 255
            || ! mb_check_encoding($candidate, 'UTF-8')
        ) {
            return null;
        }

        return $candidate;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }
}
