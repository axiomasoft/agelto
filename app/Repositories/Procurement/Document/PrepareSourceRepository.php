<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Prepare\PreparationSourceSuperseded;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Prepare\Archive\MultiVolumeArchiveGroup;
use Illuminate\Support\Facades\DB;

final readonly class PrepareSourceRepository
{
    public function get(int $versionId): PrepareSource
    {
        $r = LedgerRow::one("SELECT d.id AS document_id,d.head_generation,d.current_version_id,v.mime,b.id,b.storage_domain_id,
            encode(b.content_hash,'hex') AS hash,b.disk,b.object_key,b.size_bytes,b.deletion_marked_at IS NOT NULL AS deletion_marked
            FROM prc_document_versions v
            JOIN prc_documents d ON d.id=v.document_id JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE v.id=?", [$versionId]) ?? throw new \LogicException('Verified preparation source missing.');
        if ($r->nullableInt('current_version_id') !== $versionId) {
            throw PreparationSourceSuperseded::forVersion($versionId, $r->int('document_id'), $r->nullableInt('current_version_id'));
        }
        if ($r->bool('deletion_marked')) {
            throw new \LogicException('Verified preparation source missing.');
        }

        return new PrepareSource(new DocumentHead($r->int('document_id'), $r->int('head_generation'), $versionId),
            new BlobReference(new ProcessUuid($r->string('id')), new ProcessUuid($r->string('storage_domain_id')), new ContentHash($r->string('hash')),
                $r->string('disk'), $r->string('object_key'), $r->int('size_bytes')), $r->string('mime'));
    }

    /**
     * Loads sibling documents in the same procurement and parent container that match `$groupKey`.
     *
     * @return list<array{
     *     document_id: int,
     *     version_id: int|null,
     *     filename: string,
     *     volume_index: int,
     *     is_primary: bool,
     *     size_bytes: int|null,
     *     ready: bool,
     *     blob_id: string|null,
     *     storage_domain_id: string|null,
     *     disk: string|null,
     *     object_key: string|null,
     *     content_hash: string|null,
     *     mime: string|null,
     *     head_generation: int
     * }>
     */
    public function findMultiVolumeSiblings(int $procurementId, ?int $parentDocumentId, string $groupKey): array
    {
        $rows = LedgerRow::all(
            "SELECT d.id AS document_id, d.title, d.current_version_id, d.head_generation,
                    v.filename, v.mime,
                    b.id AS blob_id, b.storage_domain_id, b.disk, b.object_key,
                    encode(b.content_hash, 'hex') AS content_hash, b.size_bytes,
                    b.deletion_marked_at IS NOT NULL AS deletion_marked,
                    b.evicted_at IS NOT NULL AS evicted
             FROM prc_documents d
             LEFT JOIN prc_document_versions v ON v.id = d.current_version_id
             LEFT JOIN prc_document_blobs b ON b.id = v.blob_id
             WHERE d.procurement_id = ?
               AND d.parent_document_id IS NOT DISTINCT FROM ?
               AND d.removed_at IS NULL
             ORDER BY d.id",
            [$procurementId, $parentDocumentId],
        );

        $siblings = [];
        foreach ($rows as $row) {
            $name = $row->nullableString('filename') ?? $row->string('title');
            $parsed = MultiVolumeArchiveGroup::parse($name);
            if ($parsed === null || $parsed->groupKey !== $groupKey) {
                continue;
            }
            $versionId = $row->nullableInt('current_version_id');
            $blobId = $row->nullableString('blob_id');
            $ready = $versionId !== null
                && $blobId !== null
                && ! $row->bool('deletion_marked')
                && ! $row->bool('evicted');
            $siblings[] = [
                'document_id' => $row->int('document_id'),
                'version_id' => $versionId,
                'filename' => $parsed->filename,
                'volume_index' => $parsed->volumeIndex,
                'is_primary' => $parsed->isPrimary,
                'size_bytes' => $ready ? $row->nullableInt('size_bytes') : null,
                'ready' => $ready,
                'blob_id' => $ready ? $blobId : null,
                'storage_domain_id' => $ready ? $row->nullableString('storage_domain_id') : null,
                'disk' => $ready ? $row->nullableString('disk') : null,
                'object_key' => $ready ? $row->nullableString('object_key') : null,
                'content_hash' => $ready ? $row->nullableString('content_hash') : null,
                'mime' => $ready ? $row->nullableString('mime') : null,
                'head_generation' => $row->int('head_generation'),
            ];
        }

        return $siblings;
    }

    /**
     * Records the first deferral timestamp once and returns the immutable deadline for waiting on missing volumes.
     */
    public function recordOrGetWaitDeadline(
        int $versionId,
        string $groupKey,
        \DateTimeImmutable $now,
        int $timeoutSeconds,
    ): \DateTimeImmutable {
        $deadline = $now->modify("+{$timeoutSeconds} seconds");
        $payload = json_encode([
            'group_key' => $groupKey,
            'first_deferred_at' => $now->format(\DateTimeInterface::ATOM),
            'deadline_at' => $deadline->format(\DateTimeInterface::ATOM),
        ], JSON_THROW_ON_ERROR);

        DB::insert(
            'INSERT INTO prc_document_version_runtime_states (document_version_id, namespace, payload, expires_at, created_at, updated_at)
             VALUES (?, ?, ?::jsonb, ?, clock_timestamp(), clock_timestamp())
             ON CONFLICT (document_version_id, namespace) DO NOTHING',
            [$versionId, MultiVolumeArchiveGroup::WAIT_NAMESPACE, $payload, $deadline->format(\DateTimeInterface::ATOM)],
        );

        $row = LedgerRow::one(
            'SELECT payload::text AS payload FROM prc_document_version_runtime_states WHERE document_version_id = ? AND namespace = ?',
            [$versionId, MultiVolumeArchiveGroup::WAIT_NAMESPACE],
        );
        if ($row === null) {
            return $deadline;
        }
        $decoded = json_decode($row->string('payload'), true, flags: JSON_THROW_ON_ERROR);
        $rawDeadline = is_array($decoded) ? ($decoded['deadline_at'] ?? null) : null;

        return is_string($rawDeadline) ? new \DateTimeImmutable($rawDeadline) : $deadline;
    }

    /**
     * Insert-once immutable manifest for a complete multi-volume archive group.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function storeVolumeManifestOnce(int $versionId, array $manifest): void
    {
        $payload = json_encode($manifest, JSON_THROW_ON_ERROR);
        DB::insert(
            'INSERT INTO prc_document_version_runtime_states (document_version_id, namespace, payload, expires_at, created_at, updated_at)
             VALUES (?, ?, ?::jsonb, NULL, clock_timestamp(), clock_timestamp())
             ON CONFLICT (document_version_id, namespace) DO NOTHING',
            [$versionId, MultiVolumeArchiveGroup::MANIFEST_NAMESPACE, $payload],
        );
    }

    /**
     * Reads and validates the immutable multi-volume manifest for `$versionId`, if any.
     *
     * @return array{schema_version: int, group_key: string, scheme: string, format: string, parent_document_id: int, parent_version_id: int, total_bytes: int, volumes: list<array{document_id: int, version_id: int, volume_index: int, is_primary: bool, filename: string, blob_id: string, storage_domain_id: string, disk: string, object_key: string, content_hash: string, size_bytes: int}>}|null
     */
    public function getVolumeManifest(int $versionId): ?array
    {
        $row = LedgerRow::one(
            'SELECT payload::text AS payload FROM prc_document_version_runtime_states WHERE document_version_id = ? AND namespace = ?',
            [$versionId, MultiVolumeArchiveGroup::MANIFEST_NAMESPACE],
        );
        if ($row === null) {
            return null;
        }
        $decoded = json_decode($row->string('payload'), true);
        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return MultiVolumeArchiveGroup::validateManifestPayload($decoded);
    }

    /**
     * Insert-once marker linking a companion volume version back to its primary archive version.
     *
     * @param  array<string, mixed>  $marker
     */
    public function storeCompanionMarkerOnce(int $versionId, array $marker): void
    {
        $payload = json_encode($marker, JSON_THROW_ON_ERROR);
        DB::insert(
            'INSERT INTO prc_document_version_runtime_states (document_version_id, namespace, payload, expires_at, created_at, updated_at)
             VALUES (?, ?, ?::jsonb, NULL, clock_timestamp(), clock_timestamp())
             ON CONFLICT (document_version_id, namespace) DO NOTHING',
            [$versionId, MultiVolumeArchiveGroup::COMPANION_NAMESPACE, $payload],
        );
    }
}
