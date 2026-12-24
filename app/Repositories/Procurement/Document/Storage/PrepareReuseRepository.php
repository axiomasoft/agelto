<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\PreparePolicy;

final readonly class PrepareReuseRepository
{
    /** @return list<LedgerRow> */
    public function candidates(PrepareSource $source, ContentHash $preparationRecipeHash, PreparePolicy $effectivePolicy, string $resolvedRulesHash): array
    {
        $kindText = RepresentationKind::Text->value;
        $kindTextGrid = RepresentationKind::TextGrid->value;
        $kindStructuredXml = RepresentationKind::StructuredXml->value;

        return LedgerRow::all(
            "SELECT r.id, r.kind, r.blob_id, b.storage_domain_id, sd.domain_key,
                    encode(r.content_hash, 'hex') AS repr_hash,
                    encode(b.content_hash, 'hex') AS blob_hash,
                    r.range_key, r.tool_version, r.coverage_manifest::text AS coverage_manifest,
                    r.coverage_manifest_schema_version, r.storage_path, r.disk,
                    r.size_bytes, b.size_bytes AS blob_size_bytes,
                    r.page_count, r.token_estimate, r.mime, r.meta::text AS meta_json
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             JOIN prc_document_blobs b ON b.id = r.blob_id
             JOIN prc_storage_domains sd ON sd.id = b.storage_domain_id
             WHERE v.content_hash = decode(?, 'hex')
               AND r.preparation_recipe_hash IN (decode(?, 'hex'), decode(?, 'hex'))
               AND r.range_key = 'complete'
               AND r.document_version_id <> ?
               AND r.coverage_manifest_schema_version = 1
               AND b.deletion_marked_at IS NULL
               AND sd.domain_key = ?
               AND b.disk = ?
               AND r.disk = b.disk
               AND r.storage_path = b.object_key
               AND r.size_bytes = b.size_bytes
               AND r.content_hash = b.content_hash
               AND r.meta->>'rules_hash' = ?
               AND NOT EXISTS (
                   SELECT 1 FROM prc_document_versions cv
                   WHERE cv.parent_version_id = v.id
               )
               AND CASE WHEN jsonb_typeof(r.coverage_manifest->'complete') = 'boolean'
                        THEN (r.coverage_manifest->>'complete')::boolean ELSE false END
             ORDER BY CASE r.kind
                 WHEN '{$kindStructuredXml}' THEN 1
                 WHEN '{$kindTextGrid}' THEN 2
                 WHEN '{$kindText}' THEN 3
                 ELSE 4
             END, r.id DESC
             LIMIT 5",
            [
                $source->blob->hash->hex,
                $preparationRecipeHash->hex,
                PreparePolicy::representationRecipe($preparationRecipeHash, RepresentationKind::TextGrid, ['rules_hash' => $resolvedRulesHash])->hex,
                $source->head->versionId,
                $effectivePolicy->durableDomain,
                $effectivePolicy->disk,
                $resolvedRulesHash,
            ],
        );
    }

    public function version(int $versionId): ?DocumentVersion
    {
        return DocumentVersion::query()->find($versionId);
    }

    public function withDocument(int $versionId): ?DocumentVersion
    {
        return DocumentVersion::query()->with('document')->find($versionId);
    }
}
