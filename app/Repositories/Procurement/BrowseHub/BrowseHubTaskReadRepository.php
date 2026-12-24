<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;

final readonly class BrowseHubTaskReadRepository
{
    // The daemon repeats config polls, but only sends ACK when the generation changes.
    // A missing desired_running belongs to a manually managed profile.
    public const string AVAILABLE_PROFILE = <<<'SQL'
        w.enabled AND b.apply_status = 'applied'
        AND b.desired_generation = b.applied_generation
        AND (b.metadata->'desired_running' IS NULL OR b.metadata->'desired_running' = 'true'::jsonb)
        AND greatest(w.last_seen_at, b.last_seen_at) >= clock_timestamp() - interval '5 minutes'
        SQL;

    /** @return list<LedgerRow> */
    public function appliedProfiles(string $platformCode): array
    {
        $bindings = SchemaTables::table('profile_bindings');
        $workstations = SchemaTables::table('workstations');

        return LedgerRow::all(
            "SELECT b.workstation_id, b.profile_name, w.route_pool_key,
                    b.route_ref, b.binding_revision, b.desired_generation, b.applied_generation,
                    COALESCE(b.metadata->'allow_direct' = 'true'::jsonb, false) AS allows_direct
             FROM {$bindings} b
             JOIN {$workstations} w ON w.id = b.workstation_id
             WHERE ".self::AVAILABLE_PROFILE."
               AND (b.namespace IS NULL OR b.namespace = '' OR b.namespace = ?)
             ORDER BY b.workstation_id, b.profile_name",
            [$platformCode],
        );
    }

    /** Учитываем все пулы и возврат просроченной аренды внутри claimNext. */
    public function mayHaveWork(): bool
    {
        $tasks = SchemaTables::table('tasks');

        return DB::table($tasks)->useWritePdo()
            ->whereRaw("(status = 'pending' AND updated_at > clock_timestamp() - make_interval(secs => ?))
                        OR (status = 'leased' AND lease_until < clock_timestamp())",
                [AgeltoProcessCoreTaskGate::PENDING_TIMEOUT_SECONDS])
            ->exists();
    }

    public function documentPlatform(int $documentId): ?string
    {
        return LedgerRow::one(
            'SELECT p.code FROM prc_documents d JOIN prc_platforms p ON p.id = d.platform_id WHERE d.id = ?',
            [$documentId],
        )?->string('code');
    }

    public function linkForTask(string $taskId): ?LedgerRow
    {
        return LedgerRow::one('SELECT task_kind, document_id FROM prc_browsehub_task_links WHERE task_id = ?', [$taskId]);
    }

    public function activeTaskForWork(string $workId): ?LedgerRow
    {
        $tasksTable = SchemaTables::table('tasks');

        $taskStatusActive = TaskStatusSql::ACTIVE;

        return LedgerRow::one(
            "SELECT t.id, l.task_kind, t.status, t.target_url AS source_url, t.attempts,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    (t.lease_until IS NOT NULL AND t.lease_until > clock_timestamp()) AS lease_active,
                    t.context_payload::text AS context_payload
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ? AND l.is_active AND t.status IN ({$taskStatusActive})
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT 1",
            [$workId],
        );
    }

    public function latestTaskForWork(string $workId): ?LedgerRow
    {
        $tasksTable = SchemaTables::table('tasks');

        $taskFailed = TaskStatus::Failed->value;
        $taskKindDocument = TaskKind::Document->value;
        $taskStatusActive = TaskStatusSql::ACTIVE;

        return LedgerRow::one(
            "SELECT t.id, t.status, t.route_pool_key AS route_profile_key,
                    t.target_url AS source_url,
                    t.context_payload->>'access_descriptor_version' AS descriptor_version,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    t.artifact_filename AS uploaded_filename,
                    t.artifact_mime AS uploaded_mime,
                    t.artifact_size_bytes AS uploaded_size_bytes,
                    encode(t.artifact_sha256, 'hex') AS uploaded_sha256_hex,
                    t.error_code
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ? AND l.task_kind = '{$taskKindDocument}' AND (l.is_active OR t.status = '{$taskFailed}')
             ORDER BY CASE WHEN t.status IN ({$taskStatusActive}) THEN 0 ELSE 1 END ASC,
                      t.created_at DESC,
                      t.id DESC
             LIMIT 1",
            [$workId],
        );
    }

    public function taskStatus(?string $taskId, string $workId): ?string
    {
        $tasksTable = SchemaTables::table('tasks');

        if ($taskId !== null && $taskId !== '') {
            $status = DB::table($tasksTable.' as t')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
                ->where('t.id', $taskId)
                ->where('l.work_id', $workId)
                ->where('l.task_kind', TaskKind::Document->value)
                ->whereRaw("(l.is_active OR t.status IN ('".TaskStatus::Failed->value."', '".TaskStatus::Consumed->value."'))")
                ->value('t.status');
            if (is_string($status) && $status !== '') {
                return $status;
            }
        }

        $activeStatus = DB::table($tasksTable.' as t')
            ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
            ->where('l.work_id', $workId)
            ->where('l.is_active', true)
            ->where('l.task_kind', TaskKind::Document->value)
            ->whereIn('t.status', [TaskStatus::Pending->value, TaskStatus::Leased->value, TaskStatus::Uploaded->value])
            ->value('t.status');

        return is_string($activeStatus) && $activeStatus !== '' ? $activeStatus : null;
    }

    public function latestListingTaskForWork(
        string $workId,
        string $taskKind = TaskKind::ListingCsv->value,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): ?LedgerRow {
        $tasksTable = SchemaTables::table('tasks');
        $selectColumns = "SELECT t.id, t.status, t.route_pool_key AS route_profile_key,
                    t.target_url AS source_url, t.attempts,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    t.artifact_filename AS uploaded_filename,
                    t.artifact_mime AS uploaded_mime,
                    t.artifact_size_bytes AS uploaded_size_bytes,
                    encode(t.artifact_sha256, 'hex') AS uploaded_sha256_hex,
                    t.error_code, t.error_detail, t.context_payload::text AS context_payload
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id AND (l.is_active OR t.status = '".TaskStatus::Failed->value."')";

        if ($readingKey !== null) {
            $taskUploaded = TaskStatus::Uploaded->value;
            $taskLeased = TaskStatus::Leased->value;
            $taskPending = TaskStatus::Pending->value;
            $taskFailed = TaskStatus::Failed->value;
            $taskStatusActive = TaskStatusSql::ACTIVE;
            $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;
            $byKey = LedgerRow::one(
                $selectColumns."
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.context_payload->>'reading_key' = ?
                   AND t.status IN ('{$taskPending}', '{$taskLeased}', '{$taskUploaded}', '{$taskFailed}')
                   AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})
                 ORDER BY CASE WHEN t.status IN ({$taskStatusActive}) THEN 0 ELSE 1 END ASC,
                          t.created_at DESC,
                          t.id DESC
                 LIMIT 1",
                [$workId, $taskKind, $readingKey],
            );
            if ($byKey !== null) {
                return $byKey;
            }
        }

        if ($sourceUrl !== null) {
            $taskUploaded = TaskStatus::Uploaded->value;
            $taskLeased = TaskStatus::Leased->value;
            $taskPending = TaskStatus::Pending->value;
            $taskFailed = TaskStatus::Failed->value;
            $taskStatusActive = TaskStatusSql::ACTIVE;
            $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;

            return LedgerRow::one(
                $selectColumns."
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.target_url = ?
                   AND (?::text IS NULL OR t.context_payload->>'reading_key' IS NULL)
                   AND t.status IN ('{$taskPending}', '{$taskLeased}', '{$taskUploaded}', '{$taskFailed}')
                   AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})
                 ORDER BY CASE WHEN t.status IN ({$taskStatusActive}) THEN 0 ELSE 1 END ASC,
                          t.created_at DESC,
                          t.id DESC
                 LIMIT 1",
                [$workId, $taskKind, $sourceUrl, $readingKey],
            );
        }

        $taskStatusActive = TaskStatusSql::ACTIVE;
        $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;

        return LedgerRow::one(
            $selectColumns."
             WHERE l.work_id = ? AND l.task_kind = ?
               AND (?::text IS NULL OR t.context_payload->>'reading_key' IS NULL)
               AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})
             ORDER BY CASE WHEN t.status IN ({$taskStatusActive}) THEN 0 ELSE 1 END ASC,
                      t.created_at DESC,
                      t.id DESC
             LIMIT 1",
            [$workId, $taskKind, $readingKey],
        );
    }

    public function countFailedListingTasksForWork(
        string $workId,
        string $taskKind = TaskKind::ListingCsv->value,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->aggregateFailedMetric($workId, $taskKind, $sourceUrl, $readingKey, 'count(*)');
    }

    public function countPhysicalClaimsForReading(
        string $workId,
        string $taskKind = TaskKind::ListingCsv->value,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->aggregateFailedMetric($workId, $taskKind, $sourceUrl, $readingKey, 'COALESCE(SUM(t.attempts), 0)');
    }

    private function aggregateFailedMetric(
        string $workId,
        string $taskKind,
        ?string $sourceUrl,
        ?string $readingKey,
        string $aggregateSql,
    ): int {
        $tasksTable = SchemaTables::table('tasks');

        if ($readingKey !== null) {
            $taskFailed = TaskStatus::Failed->value;
            $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;

            return LedgerRow::one(
                "SELECT {$aggregateSql}::bigint AS total
                 FROM {$tasksTable} t
                 JOIN prc_browsehub_task_links l ON l.task_id = t.id
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.status = '{$taskFailed}'
                   AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})
                   AND (
                       t.context_payload->>'reading_key' = ?
                       OR (t.context_payload->>'reading_key' IS NULL AND (?::text IS NULL OR t.target_url = ?))
                   )",
                [$workId, $taskKind, $readingKey, $sourceUrl, $sourceUrl],
            )?->int('total') ?? 0;
        }

        if ($sourceUrl !== null) {
            $taskFailed = TaskStatus::Failed->value;
            $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;

            return LedgerRow::one(
                "SELECT {$aggregateSql}::bigint AS total
                 FROM {$tasksTable} t
                 JOIN prc_browsehub_task_links l ON l.task_id = t.id
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.target_url = ? AND t.status = '{$taskFailed}'
                   AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})",
                [$workId, $taskKind, $sourceUrl],
            )?->int('total') ?? 0;
        }

        $taskFailed = TaskStatus::Failed->value;
        $taskStatusObsoleteErrors = TaskStatusSql::OBSOLETE_ERRORS;

        return LedgerRow::one(
            "SELECT {$aggregateSql}::bigint AS total
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ? AND l.task_kind = ? AND t.status = '{$taskFailed}'
               AND COALESCE(t.error_code, '') NOT IN ({$taskStatusObsoleteErrors})",
            [$workId, $taskKind],
        )?->int('total') ?? 0;
    }

    public function listingBlockId(string $workId): ?string
    {
        return LedgerRow::one(
            'SELECT crawl_block_id FROM prc_process_work WHERE id = ?',
            [$workId],
        )?->nullableString('crawl_block_id');
    }

    public function uploadedBlob(string $blobId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT *, encode(content_hash, 'hex') AS hash
             FROM prc_document_blobs
             WHERE id = ?",
            [$blobId],
        );
    }
}
