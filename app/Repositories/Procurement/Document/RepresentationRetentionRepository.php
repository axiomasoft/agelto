<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Storage\RepresentationRetentionCandidate;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\Storage\RetentionStorageSnapshot;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\Retention\RetentionPlatforms;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Освобождает ссылку только после замены. Физические объекты обрабатывает DocumentStorageReconciler. */
final readonly class RepresentationRetentionRepository
{
    public function __construct(private StorageCapacityRepository $capacity, private ProcessTransaction $transactions) {}

    /** @return list<RepresentationRetentionCandidate> */
    public function candidates(int $days, int $limit, int $afterId = 0): array
    {
        $selection = self::selection();
        $bindings = self::bindings($days);
        $rows = LedgerRow::all($selection.' AND x.id>? ORDER BY x.id LIMIT ?', [...$bindings, $afterId, $limit]);
        if ($afterId > 0 && count($rows) < $limit) {
            $rows = array_merge($rows, LedgerRow::all($selection.' AND x.id<=? ORDER BY x.id LIMIT ?', [...$bindings, $afterId, $limit - count($rows)]));
        }

        return array_map(self::candidate(...), $rows);
    }

    /** Проверку байтов замены до начала транзакции выполняет DocumentRepresentationEviction. */
    public function retireVerified(RepresentationRetentionCandidate $candidate, int $days): bool
    {
        if (Config::boolean('intel.ir.enabled')
            && app(DocumentIrProof::class)->recover($candidate->versionId, $candidate->sourceHash, $candidate->replacement->hash->hex) === null) {
            return false;
        }

        return $this->transactions->run(function () use ($candidate, $days): bool {
            $id = $candidate->id;
            $this->capacity->lockDomains([$candidate->domainId, $candidate->replacement->domainId]);
            LedgerRow::one('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$candidate->documentId]);
            LedgerRow::one('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$candidate->versionId]);
            RetentionStorageSnapshot::lock($candidate->blobId, $candidate->replacement->id);
            LedgerRow::all('SELECT id FROM prc_document_representations WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [$id, $candidate->replacementId]);

            $row = LedgerRow::one(self::selection().' AND x.id=?', [...self::bindings($days), $id]);
            if ($row === null || self::candidate($row) != $candidate
                || (Config::boolean('intel.ir.enabled') && ! EstimatePublicationReceipt::matches($candidate->runId->value))) {
                return false;
            }

            // Триггер повторяет проверку срока и ссылок в том же операторе, который архивирует снимок.
            DB::selectOne("SELECT set_config('agelto.retire_representation',?,true), set_config('agelto.representation_days',?,true)", [(string) $id, (string) $days]);

            return DB::delete('DELETE FROM prc_document_representations WHERE id=?', [$id]) === 1;
        });
    }

    private static function candidate(LedgerRow $row): RepresentationRetentionCandidate
    {
        return new RepresentationRetentionCandidate(
            id: $row->int('expired_id'),
            documentId: $row->int('document_id'),
            versionId: $row->int('version_id'),
            sourceHash: $row->string('source_hash'),
            blobId: new ProcessUuid($row->string('expired_blob_id')),
            domainId: new ProcessUuid($row->string('domain_id')),
            runId: new ProcessUuid($row->string('run_id')),
            replacementId: $row->int('replacement_id'),
            replacement: ArtifactRepository::reference($row),
            replacementGeneration: $row->int('deletion_generation'),
            storageRevision: $row->string('storage_revision'),
        );
    }

    /** @return list<int|string> */
    private static function bindings(int $days): array
    {
        // Before scoped GC, TTL operated on all platforms. Explicit selection can only narrow it.
        return Config::get('documents.retention.platforms') === null ? [$days] : [$days, RetentionPlatforms::configured()->binding()];
    }

    private static function selection(): string
    {
        $strict = Config::boolean('intel.ir.enabled') ? 'TRUE' : 'FALSE';
        $platforms = Config::get('documents.retention.platforms') === null ? ''
            : 'JOIN prc_platforms pl ON pl.id=d.platform_id AND pl.code IN (SELECT jsonb_array_elements_text(?::jsonb))';
        $storageRevision = RetentionStorageSnapshot::REVISION_SQL;
        $noAnalysisReferences = ArtifactGcRepository::NO_ANALYSIS_REFERENCES_SQL;

        return <<<SQL
            SELECT encode(v.content_hash,'hex') AS source_hash, x.id AS expired_id, x.document_id, x.version_id, x.blob_id AS expired_blob_id, x.domain_id,
                   a.id AS run_id, r.id AS replacement_id, rb.*, encode(rb.content_hash,'hex') AS hash,
                   jsonb_build_array({$storageRevision}, proof.payload)::text AS storage_revision
            FROM prc_expirable_representations(?) x
            JOIN prc_document_representations previous ON previous.id=x.id
            JOIN prc_documents d ON d.id=x.document_id
            {$platforms}
            JOIN prc_document_versions v ON v.id=x.version_id
            JOIN prc_analysis_runs a ON a.id=v.published_analysis_run_id
                AND a.expected_document_head_generation=d.head_generation AND a.expected_analysis_generation=v.analysis_generation
            JOIN prc_document_representations r ON r.id=a.representation_id
                AND r.coverage_manifest_schema_version=1
                AND COALESCE(r.coverage_manifest->'quality_label','"complete"'::jsonb)='"complete"'::jsonb
            JOIN prc_document_blobs rb ON rb.id=r.blob_id AND rb.disk=r.disk AND rb.object_key=r.storage_path
                AND rb.verified_at IS NOT NULL AND rb.evicted_at IS NULL
            LEFT JOIN prc_storage_reservations rs ON rs.id=rb.id
            JOIN prc_document_blobs b ON b.id=x.blob_id
            JOIN prc_storage_reservations s ON s.id=b.id
            LEFT JOIN prc_document_version_runtime_states proof ON proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
            WHERE ((NOT {$strict} AND proof.id IS NULL AND previous.meta->'ir_required' IS DISTINCT FROM 'true'::jsonb
                AND r.meta->'ir_required' IS DISTINCT FROM 'true'::jsonb) OR ({$strict} AND proof.expires_at IS NULL AND proof.payload @> '{"exact":true,"structure_checked":true}'::jsonb
                AND proof.payload->>'source'=encode(v.content_hash,'hex') AND proof.payload->>'prepared'=encode(r.content_hash,'hex')))
              AND (rs.id IS NULL OR (rs.status='transferred' AND rs.repair_attempt_id IS NULL
                AND rs.disk=rb.disk AND rs.object_key=rb.object_key AND rs.domain_id=rb.storage_domain_id))
              AND {$noAnalysisReferences}
            SQL;
    }
}
