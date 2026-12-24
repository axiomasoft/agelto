<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Repositories\Procurement\Process\Support\LedgerRow;

/** The inventory row is aliased as i. Eligibility still requires checking every child. */
final class ArchiveInventory
{
    // Bind the member addresses and bytes without duplicating archive paths in runtime state.
    private const string DIGEST = <<<'SQL'
        (SELECT encode(sha256(convert_to(jsonb_build_array(
            parent.id,parent.document_id,encode(parent.content_hash,'hex'),parent.size_bytes,
            (SELECT jsonb_agg(jsonb_build_array(member.id,member.document_id,member.child_ordinal,
                       member.normalized_entry_path,member.archive_entry_path,encode(member.content_hash,'hex'),member.size_bytes)
                       ORDER BY member.id)
             FROM prc_document_versions member WHERE member.parent_version_id=parent.id)
        )::text,'UTF8')),'hex')
        FROM prc_document_versions parent WHERE parent.id=i.document_version_id)
        SQL;

    public const string COMPLETE = <<<'SQL'
        i.payload->'complete'='true'::jsonb AND i.payload->'skipped'='0'::jsonb AND i.expires_at IS NULL
        AND i.payload->'exclusions'='[]'::jsonb
        AND ((i.payload->'coverage' IS NULL AND i.payload->'members' IS NULL)
            OR (i.payload->>'coverage'='complete' AND jsonb_typeof(i.payload->'members')='array'
                AND i.payload->'expected'=to_jsonb(jsonb_array_length(jsonb_path_query_array(i.payload->'members',
                    '$[*] ? (@.status == "read" || @.status == "duplicate")')))))
        AND i.payload->'expected'=to_jsonb((SELECT count(*) FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id))
        AND NOT EXISTS (SELECT FROM prc_document_version_runtime_states mv WHERE mv.document_version_id=i.document_version_id
            AND mv.namespace IN ('multivolume_archive_manifest','multivolume_archive_companion'))
        AND i.payload->'children'=(SELECT jsonb_agg(v.document_id ORDER BY v.document_id)
            FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id)
        AND i.payload->>'members_sha256_v1'=
        SQL.self::DIGEST;

    // Even if every child is restorable, a directory cannot restore the
    // original container, local headers or signatures.
    public const string RELEASABLE = self::COMPLETE." AND i.payload->'directory_only' IS DISTINCT FROM 'true'::jsonb";

    /**
     * Preserve source order even when a resume assigned new child ordinals.
     * Only stable references to names already protected by the document ACL.
     *
     * @return list<array<string,mixed>>
     */
    public static function describe(ExpandedArchiveResult $result, int $depth): array
    {
        if ($result->entries === []) {
            return [];
        }
        $children = [];
        foreach (LedgerRow::all("SELECT id, normalized_entry_path, size_bytes, extension, encode(content_hash,'hex') AS sha
            FROM prc_document_versions WHERE parent_version_id=?", [$result->head->versionId]) as $row) {
            $children[$row->string('normalized_entry_path')] = $row;
        }
        $skip = [];
        foreach ($result->exclusions as $exclusion) {
            $skip[$exclusion['path_sha256']] = $exclusion['reason'] ?? 'skipped';
        }
        $members = [];
        $seen = [];
        foreach ($result->entries as $index => $entry) {
            $key = hash('sha256', $entry->path);
            $child = $children[$entry->path] ?? null;
            $status = match (true) {
                $entry->isDirectory => 'directory',
                isset($skip[$key]) => $skip[$key],
                $child === null || $child->int('size_bytes') !== $entry->declaredSize => 'missing',
                default => 'read',
            };
            $sha = $status === 'read' ? $child?->string('sha') : null;
            $address = 'member:'.($index + 1);
            $member = ['address' => $address, 'depth' => $depth, 'path_sha256' => $key,
                'bytes' => $entry->declaredSize, 'sha256' => $sha,
                'version_id' => $child?->int('id'), 'status' => $status];
            if ($child?->nullableString('extension') === 'zip') {
                $member['nested_zip'] = true;
            }
            if ($sha !== null) {
                if (isset($seen[$sha])) {
                    $member['status'] = 'duplicate';
                    $member['same_as'] = $seen[$sha];
                }
                $seen[$sha] ??= $address;
            }
            $members[] = $member;
        }

        return $members;
    }

    public static function digest(int $versionId): string
    {
        return LedgerRow::one('SELECT '.self::DIGEST.' AS digest FROM (VALUES (?::bigint)) i(document_version_id)', [$versionId])
            ?->string('digest') ?? throw new \LogicException('Missing archive inventory source.');
    }

    public static function currentOwner(int $version): ?LedgerRow
    {
        return LedgerRow::one(<<<'SQL'
            SELECT d.id AS document_id, d.procurement_id, d.platform_id, d.parent_document_id,
                   v.parent_version_id, encode(v.content_hash,'hex') AS sha
              FROM prc_documents d JOIN prc_document_versions v ON v.document_id=d.id AND d.current_version_id=v.id
              JOIN prc_platforms p ON p.id=d.platform_id AND p.is_public
             WHERE d.deduplicated_by_document_id IS NULL AND d.procurement_id IS NOT NULL
               AND v.id=? AND d.removed_at IS NULL AND v.content_hash IS NOT NULL
               AND (NOT EXISTS (SELECT FROM prc_procurement_documents l WHERE l.document_id=d.id)
                    OR EXISTS (SELECT FROM prc_procurement_documents l WHERE l.document_id=d.id
                        AND l.procurement_id=d.procurement_id AND l.removed_at IS NULL))
            SQL, [$version]);
    }

    /** Check the concrete member observation and both heads before dereferencing a child IR. */
    public static function nestedVersion(int $parent, int $ordinal, string $sha): ?int
    {
        return LedgerRow::one(<<<'SQL'
            SELECT child.id
            FROM prc_document_version_runtime_states i
            JOIN prc_document_versions v ON v.id=i.document_version_id
            JOIN prc_documents p ON p.id=v.document_id AND p.current_version_id=v.id AND p.removed_at IS NULL
            JOIN prc_document_versions child ON child.parent_version_id=v.id
            JOIN prc_documents d ON d.id=child.document_id AND d.current_version_id=child.id AND d.removed_at IS NULL
                AND d.parent_document_id=p.id AND d.platform_id IS NOT DISTINCT FROM p.platform_id
                AND d.procurement_id IS NOT DISTINCT FROM p.procurement_id
            WHERE i.document_version_id=? AND i.namespace='archive_inventory' AND i.expires_at IS NULL
              AND encode(child.content_hash,'hex')=?
              AND (i.payload->'members'->(?::int)) @> jsonb_build_object('version_id',child.id,
                'sha256',encode(child.content_hash,'hex'),'bytes',child.size_bytes,'status','read',
                'address',?::text,'path_sha256',encode(sha256(convert_to(child.normalized_entry_path,'UTF8')),'hex'))
            SQL, [$parent, $sha, $ordinal - 1, 'member:'.$ordinal])?->int('id');
    }
}
