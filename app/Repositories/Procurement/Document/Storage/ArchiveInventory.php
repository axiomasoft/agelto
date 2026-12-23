<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

/** The inventory row is aliased as i. Eligibility still requires checking every child. */
final class ArchiveInventory
{
    public const string COMPLETE = <<<'SQL'
        i.payload->'complete'='true'::jsonb AND i.payload->'skipped'='0'::jsonb AND i.expires_at IS NULL
        AND i.payload->'exclusions'='[]'::jsonb
        AND i.payload->'expected'=to_jsonb((SELECT count(*) FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id))
        AND NOT EXISTS (SELECT FROM prc_document_version_runtime_states mv WHERE mv.document_version_id=i.document_version_id
            AND mv.namespace IN ('multivolume_archive_manifest','multivolume_archive_companion'))
        AND i.payload->'children'=(SELECT jsonb_agg(v.document_id ORDER BY v.document_id)
            FROM prc_document_versions v WHERE v.parent_version_id=i.document_version_id)
        SQL;
}
