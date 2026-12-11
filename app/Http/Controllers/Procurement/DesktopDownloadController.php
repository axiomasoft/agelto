<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Document\MultipartSessionReplacement;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Repositories\Procurement\Document\DesktopDownloadTaskRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DesktopMultipartStorage;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * HTTP-контроллер задач резервного скачивания документов для desktop-worker (`/api/desktop/v1/downloads/*`).
 *
 * @phpstan-type MultipartSession array{session_id: string, attempt: int, workstation: string, profile: string, disk: string,
 *     key: string, upload_id: string, bytes: int, sha256: string, checksums: list<string>, expires_at: int, transfer_mode: string,
 *     filename: ?string, content_type: string, receipt?: array<string, mixed>}
 */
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
        if (! $this->acquireUploadLock($canonicalTaskId)) {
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

            $document = $this->describeUpload($preCheck, $prefix, $decodedFilename, (string) $request->header('X-Http-Content-Type', ''));
            if ($document instanceof JsonResponse) {
                return $document;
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

            return $this->publishUpload($canonicalTaskId, $workstation['id'], $profileName, $leaseAttempt,
                $verified, $document['filename'], $document['mime'], $transferMode, $document['extension']);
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
            $this->releaseUploadLock($canonicalTaskId);
        }
    }

    public function multipartStart(Request $request, string $task, DesktopMultipartStorage $staging): JsonResponse
    {
        $station = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($station === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }
        $disk = $this->locations->currentDocumentsDisk();
        if (! $staging->enabled($disk)) {
            return $this->jsonError('Direct multipart uploads are disabled.', 404, 'multipart_disabled');
        }

        /** @var array{profile_name: string, lease_attempt: int|numeric-string, size_bytes: int|numeric-string, sha256: string,
         * part_sha256: list<string>, transfer_mode: string, filename?: string|null, content_type?: string|null} $data */
        $data = $request->validate([
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'lease_attempt' => ['required', 'integer', 'min:1'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.DesktopMultipartStorage::MAX_BYTES],
            'sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'part_sha256' => ['required', 'array', 'list', 'min:1', 'max:32'],
            'part_sha256.*' => ['required', 'string', 'regex:/^[A-Za-z0-9+\/]{42}[AEIMQUYcgkosw048]=$/D'],
            'transfer_mode' => ['required', 'string', Rule::in(self::ALLOWED_TRANSFER_MODES)],
            'filename' => ['nullable', 'string', 'max:255'],
            'content_type' => ['nullable', 'string', 'max:255'],
        ]);
        $bytes = (int) $data['size_bytes'];
        if (count($data['part_sha256']) !== DesktopMultipartStorage::partCount($bytes)) {
            return $this->jsonError('Unexpected multipart part count.', 422, 'invalid_part_count');
        }
        $task = strtolower($task);
        if (! $this->acquireUploadLock($task)) {
            return $this->jsonError('Another upload is already in progress for this task.', 503, 'upload_in_progress');
        }

        try {
            $attempt = (int) $data['lease_attempt'];
            $ownership = $this->tasks->checkUploadOwnership($task, $station['id'], $data['profile_name'], $attempt);
            if ($ownership['outcome'] !== 'ok') {
                return $this->uploadOwnershipError($ownership['outcome']);
            }
            if ($bytes > min($ownership['max_bytes'] ?? $this->maxDownloadBytes(), $this->maxDownloadBytes())) {
                return $this->jsonError('Payload exceeds max_bytes ceiling.', 413, 'payload_too_large');
            }

            $intent = [
                'attempt' => $attempt,
                'workstation' => $station['id'],
                'profile' => $data['profile_name'],
                'bytes' => $bytes,
                'sha256' => $data['sha256'],
                'checksums' => $data['part_sha256'],
                'transfer_mode' => $data['transfer_mode'],
                'filename' => $this->sanitizeFilename($data['filename'] ?? ''),
                'content_type' => $data['content_type'] ?? '',
            ];
            $session = $this->readMultipartSession($task);
            // Истёкшая сессия той же аренды заменяется новой: подписи частей уже недействительны, а аренда
            // продлевается heartbeat'ом, поэтому вечный 409 до конца аренды провалил бы задачу без причины.
            if ($session !== null && $session['attempt'] === $attempt && $session['expires_at'] > time()) {
                $storedIntent = array_replace($intent, array_intersect_key($session, $intent));
                if ($storedIntent !== $intent) {
                    return $this->jsonError('Multipart session parameters changed.', 409, 'multipart_conflict');
                }
            } else {
                if ($session !== null) {
                    Log::info('desktop.multipart.session_replaced', [
                        'task_id' => $task,
                        'workstation_id' => $station['id'],
                        'lease_attempt' => $attempt,
                        'previous_session_id' => $session['session_id'],
                        'previous_lease_attempt' => $session['attempt'],
                        'reason' => ($session['attempt'] === $attempt
                            ? MultipartSessionReplacement::Expired
                            : MultipartSessionReplacement::LeaseAttemptChanged)->value,
                    ]);
                    try {
                        $staging->abort($session['disk'], $session['key'], $session['upload_id']);
                        $staging->delete($session['disk'], $session['key']);
                    } catch (\Throwable $failure) {
                        ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                    }
                }
                $sessionId = (string) Str::uuid();
                $key = 'desktop-multipart/'.$task.'/'.$sessionId;
                $uploadId = $staging->start($disk, $key);
                $session = $intent + [
                    'session_id' => $sessionId,
                    'disk' => $disk,
                    'key' => $key,
                    'upload_id' => $uploadId,
                    'expires_at' => time() + DesktopMultipartStorage::UPLOAD_SECONDS,
                ];
                $updated = DB::update(
                    "UPDATE prc_desktop_download_tasks SET multipart_upload = ?::jsonb
                     WHERE id = ? AND status = 'leased' AND attempts = ? AND assigned_workstation_id = ?
                       AND assigned_profile_name = ? AND lease_until > clock_timestamp()",
                    [json_encode($session, JSON_THROW_ON_ERROR), $task, $attempt, $station['id'], $data['profile_name']],
                );
                if ($updated !== 1) {
                    $staging->abort($disk, $key, $uploadId);

                    return $this->uploadOwnershipError('conflict');
                }
            }

            return response()->json([
                'session_id' => $session['session_id'],
                'parts' => $staging->signedParts($session['disk'], $session['key'], $session['upload_id'], $bytes, $data['part_sha256'], $session['expires_at']),
            ], 200, self::NO_STORE);
        } finally {
            $this->releaseUploadLock($task);
        }
    }

    public function multipartComplete(Request $request, string $task, DesktopMultipartStorage $staging): JsonResponse
    {
        $station = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($station === null) {
            return $this->jsonError('Unauthorized workstation.', 401);
        }
        /** @var array{session_id: string, profile_name: string, lease_attempt: int|numeric-string} $data */
        $data = $request->validate([
            'session_id' => ['required', 'uuid'],
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'lease_attempt' => ['required', 'integer', 'min:1'],
        ]);
        $task = strtolower($task);
        if (! $this->acquireUploadLock($task)) {
            return $this->jsonError('Another upload is already in progress for this task.', 503, 'upload_in_progress');
        }

        $reservation = null;
        try {
            $session = $this->readMultipartSession($task);
            if ($session === null || $session['session_id'] !== $data['session_id']) {
                return $this->jsonError('Multipart session not found.', 404, 'multipart_not_found');
            }
            $attempt = (int) $data['lease_attempt'];
            if ($session['workstation'] !== $station['id'] || $session['profile'] !== $data['profile_name']) {
                return $this->uploadOwnershipError('forbidden');
            }
            if ($session['attempt'] !== $attempt) {
                return $this->uploadOwnershipError('conflict');
            }
            if (isset($session['receipt'])) {
                return response()->json($session['receipt'], 200, self::NO_STORE);
            }
            $ownership = $this->tasks->checkUploadOwnership($task, $station['id'], $data['profile_name'], $attempt);
            if ($ownership['outcome'] !== 'ok' || $session['expires_at'] <= time()) {
                return $this->uploadOwnershipError($ownership['outcome']);
            }
            $bytes = $session['bytes'];
            if ($bytes > min($ownership['max_bytes'] ?? $this->maxDownloadBytes(), $this->maxDownloadBytes())) {
                return $this->jsonError('Payload exceeds max_bytes ceiling.', 413, 'payload_too_large');
            }

            try {
                $etag = $staging->complete($session['disk'], $session['key'], $session['upload_id'], $bytes, $session['checksums']);
            } catch (\DomainException $error) {
                return $this->jsonError($error->getMessage(), 422, 'multipart_incomplete');
            }
            $prefix = $staging->prefix($session['disk'], $session['key'], $etag);
            $document = $this->describeUpload($ownership, $prefix, $session['filename'], $session['content_type']);
            if ($document instanceof JsonResponse) {
                $staging->delete($session['disk'], $session['key']);

                return $document;
            }

            $reservation = $this->capacity->reserveStoredUpload(disk: $session['disk'], sizeBytes: $bytes);
            $this->capacity->beginWrite($reservation);
            $staging->copyToReservation($reservation, $session['key'], $etag);
            $this->capacity->finishStoppedWrite($reservation);
            $verified = $this->blobs->verify($reservation, new ContentHash($session['sha256']), $bytes);

            $result = $this->publishUpload($task, $station['id'], $data['profile_name'], $attempt, $verified, $document['filename'],
                $document['mime'], $session['transfer_mode'], $document['extension'], multipart: true);
            if ($result->isSuccessful()) {
                try {
                    $staging->delete($session['disk'], $session['key']);
                } catch (\Throwable $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                }
            }

            return $result;
        } finally {
            if ($reservation !== null) {
                try {
                    $this->gc->cleanup($reservation);
                } catch (\Throwable $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                }
            }
            $this->releaseUploadLock($task);
        }
    }

    /** @return MultipartSession|null */
    private function readMultipartSession(string $task): ?array
    {
        $raw = LedgerRow::one('SELECT multipart_upload::text AS upload FROM prc_desktop_download_tasks WHERE id = ?', [$task])?->nullableString('upload');
        /** @var MultipartSession|null $session Метаданные записываются только в multipartStart и markUploadedAndWakeWork. */
        $session = $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return $session;
    }

    private function acquireUploadLock(string $task): bool
    {
        return LedgerRow::one("SELECT pg_try_advisory_lock(hashtextextended('agelto.desktop_upload:' || ?, 0)) AS acquired", [$task])?->bool('acquired') === true;
    }

    private function releaseUploadLock(string $task): void
    {
        DB::select("SELECT pg_advisory_unlock(hashtextextended('agelto.desktop_upload:' || ?, 0))", [$task]);
    }

    private function uploadOwnershipError(string $outcome): JsonResponse
    {
        return match ($outcome) {
            'not_found' => $this->jsonError('Download task not found.', 404),
            'forbidden' => $this->jsonError('Download task belongs to another workstation or profile.', 403),
            default => $this->jsonError('Download task lease is inactive or expired.', 409),
        };
    }

    /**
     * @param  array{task_kind?: string, platform_code?: ?string, expected_filename?: ?string, ...}  $ownership
     * @return array{filename: string, mime: string, extension: ?string}|JsonResponse
     */
    private function describeUpload(array $ownership, string $prefix, ?string $filename, string $contentType): array|JsonResponse
    {
        $taskKind = $ownership['task_kind'] ?? 'document';
        $isTextTask = in_array($taskKind, ['listing_csv', 'detail_part'], true);
        $mime = MimeDetector::of($prefix);
        $rawPlatform = $ownership['platform_code'] ?? null;
        $platform = $rawPlatform === null || $rawPlatform === '' ? null : new PlatformCode($rawPlatform);
        if ($this->isDisallowedHtmlOrAnubis($mime, $prefix, $platform, $taskKind === 'detail_part')) {
            return $this->jsonError('HTML or Anubis challenge payload rejected.', 422, 'anubis_or_html_payload');
        }
        if ($isTextTask && str_contains($prefix, "\0")) {
            return $this->jsonError('Binary payload rejected for text acquisition task.', 422, 'invalid_csv_payload');
        }

        $filename ??= $this->sanitizeFilename($ownership['expected_filename'] ?? '') ?? match ($taskKind) {
            'listing_csv' => 'listing.csv',
            'detail_part' => 'detail-part.html',
            default => 'document',
        };
        $extension = DocumentExtensionDetector::fromContent($mime, $prefix, $filename);
        if ($isTextTask && preg_match('/\bcharset\s*=\s*["\']?([a-zA-Z0-9_.:-]{1,32})["\']?/i', $contentType, $charset) === 1) {
            $mime .= '; charset='.$charset[1];
        }

        return ['filename' => $filename, 'mime' => $mime, 'extension' => $extension];
    }

    private function publishUpload(string $task, string $station, string $profile, int $attempt, VerifiedArtifact $verified,
        string $filename, string $mime, string $transferMode, ?string $extension, bool $multipart = false): JsonResponse
    {
        $persisted = $this->tasks->markUploadedAndWakeWork($task, $station, $profile, $attempt, $verified, $filename, $mime,
            $transferMode, multipart: $multipart, detectedExtension: $extension);
        if ($persisted['outcome'] !== 'uploaded' || ! isset($persisted['blob'])) {
            return $this->uploadOwnershipError($persisted['outcome']);
        }
        $blob = $persisted['blob'];

        return response()->json([
            'task_id' => $task,
            'blob_id' => $blob->id->value,
            'size_bytes' => $blob->sizeBytes,
            'sha256' => $blob->hash->hex,
            'detected_extension' => $extension,
        ], 200, self::NO_STORE);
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
        $retryable = DesktopTaskError::shouldRequeue($errorCode, (bool) ($validated['retryable'] ?? false));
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

        if (in_array($result['outcome'], ['requeued', 'failed'], true)) {
            // Единственная точка, где видно, почему задача воркера ушла в повтор или стала терминальной.
            ProcessLog::deliveryWarning('desktop_task_failed', [
                'task_id' => $canonicalTaskId,
                'workstation_id' => $workstation['id'],
                'profile_name' => $profileName,
                'lease_attempt' => $leaseAttempt,
                'error_code' => $errorCode,
                'recovery' => DesktopTaskError::recoveryOf($errorCode)->value,
                'worker_retryable' => (bool) ($validated['retryable'] ?? false),
                'outcome' => $result['outcome'],
                'attempts' => $result['attempts'] ?? null,
            ]);
        }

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
