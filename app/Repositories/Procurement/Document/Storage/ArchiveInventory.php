<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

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
        AND i.payload->'expected'=to_jsonb((SELECT count(*) FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id))
        AND NOT EXISTS (SELECT FROM prc_document_version_runtime_states mv WHERE mv.document_version_id=i.document_version_id
            AND mv.namespace IN ('multivolume_archive_manifest','multivolume_archive_companion'))
        AND i.payload->'children'=(SELECT jsonb_agg(v.document_id ORDER BY v.document_id)
            FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id)
        AND i.payload->>'members_sha256_v1'=
        SQL.self::DIGEST;

    public static function digest(int $versionId): string
    {
        return LedgerRow::one('SELECT '.self::DIGEST.' AS digest FROM (VALUES (?::bigint)) i(document_version_id)', [$versionId])
            ?->string('digest') ?? throw new \LogicException('Missing archive inventory source.');
    }
}
