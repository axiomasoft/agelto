<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Models\Procurement\Document\DesktopDownloadTask;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Репозиторий задач резервного скачивания через desktop-worker (MV3 / chrome.downloads). */
final readonly class DesktopDownloadTaskRepository
{
    public function __construct(
        private ProcessTransaction $transactions,
        private ProcessPolicy $policy,
        private OutboxRepository $outbox,
        private TransitionRepository $transitions,
        private ArtifactRepository $artifacts,
        private StorageCapacityRepository $capacity,
        private DesktopWorkstationSyncService $workstations,
    ) {}

    public function enqueueForWork(
        ProcessUuid $workId,
        int $documentId,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $expectedFilename,
        string $routeProfileKey,
        int $maxBytes,
        ?string $taskId = null,
        int $maxAttempts = 3,
    ): DesktopDownloadTask {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('Desktop download max_bytes must be positive.');
        }
        $normalizedMaxAttempts = max(1, min(10, $maxAttempts));
        $encodedContext = json_encode(['max_attempts' => $normalizedMaxAttempts], JSON_THROW_ON_ERROR);

        return $this->transactions->run(function () use (
            $workId,
            $documentId,
            $sourceUrl,
            $refererUrl,
            $expectedFilename,
            $routeProfileKey,
            $maxBytes,
            $taskId,
            $encodedContext,
        ): DesktopDownloadTask {
            // Сериализуем создание задачи на родительской строке prc_process_work + ON CONFLICT DO NOTHING.
            LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR NO KEY UPDATE', [$workId->value]);

            $existingId = DB::table('prc_desktop_download_tasks')
                ->where('work_id', $workId->value)
                ->whereIn('status', ['pending', 'leased', 'uploaded'])
                ->lockForUpdate()
                ->value('id');

            if (is_string($existingId)) {
                return DesktopDownloadTask::query()->findOrFail($existingId);
            }

            $id = $taskId ?? (string) Str::uuid();
            $inserted = DB::affectingStatement(
                "INSERT INTO prc_desktop_download_tasks (
                    id, work_id, document_id, context_payload, source_url, referer_url, expected_filename,
                    route_profile_key, max_bytes, status, created_at, updated_at
                ) VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, 'pending', clock_timestamp(), clock_timestamp())
                ON CONFLICT (work_id) WHERE status IN ('pending', 'leased', 'uploaded') DO NOTHING",
                [$id, $workId->value, $documentId, $encodedContext, $sourceUrl, $refererUrl, $expectedFilename, $routeProfileKey, $maxBytes],
            );

            if ($inserted === 1) {
                DesktopCentrifugoOutbox::workAvailable($routeProfileKey);

                return DesktopDownloadTask::query()->findOrFail($id);
            }

            $winnerId = DB::table('prc_desktop_download_tasks')
                ->where('work_id', $workId->value)
                ->whereIn('status', ['pending', 'leased', 'uploaded'])
                ->value('id');

            if (! is_string($winnerId)) {
                throw new \LogicException("Expected active desktop download task for work {$workId->value}.");
            }

            return DesktopDownloadTask::query()->findOrFail($winnerId);
        });
    }

    /**
     * Идемпотентно ставит (или переиспользует активную) задачу браузерного скачивания CSV листинга для `work_id`.
     *
     * @param  array<string, mixed>  $contextPayload
     */
    public function enqueueListingCsvForWork(
        ProcessUuid $workId,
        string $platformCode,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $expectedFilename,
        string $routeProfileKey,
        int $maxBytes,
        array $contextPayload = [],
        ?string $taskId = null,
        string $taskKind = DesktopDownloadTask::KIND_LISTING_CSV,
    ): DesktopDownloadTask {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('Desktop listing max_bytes must be positive.');
        }
        if (! in_array($taskKind, [DesktopDownloadTask::KIND_LISTING_CSV, DesktopDownloadTask::KIND_DETAIL_PART], true)) {
            throw new \InvalidArgumentException('Unsupported desktop text task kind: '.$taskKind);
        }
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $platformCode) !== 1) {
            throw new \InvalidArgumentException('Desktop listing platform_code must be 1..32 lowercase letters, digits, hyphens or underscores.');
        }
        $encodedContext = json_encode($contextPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->transactions->run(function () use (
            $workId,
            $platformCode,
            $sourceUrl,
            $refererUrl,
            $expectedFilename,
            $routeProfileKey,
            $maxBytes,
            $encodedContext,
            $taskId,
            $taskKind,
        ): DesktopDownloadTask {
            LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR NO KEY UPDATE', [$workId->value]);

            $existingId = DB::table('prc_desktop_download_tasks')
                ->where('work_id', $workId->value)
                ->whereIn('status', ['pending', 'leased', 'uploaded'])
                ->lockForUpdate()
                ->value('id');

            if (is_string($existingId)) {
                return DesktopDownloadTask::query()->findOrFail($existingId);
            }

            $id = $taskId ?? (string) Str::uuid();
            $inserted = DB::affectingStatement(
                "INSERT INTO prc_desktop_download_tasks (
                    id, work_id, task_kind, document_id, platform_code, context_payload,
                    source_url, referer_url, expected_filename,
                    route_profile_key, max_bytes, status, created_at, updated_at
                ) VALUES (?, ?, ?, NULL, ?, ?::jsonb, ?, ?, ?, ?, ?, 'pending', clock_timestamp(), clock_timestamp())
                ON CONFLICT (work_id) WHERE status IN ('pending', 'leased', 'uploaded') DO NOTHING",
                [
                    $id,
                    $workId->value,
                    $taskKind,
                    $platformCode,
                    $encodedContext,
                    $sourceUrl,
                    $refererUrl,
                    $expectedFilename,
                    $routeProfileKey,
                    $maxBytes,
                ],
            );

            if ($inserted === 1) {
                DesktopCentrifugoOutbox::workAvailable($routeProfileKey);

                return DesktopDownloadTask::query()->findOrFail($id);
            }

            $winnerId = DB::table('prc_desktop_download_tasks')
                ->where('work_id', $workId->value)
                ->whereIn('status', ['pending', 'leased', 'uploaded'])
                ->value('id');

            if (! is_string($winnerId)) {
                throw new \LogicException("Expected active desktop listing task for work {$workId->value}.");
            }

            return DesktopDownloadTask::query()->findOrFail($winnerId);
        });
    }

    public function activeTaskForWork(string $workId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT id, task_kind, status, source_url, attempts, uploaded_blob_id,
                    (lease_until IS NOT NULL AND lease_until > clock_timestamp()) AS lease_active,
                    context_payload::text AS context_payload
             FROM prc_desktop_download_tasks
             WHERE work_id = ? AND status IN ('pending', 'leased', 'uploaded')
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            [$workId],
        );
    }

    public function retireMismatchedActiveTask(string $taskId, string $errorCode, string $detail): bool
    {
        return $this->transactions->run(static function () use ($taskId, $errorCode, $detail): bool {
            $updated = DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'failed',
                     lease_until = NULL,
                     assigned_workstation_id = NULL,
                     assigned_profile_name = NULL,
                     uploaded_blob_id = NULL,
                     uploaded_filename = NULL,
                     uploaded_mime = NULL,
                     uploaded_size_bytes = NULL,
                     uploaded_sha256 = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status IN ('pending', 'uploaded')",
                [$errorCode, $detail, $taskId],
            );

            return $updated === 1;
        });
    }

    public function latestListingTaskForWork(
        string $workId,
        string $taskKind = DesktopDownloadTask::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): ?LedgerRow {
        if ($readingKey !== null) {
            $byKey = LedgerRow::one(
                "SELECT id, status, route_profile_key, source_url, attempts, uploaded_blob_id, uploaded_filename,
                        uploaded_mime, uploaded_size_bytes, encode(uploaded_sha256, 'hex') AS uploaded_sha256_hex,
                        error_code, error_detail, context_payload::text AS context_payload
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND context_payload->>'reading_key' = ?
                   AND status IN ('pending', 'leased', 'uploaded', 'failed')
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                 ORDER BY CASE WHEN status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                          created_at DESC,
                          id DESC
                 LIMIT 1",
                [$workId, $taskKind, $readingKey],
            );
            if ($byKey !== null) {
                return $byKey;
            }
        }

        if ($sourceUrl !== null) {
            return LedgerRow::one(
                "SELECT id, status, route_profile_key, source_url, attempts, uploaded_blob_id, uploaded_filename,
                        uploaded_mime, uploaded_size_bytes, encode(uploaded_sha256, 'hex') AS uploaded_sha256_hex,
                        error_code, error_detail, context_payload::text AS context_payload
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND source_url = ?
                   AND status IN ('pending', 'leased', 'uploaded', 'failed')
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                 ORDER BY CASE WHEN status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                          created_at DESC,
                          id DESC
                 LIMIT 1",
                [$workId, $taskKind, $sourceUrl],
            );
        }

        return LedgerRow::one(
            "SELECT id, status, route_profile_key, source_url, attempts, uploaded_blob_id, uploaded_filename,
                    uploaded_mime, uploaded_size_bytes, encode(uploaded_sha256, 'hex') AS uploaded_sha256_hex,
                    error_code, error_detail, context_payload::text AS context_payload
             FROM prc_desktop_download_tasks
             WHERE work_id = ? AND task_kind = ?
               AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
             ORDER BY CASE WHEN status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                      created_at DESC,
                      id DESC
             LIMIT 1",
            [$workId, $taskKind],
        );
    }

    public function countFailedListingTasksForWork(
        string $workId,
        string $taskKind = DesktopDownloadTask::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        if ($readingKey !== null) {
            return LedgerRow::one(
                "SELECT count(*)::bigint AS total
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND status = 'failed'
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                   AND (
                       context_payload->>'reading_key' = ?
                       OR (context_payload->>'reading_key' IS NULL AND (?::text IS NULL OR source_url = ?))
                   )",
                [$workId, $taskKind, $readingKey, $sourceUrl, $sourceUrl],
            )?->int('total') ?? 0;
        }

        if ($sourceUrl !== null) {
            return LedgerRow::one(
                "SELECT count(*)::bigint AS total
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND source_url = ? AND status = 'failed'
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
                [$workId, $taskKind, $sourceUrl],
            )?->int('total') ?? 0;
        }

        return LedgerRow::one(
            "SELECT count(*)::bigint AS total
             FROM prc_desktop_download_tasks
             WHERE work_id = ? AND task_kind = ? AND status = 'failed'
               AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
            [$workId, $taskKind],
        )?->int('total') ?? 0;
    }

    public function countPhysicalClaimsForReading(
        string $workId,
        string $taskKind = DesktopDownloadTask::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        if ($readingKey !== null) {
            return LedgerRow::one(
                "SELECT COALESCE(SUM(attempts), 0)::bigint AS total
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND status = 'failed'
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                   AND (
                       context_payload->>'reading_key' = ?
                       OR (context_payload->>'reading_key' IS NULL AND (?::text IS NULL OR source_url = ?))
                   )",
                [$workId, $taskKind, $readingKey, $sourceUrl, $sourceUrl],
            )?->int('total') ?? 0;
        }

        if ($sourceUrl !== null) {
            return LedgerRow::one(
                "SELECT COALESCE(SUM(attempts), 0)::bigint AS total
                 FROM prc_desktop_download_tasks
                 WHERE work_id = ? AND task_kind = ? AND source_url = ? AND status = 'failed'
                   AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
                [$workId, $taskKind, $sourceUrl],
            )?->int('total') ?? 0;
        }

        return LedgerRow::one(
            "SELECT COALESCE(SUM(attempts), 0)::bigint AS total
             FROM prc_desktop_download_tasks
             WHERE work_id = ? AND task_kind = ? AND status = 'failed'
               AND COALESCE(error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
            [$workId, $taskKind],
        )?->int('total') ?? 0;
    }

    /** Переводит потреблённую текстовую задачу (`detail_part`) из `uploaded` в `consumed`, освобождая слот `work_id` для следующей вкладки. */
    public function markTaskConsumed(string $taskId): void
    {
        $this->transactions->run(function () use ($taskId): void {
            DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'consumed',
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'uploaded'",
                [$taskId],
            );
        });
    }

    /**
     * Атомарно забирает следующую pending или истёкшую leased задачу для указанного профиля станции.
     *
     * @return array{
     *     id: string,
     *     work_id: string,
     *     task_kind: string,
     *     document_id: ?int,
     *     platform_code: ?string,
     *     source_url: string,
     *     referer_url: ?string,
     *     expected_filename: ?string,
     *     route_profile_key: string,
     *     max_bytes: int,
     *     lease_until: string,
     *     attempts: int
     * }|null
     */
    public function claimNext(string $workstationId, string $profileName, string $routeProfileKey, int $leaseSeconds): ?array
    {
        if ($leaseSeconds < 60 || $leaseSeconds > 600) {
            throw new \InvalidArgumentException('Lease duration must be between 60 and 600 seconds.');
        }

        return $this->transactions->run(function () use ($workstationId, $profileName, $routeProfileKey, $leaseSeconds): ?array {
            $binding = LedgerRow::one(
                'SELECT id, apply_status FROM prc_desktop_profile_bindings
                 WHERE workstation_id = ? AND profile_name = ? FOR UPDATE',
                [$workstationId, $profileName],
            );
            if ($binding === null || $binding->string('apply_status') !== 'applied') {
                throw new \DomainException("Profile '{$profileName}' is not in applied proxy state.");
            }

            $eligibility = $this->workstations->downloadProfileEligibility($workstationId, $profileName, $routeProfileKey);
            if ($eligibility !== 'eligible') {
                throw new \DomainException("Profile '{$profileName}' is not eligible for route pool '{$routeProfileKey}' ({$eligibility}).");
            }

            $claimContext = $this->workstations->claimableRouteProfileContext($workstationId, $profileName, $routeProfileKey);
            $poolKeys = $claimContext['pool_keys'];
            $isDirectProfile = $claimContext['is_direct'];

            $activeLease = LedgerRow::one(
                "SELECT id FROM prc_desktop_download_tasks
                 WHERE assigned_workstation_id = ? AND assigned_profile_name = ?
                   AND status = 'leased' AND lease_until > clock_timestamp()
                 LIMIT 1",
                [$workstationId, $profileName],
            );
            if ($activeLease !== null) {
                return null;
            }

            $placeholders = implode(', ', array_fill(0, count($poolKeys), '?'));
            $directFilterSql = $isDirectProfile
                ? " AND (route_profile_key = 'direct' OR COALESCE((context_payload->>'allow_direct')::boolean, false) = true)"
                : '';

            $this->expireExhaustedLeasesLocked($poolKeys, $directFilterSql);

            $claimed = LedgerRow::one(
                "WITH candidate AS (
                    SELECT id FROM prc_desktop_download_tasks
                    WHERE route_profile_key IN ({$placeholders}){$directFilterSql}
                      AND (status = 'pending' OR (status = 'leased' AND lease_until <= clock_timestamp()))
                      AND attempts < GREATEST(1, COALESCE((context_payload->>'max_attempts')::int, 3))
                      AND EXISTS (
                          SELECT 1 FROM prc_process_work w
                          WHERE w.id = prc_desktop_download_tasks.work_id
                            AND w.state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM prc_control_scopes
                          WHERE desired_mode = 'paused'
                            AND (
                                scope_key = 'system'
                                OR (
                                    prc_desktop_download_tasks.task_kind = 'document'
                                    AND scope_key IN ('documents', 'documents:stage:download',
                                                      'documents:platform:' || prc_desktop_download_tasks.platform_code)
                                )
                                OR (
                                    prc_desktop_download_tasks.task_kind IN ('listing_csv', 'detail_part')
                                    AND scope_key IN (
                                        'acquisition',
                                        'acquisition:platform:' || prc_desktop_download_tasks.platform_code,
                                        CASE
                                            WHEN prc_desktop_download_tasks.task_kind = 'listing_csv'
                                                THEN 'acquisition:stage:listing'
                                            WHEN (SELECT w.stage FROM prc_process_work w WHERE w.id = prc_desktop_download_tasks.work_id) = 'status_refresh'
                                                THEN 'acquisition:stage:status_refresh'
                                            ELSE 'acquisition:stage:detail'
                                        END
                                    )
                                )
                            )
                      )
                    ORDER BY created_at, id
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE prc_desktop_download_tasks t
                SET status = 'leased',
                    attempts = t.attempts + 1,
                    assigned_workstation_id = ?,
                    assigned_profile_name = ?,
                    lease_until = clock_timestamp() + make_interval(secs => ?),
                    last_heartbeat_at = NULL,
                    updated_at = clock_timestamp()
                FROM candidate
                WHERE t.id = candidate.id
                RETURNING t.id, t.work_id, t.task_kind, t.document_id, t.platform_code, t.source_url, t.referer_url,
                          t.expected_filename, t.route_profile_key, t.max_bytes,
                          to_char(t.lease_until AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"+00:00\"') AS lease_until,
                          t.attempts",
                [...$poolKeys, $workstationId, $profileName, $leaseSeconds],
            );

            if ($claimed === null) {
                return null;
            }

            return [
                'id' => $claimed->string('id'),
                'work_id' => $claimed->string('work_id'),
                'task_kind' => $claimed->string('task_kind'),
                'document_id' => $claimed->nullableInt('document_id'),
                'platform_code' => $claimed->nullableString('platform_code'),
                'source_url' => $claimed->string('source_url'),
                'referer_url' => $claimed->nullableString('referer_url'),
                'expected_filename' => $claimed->nullableString('expected_filename'),
                'route_profile_key' => $claimed->string('route_profile_key'),
                'max_bytes' => $claimed->int('max_bytes'),
                'lease_until' => $claimed->string('lease_until'),
                'attempts' => $claimed->int('attempts'),
            ];
        });
    }

    /**
     * Продлевает активную аренду задачи строго для владеющей станции, профиля и конкретного lease_attempt.
     *
     * @return array{outcome: 'renewed'|'not_found'|'forbidden'|'conflict', lease_until?: string}
     */
    public function renewLease(
        string $taskId,
        string $workstationId,
        string $profileName,
        int $leaseAttempt,
        int $leaseSeconds,
        ?int $bytesTransferred,
    ): array {
        if ($leaseSeconds < 60 || $leaseSeconds > 600) {
            throw new \InvalidArgumentException('Lease duration must be between 60 and 600 seconds.');
        }

        return $this->transactions->run(function () use ($taskId, $workstationId, $profileName, $leaseAttempt, $leaseSeconds, $bytesTransferred): array {
            $task = LedgerRow::one(
                'SELECT id, status, attempts, assigned_workstation_id, assigned_profile_name,
                        (lease_until IS NOT NULL AND lease_until > clock_timestamp()) AS lease_active
                 FROM prc_desktop_download_tasks
                 WHERE id = ? FOR UPDATE',
                [$taskId],
            );

            $guard = $this->checkLeaseAccess($task, $workstationId, $profileName, $leaseAttempt);
            if ($guard !== null) {
                return ['outcome' => $guard];
            }

            $renewed = LedgerRow::one(
                "UPDATE prc_desktop_download_tasks
                 SET lease_until = clock_timestamp() + make_interval(secs => ?),
                     last_heartbeat_at = clock_timestamp(),
                     bytes_transferred = COALESCE(?, bytes_transferred),
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'leased' AND assigned_workstation_id = ? AND assigned_profile_name = ?
                   AND attempts = ? AND lease_until > clock_timestamp()
                 RETURNING to_char(lease_until AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"+00:00\"') AS lease_until",
                [$leaseSeconds, $bytesTransferred, $taskId, $workstationId, $profileName, $leaseAttempt],
            );

            if ($renewed === null) {
                return ['outcome' => 'conflict'];
            }

            return [
                'outcome' => 'renewed',
                'lease_until' => $renewed->string('lease_until'),
            ];
        });
    }

    /**
     * Предварительная проверка прав владения и активности аренды до потокового чтения и загрузки в S3.
     *
     * @return array{
     *     outcome: 'ok'|'not_found'|'forbidden'|'conflict',
     *     work_id?: string,
     *     task_kind?: string,
     *     document_id?: ?int,
     *     platform_code?: ?string,
     *     max_bytes?: int,
     *     expected_filename?: ?string
     * }
     */
    public function checkUploadOwnership(string $taskId, string $workstationId, string $profileName, int $leaseAttempt): array
    {
        $task = LedgerRow::one(
            'SELECT t.id, t.work_id, t.task_kind, t.document_id, t.expected_filename, t.max_bytes, t.status, t.attempts,
                    t.assigned_workstation_id, t.assigned_profile_name,
                    (t.lease_until IS NOT NULL AND t.lease_until > clock_timestamp()) AS lease_active,
                    COALESCE(t.platform_code, pl.code) AS platform_code,
                    w.state AS work_state
             FROM prc_desktop_download_tasks t
             LEFT JOIN prc_process_work w ON w.id = t.work_id
             LEFT JOIN prc_documents d ON d.id = t.document_id
             LEFT JOIN prc_platforms pl ON pl.id = d.platform_id
             WHERE t.id = ?',
            [$taskId],
        );

        $guard = $this->checkLeaseAccess($task, $workstationId, $profileName, $leaseAttempt);
        if ($guard !== null || $task === null) {
            return ['outcome' => $guard ?? 'not_found'];
        }

        $workState = $task->nullableString('work_state');
        if ($workState === null || self::isTerminalWorkState($workState)) {
            return ['outcome' => 'conflict'];
        }

        return [
            'outcome' => 'ok',
            'work_id' => $task->string('work_id'),
            'task_kind' => $task->string('task_kind'),
            'document_id' => $task->nullableInt('document_id'),
            'platform_code' => $task->nullableString('platform_code'),
            'max_bytes' => $task->int('max_bytes'),
            'expected_filename' => $task->nullableString('expected_filename'),
        ];
    }

    /**
     * Каталогизирует загруженный в S3 блоб, фиксирует `status = 'uploaded'` и будит `prc_process_work`.
     *
     * @return array{outcome: 'uploaded'|'not_found'|'forbidden'|'conflict', blob?: BlobReference}
     */
    public function markUploadedAndWakeWork(
        string $taskId,
        string $workstationId,
        string $profileName,
        int $leaseAttempt,
        VerifiedArtifact $verified,
        string $filename,
        string $mime,
        string $transportTier,
        bool $multipart = false,
        ?string $detectedExtension = null,
    ): array {
        $workId = LedgerRow::one('SELECT work_id FROM prc_desktop_download_tasks WHERE id = ?', [$taskId])?->string('work_id');
        if ($workId === null) {
            return ['outcome' => 'not_found'];
        }

        return $this->transactions->run(function () use (
            $taskId,
            $workId,
            $workstationId,
            $profileName,
            $leaseAttempt,
            $verified,
            $filename,
            $mime,
            $transportTier,
            $multipart,
            $detectedExtension,
        ): array {
            // Порядок блокировок: capacity tier -> work -> task -> blobs.
            $this->capacity->lockDomains([$verified->reservation->domainId]);
            $work = LedgerRow::one(
                'SELECT id, stage, state, generation, transition_seq FROM prc_process_work WHERE id = ? FOR UPDATE',
                [$workId],
            );
            $task = LedgerRow::one(
                'SELECT id, work_id, status, attempts, assigned_workstation_id, assigned_profile_name,
                        (lease_until IS NOT NULL AND lease_until > clock_timestamp()) AS lease_active
                 FROM prc_desktop_download_tasks
                 WHERE id = ? FOR UPDATE',
                [$taskId],
            );

            $guard = $this->checkLeaseAccess($task, $workstationId, $profileName, $leaseAttempt);
            if ($guard !== null || $task === null) {
                return ['outcome' => $guard ?? 'not_found'];
            }

            if ($work === null || self::isTerminalWorkState($work->string('state'))) {
                $terminalState = $work?->string('state') ?? 'missing';
                DB::update(
                    "UPDATE prc_desktop_download_tasks
                     SET status = 'failed',
                         lease_until = NULL,
                         assigned_workstation_id = NULL,
                         assigned_profile_name = NULL,
                         error_code = 'owner_terminal',
                         error_detail = ?,
                         updated_at = clock_timestamp()
                     WHERE id = ? AND status = 'leased' AND assigned_workstation_id = ?
                       AND assigned_profile_name = ? AND attempts = ?",
                    [
                        'Owning process work reached terminal state: '.$terminalState,
                        $taskId,
                        $workstationId,
                        $profileName,
                        $leaseAttempt,
                    ],
                );

                return ['outcome' => 'conflict'];
            }

            $blob = $this->artifacts->acquireLocked($verified);
            $this->artifacts->referenceLocked($blob);

            $updated = DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'uploaded',
                     lease_until = NULL,
                     assigned_workstation_id = NULL,
                     assigned_profile_name = NULL,
                     transport_tier = ?,
                     bytes_transferred = ?,
                     uploaded_blob_id = ?,
                     uploaded_filename = ?,
                     uploaded_mime = ?,
                     uploaded_size_bytes = ?,
                     uploaded_sha256 = decode(?, 'hex'),
                     error_code = NULL,
                     error_detail = NULL,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'leased' AND assigned_workstation_id = ?
                   AND assigned_profile_name = ? AND attempts = ?",
                [
                    $transportTier,
                    $blob->sizeBytes,
                    $blob->id->value,
                    $filename,
                    $mime,
                    $blob->sizeBytes,
                    $blob->hash->hex,
                    $taskId,
                    $workstationId,
                    $profileName,
                    $leaseAttempt,
                ],
            );

            if ($updated !== 1) {
                return ['outcome' => 'conflict'];
            }

            if ($multipart) {
                DB::update(
                    "UPDATE prc_desktop_download_tasks SET multipart_upload = jsonb_set(multipart_upload, '{receipt}', ?::jsonb) WHERE id = ?",
                    [json_encode([
                        'task_id' => $taskId,
                        'blob_id' => $blob->id->value,
                        'size_bytes' => $blob->sizeBytes,
                        'sha256' => $blob->hash->hex,
                        'detected_extension' => $detectedExtension,
                    ], JSON_THROW_ON_ERROR), $taskId],
                );
            }

            if ($work->string('state') === WorkState::Deferred->value) {
                $this->wakeDeferredWorkLocked($work, 'desktop_download_uploaded', $taskId, $workstationId);
            }

            return [
                'outcome' => 'uploaded',
                'blob' => $blob,
            ];
        });
    }

    /**
     * Фиксирует ошибку от desktop-worker: возвращает в `pending` при допустимом retry или переводит в `failed` и будит work.
     *
     * @return array{outcome: 'requeued'|'failed'|'not_found'|'forbidden'|'conflict', status?: string, attempts?: int}
     */
    public function markFailOrRequeue(
        string $taskId,
        string $workstationId,
        string $profileName,
        int $leaseAttempt,
        string $errorCode,
        ?string $detail,
        bool $retryable,
        int $maxAttempts = 3,
    ): array {
        $workId = LedgerRow::one('SELECT work_id FROM prc_desktop_download_tasks WHERE id = ?', [$taskId])?->string('work_id');
        if ($workId === null) {
            return ['outcome' => 'not_found'];
        }

        return $this->transactions->run(function () use (
            $taskId,
            $workId,
            $workstationId,
            $profileName,
            $leaseAttempt,
            $errorCode,
            $detail,
            $retryable,
            $maxAttempts,
        ): array {
            $work = LedgerRow::one(
                'SELECT id, stage, state, generation, transition_seq FROM prc_process_work WHERE id = ? FOR UPDATE',
                [$workId],
            );
            $task = LedgerRow::one(
                "SELECT id, status, attempts, route_profile_key, assigned_workstation_id, assigned_profile_name,
                        (lease_until IS NOT NULL AND lease_until > clock_timestamp()) AS lease_active,
                        COALESCE((context_payload->>'max_attempts')::int, ?) AS effective_max_attempts
                 FROM prc_desktop_download_tasks
                 WHERE id = ? FOR UPDATE",
                [$maxAttempts, $taskId],
            );

            $guard = $this->checkLeaseAccess($task, $workstationId, $profileName, $leaseAttempt);
            if ($guard !== null || $task === null) {
                return ['outcome' => $guard ?? 'not_found'];
            }

            $attempts = $task->int('attempts');
            $effectiveMaxAttempts = max(1, min(10, $task->int('effective_max_attempts')));
            $ownerTerminal = $work === null || self::isTerminalWorkState($work->string('state'));
            $nextStatus = (! $ownerTerminal && $retryable && $attempts < $effectiveMaxAttempts) ? 'pending' : 'failed';
            $recordedErrorCode = $ownerTerminal ? 'owner_terminal' : $errorCode;
            $recordedDetail = $ownerTerminal
                ? 'Owning process work reached terminal state: '.($work?->string('state') ?? 'missing')
                : $detail;

            $updated = DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = ?,
                     lease_until = NULL,
                     assigned_workstation_id = NULL,
                     assigned_profile_name = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'leased' AND assigned_workstation_id = ?
                   AND assigned_profile_name = ? AND attempts = ?",
                [$nextStatus, $recordedErrorCode, $recordedDetail, $taskId, $workstationId, $profileName, $leaseAttempt],
            );

            if ($updated !== 1) {
                return ['outcome' => 'conflict'];
            }

            if ($nextStatus === 'failed' && ! $ownerTerminal && $work->string('state') === WorkState::Deferred->value) {
                $this->wakeDeferredWorkLocked($work, 'desktop_download_failed', $taskId, $workstationId);
            }
            if ($nextStatus === 'pending') {
                DesktopCentrifugoOutbox::workAvailable($task->string('route_profile_key'));
            }

            return [
                'outcome' => $nextStatus === 'pending' ? 'requeued' : 'failed',
                'status' => $nextStatus,
                'attempts' => $attempts,
            ];
        });
    }

    /** Отклоняет загруженный блоб при несоответствии ожидаемому размеру/хешу/формату и освобождает ссылку для GC. */
    public function markUploadedRejected(string $taskId, string $errorCode, string $detail): void
    {
        $this->transactions->run(function () use ($taskId, $errorCode, $detail): void {
            DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'failed',
                     uploaded_blob_id = NULL,
                     uploaded_filename = NULL,
                     uploaded_mime = NULL,
                     uploaded_size_bytes = NULL,
                     uploaded_sha256 = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status IN ('uploaded', 'consumed')",
                [$errorCode, $detail, $taskId],
            );
        });
    }

    /** Переводит задачу из `uploaded` в `consumed` атомарно с публикацией версии документа. */
    public function markConsumedLocked(string $workId, string $blobId): void
    {
        CallerTransaction::require('Desktop download task consumption');

        $updated = DB::update(
            "UPDATE prc_desktop_download_tasks
             SET status = 'consumed',
                 updated_at = clock_timestamp()
             WHERE work_id = ? AND status = 'uploaded' AND uploaded_blob_id = ?",
            [$workId, $blobId],
        );

        if ($updated !== 1) {
            throw new \LogicException("Expected active uploaded desktop task for work {$workId} and blob {$blobId}.");
        }
    }

    /** Переводит загруженную задачу листинга в `consumed` атомарно с закрытием страницы/блока. */
    public function markListingConsumedLocked(string $crawlBlockId, ?string $taskId = null): void
    {
        CallerTransaction::require('Desktop listing task consumption');

        if ($taskId !== null) {
            DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'consumed',
                     updated_at = clock_timestamp()
                 WHERE id = ?
                   AND task_kind = ?
                   AND status = 'uploaded'
                   AND work_id IN (SELECT id FROM prc_process_work WHERE crawl_block_id = ?)",
                [$taskId, DesktopDownloadTask::KIND_LISTING_CSV, $crawlBlockId],
            );

            return;
        }

        DB::update(
            "UPDATE prc_desktop_download_tasks
             SET status = 'consumed',
                 updated_at = clock_timestamp()
             WHERE task_kind = ?
               AND status = 'uploaded'
               AND work_id IN (SELECT id FROM prc_process_work WHERE crawl_block_id = ?)",
            [DesktopDownloadTask::KIND_LISTING_CSV, $crawlBlockId],
        );
    }

    /** Атомарно подтверждает `detail_part` задачу в транзакции checkpoint/финализации владельца. */
    public function markDetailTaskConsumedForProcurementLocked(int $procurementId, string $stage, string $taskId): void
    {
        CallerTransaction::require('Desktop detail task consumption');

        DB::update(
            "UPDATE prc_desktop_download_tasks
             SET status = 'consumed',
                 updated_at = clock_timestamp()
             WHERE id = ?
               AND task_kind = ?
               AND status = 'uploaded'
               AND work_id IN (
                   SELECT id FROM prc_process_work
                   WHERE procurement_id = ? AND stage = ? AND state = 'running'
               )",
            [$taskId, DesktopDownloadTask::KIND_DETAIL_PART, $procurementId, $stage],
        );
    }

    /** Атомарно отклоняет `detail_part` задачу при неполной секции, освобождая слот для следующей логической попытки. */
    public function markDetailTaskRejectedForProcurementLocked(
        int $procurementId,
        string $stage,
        string $taskId,
        string $errorCode,
        string $detail,
    ): void {
        CallerTransaction::require('Desktop detail task rejection');

        DB::update(
            "UPDATE prc_desktop_download_tasks
             SET status = 'failed',
                 uploaded_blob_id = NULL,
                 uploaded_filename = NULL,
                 uploaded_mime = NULL,
                 uploaded_size_bytes = NULL,
                 uploaded_sha256 = NULL,
                 error_code = ?,
                 error_detail = ?,
                 updated_at = clock_timestamp()
             WHERE id = ?
               AND task_kind = ?
               AND status = 'uploaded'
               AND work_id IN (
                   SELECT id FROM prc_process_work
                   WHERE procurement_id = ? AND stage = ? AND state = 'running'
               )",
            [$errorCode, $detail, $taskId, DesktopDownloadTask::KIND_DETAIL_PART, $procurementId, $stage],
        );
    }

    /**
     * Ограниченной пачкой завершает активные desktop-задачи, чьи родительские работы уже терминальны.
     * Ссылки на временные блобы очищаются, чтобы GC освободил хранилище.
     */
    public function reconcileTerminalOwnerTasks(int $limit = 50): int
    {
        $bounded = max(1, min(200, $limit));

        return $this->transactions->run(static function () use ($bounded): int {
            return DB::affectingStatement(
                "WITH doomed AS (
                    SELECT t.id, w.state AS work_state
                    FROM prc_desktop_download_tasks t
                    JOIN prc_process_work w ON w.id = t.work_id
                    WHERE t.status IN ('pending', 'leased', 'uploaded')
                      AND w.state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                    ORDER BY t.updated_at, t.id
                    LIMIT ?
                    FOR UPDATE OF t SKIP LOCKED
                )
                UPDATE prc_desktop_download_tasks t
                SET status = 'failed',
                    lease_until = NULL,
                    assigned_workstation_id = NULL,
                    assigned_profile_name = NULL,
                    uploaded_blob_id = NULL,
                    uploaded_filename = NULL,
                    uploaded_mime = NULL,
                    uploaded_size_bytes = NULL,
                    uploaded_sha256 = NULL,
                    error_code = 'owner_terminal',
                    error_detail = 'Owning process work reached terminal state: ' || doomed.work_state,
                    updated_at = clock_timestamp()
                FROM doomed
                WHERE t.id = doomed.id",
                [$bounded],
            );
        });
    }

    /**
     * Завершает истёкшие leased задачи, исчерпавшие max_attempts, и один раз будит их deferred-владельца.
     *
     * @param  list<string>  $poolKeys
     */
    private function expireExhaustedLeasesLocked(array $poolKeys, string $directFilterSql): void
    {
        $placeholders = implode(', ', array_fill(0, count($poolKeys), '?'));
        // Pre-read without locking task first to preserve lock order: work -> task.
        $expired = LedgerRow::all(
            "SELECT t.id, t.work_id
             FROM prc_desktop_download_tasks t
             WHERE t.route_profile_key IN ({$placeholders}){$directFilterSql}
               AND t.status = 'leased'
               AND t.lease_until <= clock_timestamp()
               AND t.attempts >= GREATEST(1, COALESCE((t.context_payload->>'max_attempts')::int, 3))
             ORDER BY t.lease_until, t.id
             LIMIT 10",
            $poolKeys,
        );

        foreach ($expired as $row) {
            $taskId = $row->string('id');
            $workId = $row->string('work_id');
            $work = LedgerRow::one(
                'SELECT id, stage, state, generation, transition_seq FROM prc_process_work WHERE id = ? FOR UPDATE',
                [$workId],
            );
            $lockedTask = LedgerRow::one(
                "SELECT id, assigned_workstation_id
                 FROM prc_desktop_download_tasks
                 WHERE id = ?
                   AND status = 'leased'
                   AND lease_until <= clock_timestamp()
                   AND attempts >= GREATEST(1, COALESCE((context_payload->>'max_attempts')::int, 3))
                 FOR UPDATE SKIP LOCKED",
                [$taskId],
            );
            if ($lockedTask === null) {
                continue;
            }
            $workstationId = $lockedTask->nullableString('assigned_workstation_id') ?? 'expired_lease';
            $ownerTerminal = $work === null || self::isTerminalWorkState($work->string('state'));
            $updated = DB::update(
                "UPDATE prc_desktop_download_tasks
                 SET status = 'failed',
                     lease_until = NULL,
                     assigned_workstation_id = NULL,
                     assigned_profile_name = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'leased' AND lease_until <= clock_timestamp()",
                [
                    $ownerTerminal ? 'owner_terminal' : 'lease_attempts_exhausted',
                    $ownerTerminal
                        ? 'Owning process work reached terminal state: '.($work?->string('state') ?? 'missing')
                        : 'Desktop download lease expired and reached maximum claim attempts.',
                    $taskId,
                ],
            );
            if ($updated === 1 && ! $ownerTerminal && $work->string('state') === WorkState::Deferred->value) {
                $this->wakeDeferredWorkLocked($work, 'desktop_download_failed', $taskId, $workstationId);
            }
        }
    }

    private static function isTerminalWorkState(string $state): bool
    {
        return in_array($state, [
            WorkState::Succeeded->value,
            WorkState::FailedItem->value,
            WorkState::Cancelled->value,
            WorkState::Superseded->value,
        ], true);
    }

    /** @return 'not_found'|'forbidden'|'conflict'|null */
    private function checkLeaseAccess(?LedgerRow $task, string $workstationId, string $profileName, int $leaseAttempt): ?string
    {
        if ($task === null) {
            return 'not_found';
        }

        if ($task->string('status') !== 'leased') {
            return 'conflict';
        }

        $ownerWs = $task->nullableString('assigned_workstation_id');
        if ($ownerWs !== $workstationId) {
            return 'forbidden';
        }

        $ownerProfile = $task->nullableString('assigned_profile_name');
        if ($ownerProfile !== $profileName) {
            return 'forbidden';
        }

        if ($task->int('attempts') !== $leaseAttempt || ! $task->bool('lease_active')) {
            return 'conflict';
        }

        return null;
    }

    private function wakeDeferredWorkLocked(LedgerRow $work, string $reasonCode, string $taskId, string $workstationId): void
    {
        $workId = $work->string('id');
        $prevSeq = $work->int('transition_seq');
        $nextSeq = $prevSeq + 1;

        $changed = DB::update(
            "UPDATE prc_process_work
             SET state = 'ready',
                 reason_code = NULL,
                 due_at = NULL,
                 transition_seq = ?,
                 updated_at = clock_timestamp()
             WHERE id = ? AND state = 'deferred' AND transition_seq = ?",
            [$nextSeq, $workId, $prevSeq],
        );

        if ($changed !== 1) {
            throw new \LogicException('Locked deferred work changed during desktop download wake.');
        }

        $this->transitions->recordWork(new TransitionData(
            eventId: ProcessUuid::random(),
            projectionMessageId: ProcessUuid::random(),
            entityId: new ProcessUuid($workId),
            entitySeq: $nextSeq,
            previousState: WorkState::Deferred->value,
            newState: WorkState::Ready->value,
            reasonCode: $reasonCode,
            actor: ActorKind::Worker,
            generation: $work->int('generation'),
            details: [
                'task_id' => $taskId,
                'workstation_id' => $workstationId,
            ],
        ));

        $stage = StageCode::from($work->string('stage'));
        $this->outbox->enqueueFeederWake(ProcessUuid::random(), $this->policy->parentLane($stage));
    }
}
