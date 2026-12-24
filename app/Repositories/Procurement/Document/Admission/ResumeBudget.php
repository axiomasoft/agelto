<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Admission;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use Illuminate\Support\Facades\Config;

/** Each admitted prepare converts one estimated workspace, spool and output into actual reservations. */
final class ResumeBudget
{
    public const string SQL = <<<'SQL'
        (WITH occupied AS (
            SELECT DISTINCT w.id,w.document_version_id
            FROM prc_storage_reservations s JOIN prc_process_work w ON w.id=s.work_id
            WHERE s.phase='prepare' AND s.status IN ('reserved','writing','staged','cleaning')
              AND w.stage='prepare' AND w.state='running'
        ), largest AS (
            SELECT v.size_bytes FROM prc_documents d JOIN prc_document_versions v ON v.id=d.current_version_id
            WHERE d.status='downloaded' AND d.removed_at IS NULL AND NOT d.failed_permanently
              AND d.deduplicated_by_document_id IS NULL
              AND NOT EXISTS (SELECT FROM occupied o WHERE o.document_version_id=v.id)
            ORDER BY v.size_bytes DESC
            LIMIT greatest(0,coalesce((SELECT payload::text::int FROM prc_settings WHERE "group"='pipeline_concurrency'
                AND name='prepare_max_parallel'),12)-(SELECT count(*) FROM occupied))
        ) SELECT jsonb_agg(size_bytes)::text FROM largest) AS resume_sources,
        (SELECT payload::text::int FROM prc_settings WHERE "group"='document_acquisition' AND name='archive_max_total_mb') AS unpack_mb,
        (SELECT payload::text::int FROM prc_settings WHERE "group"='document_acquisition' AND name='prepare_artifact_max_bytes') AS artifact_bytes,
        SQL;

    /** Preflight only. One full workspace, output, spool and imported members must fit together. */
    public static function largestArchiveBytes(): int
    {
        $policy = app(PreparePolicy::class);
        $unpacked = ArchiveBudget::resolve()->maxTotalBytes;
        $workspace = $policy->workspaceBytes(Config::integer('documents.download.max_bytes'),
            $unpacked, Config::integer('documents.prepare.raster_batch_bytes'));

        return $workspace + 2 * PreparedArtifactPublisher::resolveArtifactMaxBytes($policy)
            + PrepareWorkspace::SPOOL_PROOF_BYTES + $unpacked;
    }

    /** @return array<string,array{int,int}> Bytes and reservation count by disk. */
    public static function forPending(LedgerRow $row): array
    {
        $sizes = json_decode($row->nullableString('resume_sources') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($sizes) || count($sizes) > 12) {
            throw new \LogicException('Invalid prepare resume estimates.');
        }
        if ($sizes === []) {
            return [];
        }
        $policy = app(PreparePolicy::class);
        $artifact = max($policy->artifactBytes, $row->nullableInt('artifact_bytes') ?? 0);
        $unpack = max(Config::integer('ai.prepare.archive.max_total_mb'), $row->nullableInt('unpack_mb') ?? 0) * 1048576;
        $raster = Config::integer('documents.prepare.raster_batch_bytes');
        $count = count($sizes);
        $temporary = $count * ($artifact + PrepareWorkspace::SPOOL_PROOF_BYTES);
        foreach ($sizes as $size) {
            if (! is_int($size) || $size < 0) {
                throw new \LogicException('Invalid prepare source length.');
            }
            $temporary += $policy->workspaceBytes($size, $unpack, $raster);
        }

        if ($policy->disk === $policy->temporaryDisk) {
            return [$policy->disk => [$temporary + $count * $artifact, 3 * $count]];
        }

        return [$policy->disk => [$count * $artifact, $count], $policy->temporaryDisk => [$temporary, 2 * $count]];
    }
}
