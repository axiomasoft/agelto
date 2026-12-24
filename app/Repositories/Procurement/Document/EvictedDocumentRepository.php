<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Document\StorageReservationStatus;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Document\Storage\RetentionStorageSnapshot;
use App\Repositories\Procurement\Document\Storage\VerifiedPublication;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\RetentionPlatforms;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Проверки после подтверждённого удаления оригинала. Отсутствие файла само по себе ничего не разрешает. */
final readonly class EvictedDocumentRepository
{
    public const string SCREENINGS_SQL = <<<'SQL'
        CASE WHEN d.status='prepared' THEN (SELECT jsonb_agg(jsonb_build_object(
                       'id',h.id, 'current',h.id=a.id, 'active',x.superseded_at IS NULL,
                       'type',x.document_type, 'projection',x.result, 'source',h.screening_result,
                       'schema',h.screening_result_schema_version, 'disposition',h.screening_disposition
                   ) ORDER BY h.id,x.id)::text
                    FROM prc_analysis_runs h LEFT JOIN prc_ai_analyses x ON x.analysis_run_id=h.id AND x.document_version_id=v.id AND x.step='screening'
                    WHERE h.document_version_id=v.id) END
        SQL;

    public function __construct(private StorageCapacityRepository $capacity, private ProcessTransaction $transactions) {}

    public function archiveReleased(int $versionId, BlobRetentionPolicy $policy, bool $verifyBytes = false): bool
    {
        // Legacy expansions and skipped files lack evidence for releasing the parent.
        $inventory = ArchiveInventory::RELEASABLE;
        if (LedgerRow::one(<<<SQL
            SELECT i.document_version_id
            FROM prc_document_version_runtime_states i
            WHERE i.document_version_id=? AND i.namespace='archive_inventory'
              AND ({$inventory})
            SQL, [$versionId]) === null) {
            return false;
        }
        $strict = Config::boolean('intel.ir.enabled');
        $proof = RetentionStorageSnapshot::proof();
        $decision = $this->decision($policy);
        $owners = self::OWNER_SQL;
        $rows = LedgerRow::all(<<<SQL
            SELECT d.status, v.id AS version_id, encode(v.content_hash,'hex') AS source_hash,
                original.evicted_at IS NOT NULL AS evicted, (proof.payload IS NOT NULL OR rep.meta->'ir_required' IS NOT DISTINCT FROM 'true'::jsonb) AS has_proof,
                COALESCE(v.content_hash=rep.content_hash AND {$proof}
                    AND proof.payload->>'prepared'=encode(rep.content_hash,'hex'),false) AS exact,
                {$decision}
            FROM prc_document_versions v
            {$owners}
            LEFT JOIN prc_document_version_runtime_states proof ON proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
            WHERE v.parent_version_id=?
            SQL, [$versionId]);
        if ($rows === []) {
            return false;
        }
        foreach ($rows as $row) {
            if (! $row->bool('evicted') || ! self::eligible($row) || ($strict ? ! $row->bool('exact') : $row->bool('has_proof'))) {
                return false;
            }
            if ($strict && $verifyBytes && app(DocumentIrProof::class)->recover(
                $row->int('version_id'), $row->string('source_hash'), $row->string('repr_hash'),
            ) === null) {
                return false;
            }
        }

        return true;
    }

    private const string OWNER_SQL = <<<'SQL'
        JOIN prc_documents d ON d.id=v.document_id
        JOIN prc_document_blobs original ON original.id=v.blob_id
        LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id AND a.document_version_id=v.id
            AND a.expected_document_head_generation=d.head_generation AND a.expected_analysis_generation=v.analysis_generation
        LEFT JOIN prc_document_representations rep ON rep.id=a.representation_id AND rep.document_version_id=v.id AND rep.content_hash=a.representation_hash
        LEFT JOIN prc_documents parent ON parent.id=d.parent_document_id
        LEFT JOIN prc_document_versions pv ON pv.id=v.parent_version_id
        SQL;

    private function decision(BlobRetentionPolicy $policy): string
    {
        $published = VerifiedPublication::predicate($policy);
        $fields = VerifiedPublication::FIELDS;
        $screenings = self::SCREENINGS_SQL;

        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $subjectDocumentVersions = SubjectKind::DocumentVersion->value;
        $subjectDocuments = SubjectKind::Document->value;
        $intentTerminal = IntentState::Terminal->value;
        $reservationTransferred = StorageReservationStatus::Transferred->value;
        $workStateTerminal = WorkStateSql::TERMINAL;

        return <<<SQL
        {$screenings} AS screenings, encode(rep.content_hash,'hex') AS repr_hash,
        COALESCE({$published},false) AS verified_publication, {$fields},
        concat_ws(' ',d.title,d.kind,v.filename,d.extension,v.extension,v.normalized_entry_path,parent.title,pv.filename) AS names,
        COALESCE((d.current_version_id=v.id AND d.removed_at IS NULL
          AND d.retention_pinned_at IS NULL AND parent.retention_pinned_at IS NULL
          AND (v.parent_version_id IS NULL OR (parent.id=pv.document_id AND parent.current_version_id=pv.id
              AND parent.platform_id=d.platform_id AND parent.procurement_id=d.procurement_id))
          AND NOT EXISTS (SELECT FROM prc_storage_reservations os WHERE os.id=original.id
              AND (os.status<>'{$reservationTransferred}' OR os.repair_attempt_id IS NOT NULL))
          AND ({$published} OR NOT EXISTS (SELECT FROM prc_estimates e WHERE e.document_version_id=v.id))
          AND NOT EXISTS (SELECT FROM prc_ai_fixtures f WHERE f.document_id=d.id)
          AND NOT EXISTS (SELECT FROM prc_analysis_runs h WHERE h.document_version_id=v.id AND (
              (h.publication_status='published' AND h.id IS DISTINCT FROM a.id) OR h.run_role<>'default' OR h.reused_from_run_id IS NOT NULL
              OR EXISTS (SELECT FROM prc_analysis_runs reused WHERE reused.reused_from_run_id=h.id)))
          AND NOT EXISTS (SELECT FROM prc_ai_analyses x WHERE x.document_version_id=v.id AND (
              (x.step<>'screening' AND (a.publication_status IS DISTINCT FROM 'published' OR x.analysis_run_id IS DISTINCT FROM a.id)) OR x.status<>'succeeded' OR x.finished_at IS NULL OR x.review_status='rejected'))
          AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.state<>'{$intentTerminal}' AND (
              (i.subject_kind='{$subjectDocuments}' AND i.subject_id=d.id::text)
              OR (i.subject_kind='{$subjectDocumentVersions}' AND i.subject_id=v.id::text)))
          AND NOT EXISTS (SELECT FROM prc_process_runs m WHERE m.trigger_key LIKE 'document-analysis:%'
              AND m.discovery_outcome='{$discoveryCollecting}' AND m.configuration_snapshot->>'document_id'=d.id::text)
          AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.state NOT IN ({$workStateTerminal})
              AND (w.document_id=d.id OR w.document_version_id=v.id OR w.analysis_run_id=a.id))
          AND NOT EXISTS (SELECT FROM prc_process_work w JOIN prc_analysis_runs h ON h.id=w.analysis_run_id
              WHERE h.document_version_id=v.id
              AND w.state NOT IN ('succeeded','failed_item','cancelled','superseded'))
          AND NOT EXISTS (SELECT FROM prc_process_work w JOIN prc_analysis_windows win ON win.id=w.analysis_window_id
              JOIN prc_analysis_runs h ON h.id=win.run_id WHERE h.document_version_id=v.id
              AND w.state NOT IN ({$workStateTerminal}))
          AND (a.publication_status IS DISTINCT FROM 'published' OR {$published})
        ),false) AS safe
        SQL;
    }

    private static function confirmed(LedgerRow $row, BlobRetentionPolicy $policy): bool
    {
        return $row->string('status') === DocumentStatus::Prepared->value
            && $policy->confirmedNonEstimate($row->string('names'), $row->nullableString('screenings') ?? '');
    }

    /** @return array<int, LedgerRow|null> Курсор продвигают также строки с противоречивым анализом. */
    public function representations(int $limit, int $after = 0, ?int $versionId = null, int $hours = 0): array
    {
        $filter = $versionId === null ? '' : ' AND v.id=?';
        $bindings = [RetentionPlatforms::configured()->binding()];
        if ($versionId !== null) {
            $bindings[] = $versionId;
        }
        $sql = $this->selection($hours).$filter;
        $rows = LedgerRow::all($sql.' AND r.id>? ORDER BY r.id LIMIT ?', [...$bindings, $after, $limit]);
        if ($after > 0 && count($rows) < $limit) {
            $rows = [...$rows, ...LedgerRow::all($sql.' AND r.id<=? ORDER BY r.id LIMIT ?', [...$bindings, $after, $limit - count($rows)])];
        }

        $candidates = [];
        foreach ($rows as $row) {
            $candidates[$row->int('representation_id')] = self::eligible($row) ? $row : null;
        }

        return $candidates;
    }

    private static function eligible(LedgerRow $row): bool
    {
        return $row->bool('safe') && ($row->bool('verified_publication')
            ? VerifiedPublication::completeAnchors($row)
            : self::confirmed($row, new BlobRetentionPolicy(RetentionMode::AfterProcessing)));
    }

    public function claimRepresentation(LedgerRow $candidate, int $hours = 0): ?BlobDeletion
    {
        if (Config::boolean('intel.ir.enabled')
            && app(DocumentIrProof::class)->recover($candidate->int('version_id'), $candidate->string('source_hash'), $candidate->string('hash')) === null) {
            return null;
        }

        return $this->transactions->run(function () use ($candidate, $hours): ?BlobDeletion {
            $blob = ArtifactRepository::reference($candidate);
            $this->capacity->lockDomains([$blob->domainId]);
            LedgerRow::all('SELECT id FROM prc_documents WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [$candidate->int('document_id'), $candidate->nullableInt('parent_document_id')]);
            LedgerRow::one('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$candidate->int('version_id')]);
            RetentionStorageSnapshot::lock($blob->id, null);
            $row = LedgerRow::one($this->selection($hours).' AND r.id=?',
                [RetentionPlatforms::configured()->binding(), $candidate->int('representation_id')]);
            if ($row === null || $row != $candidate || ! self::eligible($row)) {
                return null;
            }
            $generation = $row->int('deletion_generation');
            $changed = DB::update('UPDATE prc_document_blobs
                SET deletion_marked_at=clock_timestamp(), deletion_generation=deletion_generation+1
                WHERE id=? AND deletion_marked_at IS NULL AND deletion_generation=?', [$blob->id->value, $generation]);

            return $changed === 1 ? new BlobDeletion($blob, $generation + 1) : null;
        });
    }

    private function selection(int $hours): string
    {
        $strict = Config::boolean('intel.ir.enabled') ? 'TRUE' : 'FALSE';
        $proof = RetentionStorageSnapshot::proof();
        $policy = new BlobRetentionPolicy(RetentionMode::from(Config::string('documents.retention.policy')), $hours);
        $decision = $this->decision($policy);
        $owners = self::OWNER_SQL;
        $noAnalysis = ArtifactGcRepository::NO_ANALYSIS_REFERENCES_SQL;
        $noBrowser = ArtifactGcRepository::noBrowseHubReferencesSql();

        $reservationTransferred = StorageReservationStatus::Transferred->value;
        $workStateTerminal = WorkStateSql::TERMINAL;

        return <<<SQL
            SELECT encode(v.content_hash,'hex') AS source_hash,b.id,b.disk,b.object_key,b.storage_domain_id,b.size_bytes,encode(b.content_hash,'hex') AS hash,
                   b.deletion_generation,r.id AS representation_id,v.id AS version_id,d.id AS document_id,d.status,d.parent_document_id,
                   jsonb_build_array(b.xmin::text,b.ctid::text,s.xmin::text,s.ctid::text,original.deletion_generation,a.id,proof.payload)::text AS revision,
                   {$decision}
            FROM prc_document_representations r
            JOIN prc_document_versions v ON v.id=r.document_version_id
            {$owners}
            JOIN prc_platforms pl ON pl.id=d.platform_id AND pl.code IN (SELECT jsonb_array_elements_text(?::jsonb))
            JOIN prc_document_blobs b ON b.id=r.blob_id AND b.content_hash=r.content_hash AND b.size_bytes=r.size_bytes
                AND b.disk=r.disk AND b.object_key=r.storage_path
            JOIN prc_storage_reservations s ON s.id=b.id AND s.status='{$reservationTransferred}' AND s.repair_attempt_id IS NULL
                AND s.domain_id=b.storage_domain_id AND s.disk=b.disk AND s.object_key=b.object_key
            LEFT JOIN prc_document_version_runtime_states proof ON proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
            WHERE ((NOT {$strict} AND proof.id IS NULL AND r.meta->'ir_required' IS DISTINCT FROM 'true'::jsonb) OR ({$strict} AND {$proof} AND proof.payload->>'prepared'=encode(r.content_hash,'hex')))
              AND original.evicted_at <= clock_timestamp() - make_interval(hours => {$hours}) AND d.status='prepared'
              AND (a.screening_disposition IN ('ignore','retain') OR (a.publication_status='published' AND r.id=rep.id))
              AND b.deletion_marked_at IS NULL AND b.verified_at IS NOT NULL AND b.object_key='documents/uploads/'||b.id||'/object'
              AND r.meta->>'reused_from_representation_id' IS NULL
              AND NOT EXISTS (SELECT FROM prc_document_representations earlier WHERE earlier.blob_id=b.id AND earlier.id<r.id)
              AND NOT EXISTS (SELECT FROM prc_document_representations other WHERE other.meta->>'reused_from_representation_id'=r.id::text
                  OR (other.blob_id=b.id AND (other.document_version_id<>v.id OR other.meta->>'reused_from_representation_id' IS NOT NULL)))
              AND NOT EXISTS (SELECT FROM prc_document_versions other WHERE other.blob_id=b.id)
              AND NOT EXISTS (SELECT FROM prc_ai_fixtures f WHERE f.sha256=encode(b.content_hash,'hex'))
              AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.id=s.work_id AND w.state NOT IN ({$workStateTerminal}))
              AND NOT EXISTS (SELECT FROM prc_outbound_operations o WHERE o.id=s.operation_id AND o.state='open')
              AND {$noAnalysis} AND {$noBrowser}
            SQL;
    }
}
