<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Storage\BlobDeletion;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Document\StorageReservationStatus;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\ProcurementEventType;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Procurement\Document\Storage\RetentionStorageSnapshot;
use App\Repositories\Procurement\Document\Storage\VerifiedPublication;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Document\CatalogDocumentAccess;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\RetentionPlatforms;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryPath;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Защиты общих ссылок действуют независимо от выбранной политики срока хранения. */
final readonly class BlobRetentionRepository
{
    private const int PAGE_SIZE = 100;

    public function __construct(private StorageCapacityRepository $capacity, private ProcessTransaction $transactions, private CatalogDocumentAccess $access, private EvictedDocumentRepository $evicted) {}

    /**
     * Верхняя граница фиксируется один раз, чтобы обход завершался и при непрерывной загрузке.
     * Строки, отклонённые политикой в PHP, тоже расходуют лимит и сдвигают курсор.
     *
     * @return \Generator<int, BlobRetentionCandidate|null>
     */
    public function scan(BlobRetentionPolicy $policy, int $afterDocument, int $limit = PHP_INT_MAX): \Generator
    {
        $lastId = LedgerRow::one('SELECT max(id) AS id FROM prc_documents')?->nullableInt('id') ?? 0;
        $start = min($lastId, max(0, $afterDocument));
        // OFFSET 0 сохраняет параметризованный план по одному id. Без него PostgreSQL
        // может развернуть LATERAL и повторять полные сканирования до применения LIMIT.
        $selection = $this->selection($policy);
        $sql = <<<SQL
            SELECT candidate.* FROM prc_documents page
            CROSS JOIN LATERAL ({$selection} AND d.id=page.id OFFSET 0) candidate
            WHERE page.id>? AND page.id<=? AND page.status IN ('prepared','expanded')
              AND page.retention_pinned_at IS NULL AND page.removed_at IS NULL
            ORDER BY page.id LIMIT ?
            SQL;
        $platforms = RetentionPlatforms::configured();
        $platform = $platforms->binding();
        foreach ([[$start, $lastId], [0, $start]] as [$cursor, $end]) {
            while ($cursor < $end && $limit > 0) {
                $size = min(self::PAGE_SIZE, $limit);
                $rows = LedgerRow::all($sql, [$platform, $cursor, $end, $size]);
                $targets = [];
                foreach ($rows as $row) {
                    $cursor = $row->int('document_id');
                    $platformId = $row->int('platform_id');
                    $targets[$platformId] ??= $this->targets($platformId);
                    yield $cursor => $this->candidate($row, $policy, $targets[$platformId], $platforms);
                }
                $limit -= count($rows);
                if (count($rows) < $size) {
                    break;
                }
            }
        }
    }

    /** A post-commit callback checks one version, never a scan of all procurements. */
    public function forScreening(int $versionId, BlobRetentionPolicy $policy): ?BlobRetentionCandidate
    {
        if ($policy->mode !== RetentionMode::AfterProcessing || $versionId < 1) {
            return null;
        }
        $row = LedgerRow::one($this->selection($policy)." AND d.status='prepared' AND v.id=?", [RetentionPlatforms::configured()->binding(), $versionId]);

        return $row === null ? null : $this->candidate($row, $policy, $this->targets($row->int('platform_id')));
    }

    /** Выдаём разрешение на один DELETE. Повторное получение помеченного объекта запрещено. */
    public function claim(BlobRetentionCandidate $candidate, BlobRetentionPolicy $policy): ?BlobDeletion
    {
        if (Config::boolean('intel.ir.enabled')) {
            if ($candidate->representation === null) {
                if (! $this->evicted->archiveReleased($candidate->versionId, $policy, verifyBytes: true)) {
                    return null;
                }
            } elseif (app(DocumentIrProof::class)->recover($candidate->versionId, $candidate->blob->hash->hex, $candidate->representation->hash->hex) === null) {
                return null;
            }
        }

        return $this->transactions->run(function () use ($candidate, $policy): ?BlobDeletion {
            $blob = $candidate->blob;
            $domains = [$blob->domainId];
            if ($candidate->representation !== null) {
                $domains[] = $candidate->representation->domainId;
            }
            if ($candidate->archive !== null) {
                $domains[] = $candidate->archive->domainId;
            }
            $this->capacity->lockDomains($domains);
            LedgerRow::one('SELECT id FROM prc_procurements WHERE id=? FOR UPDATE', [$candidate->procurementId]);
            // Keep each lock tier ordered, including when both identities are the same.
            LedgerRow::all('SELECT id FROM prc_documents WHERE id IN (?,?)
                    OR id IN (SELECT document_id FROM prc_document_versions WHERE parent_version_id=?)
                    ORDER BY id FOR UPDATE',
                [$candidate->documentId, $candidate->sourceDocumentId, $candidate->versionId]);
            LedgerRow::all('SELECT id FROM prc_document_versions WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [$candidate->versionId, $candidate->sourceVersionId]);
            $mvManifestRow = $candidate->archive === null ? null : LedgerRow::one(
                "SELECT payload::text AS payload FROM prc_document_version_runtime_states WHERE document_version_id=? AND namespace='multivolume_archive_manifest'",
                [$candidate->sourceVersionId],
            );
            $companionBlobIds = [];
            if ($mvManifestRow !== null) {
                $decoded = json_decode($mvManifestRow->string('payload'), true);
                if (is_array($decoded) && is_array($decoded['volumes'] ?? null)) {
                    $companionDocIds = [];
                    $companionVerIds = [];
                    foreach ($decoded['volumes'] as $vol) {
                        if (is_array($vol) && ($vol['is_primary'] ?? false) === false
                            && is_int($vol['document_id'] ?? null)
                            && is_int($vol['version_id'] ?? null)
                            && is_string($vol['blob_id'] ?? null)) {
                            $companionDocIds[] = $vol['document_id'];
                            $companionVerIds[] = $vol['version_id'];
                            $companionBlobIds[] = $vol['blob_id'];
                        }
                    }
                    if ($companionBlobIds !== []) {
                        sort($companionDocIds, SORT_NUMERIC);
                        sort($companionVerIds, SORT_NUMERIC);
                        sort($companionBlobIds, SORT_STRING);
                        $encodedDocs = json_encode($companionDocIds, JSON_THROW_ON_ERROR);
                        $encodedVers = json_encode($companionVerIds, JSON_THROW_ON_ERROR);
                        $encodedBlobs = json_encode($companionBlobIds, JSON_THROW_ON_ERROR);
                        LedgerRow::all('SELECT id FROM prc_documents WHERE id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb)) ORDER BY id FOR SHARE', [$encodedDocs]);
                        LedgerRow::all('SELECT id FROM prc_document_versions WHERE id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb)) ORDER BY id FOR SHARE', [$encodedVers]);
                        $aliveCompanions = LedgerRow::all(
                            'SELECT id FROM prc_document_blobs WHERE id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb)) AND deletion_marked_at IS NULL AND evicted_at IS NULL ORDER BY id FOR SHARE',
                            [$encodedBlobs],
                        );
                        if (count($aliveCompanions) !== count($companionBlobIds)) {
                            return null;
                        }
                    }
                }
            }
            RetentionStorageSnapshot::lock($blob->id, $candidate->representation?->id, $candidate->archive?->id);
            $row = LedgerRow::one($this->selection($policy).' AND d.id=?', [RetentionPlatforms::configured()->binding(), $candidate->documentId]);
            if ($row === null || $this->candidate($row, $policy, $this->targets($row->int('platform_id'), lock: true)) != $candidate) {
                return null;
            }
            $changed = DB::update('UPDATE prc_document_blobs
                SET deletion_marked_at=clock_timestamp(), deletion_generation=deletion_generation+1
                WHERE id=? AND deletion_marked_at IS NULL AND deletion_generation=?',
                [$blob->id->value, $candidate->generation]);

            return $changed === 1 ? new BlobDeletion($blob, $candidate->generation + 1) : null;
        });
    }

    /** @return list<BlobDeletion> */
    public function uncertain(?ProcessUuid $id = null): array
    {
        $filter = $id === null ? '' : ' AND b.id=?';
        $rows = LedgerRow::all("SELECT b.*, encode(b.content_hash,'hex') AS hash
            FROM prc_document_blobs b
            JOIN prc_storage_reservations s ON s.id=b.id AND s.status='".StorageReservationStatus::Transferred->value."'
                AND s.domain_id=b.storage_domain_id AND s.disk=b.disk AND s.object_key=b.object_key
            WHERE b.deletion_marked_at IS NOT NULL AND b.evicted_at IS NULL
              AND b.object_key='documents/uploads/'||b.id||'/object'
              AND (EXISTS (SELECT FROM prc_document_versions v WHERE v.blob_id=b.id)
                  OR EXISTS (SELECT FROM prc_document_representations r WHERE r.blob_id=b.id))
              {$filter}
            ORDER BY b.deletion_marked_at,b.id LIMIT 100", $id === null ? [] : [$id->value]);

        return array_map(static fn (LedgerRow $row): BlobDeletion => new BlobDeletion(
            ArtifactRepository::reference($row), $row->int('deletion_generation'),
        ), $rows);
    }

    /** Только после проверки целых байтов и подтверждённой остановки предыдущего удаления. */
    public function releaseVerified(BlobDeletion $ticket): void
    {
        $this->transactions->run(function () use ($ticket): void {
            $blob = $ticket->blob;
            $this->capacity->lockDomains([$blob->domainId]);
            if (DB::update("UPDATE prc_document_blobs SET deletion_marked_at=NULL, verified_at=clock_timestamp()
                WHERE id=? AND storage_domain_id=? AND size_bytes=? AND disk=? AND object_key=?
                  AND content_hash=decode(?, 'hex') AND deletion_generation=?
                  AND deletion_marked_at IS NOT NULL AND evicted_at IS NULL",
                [$blob->id->value, $blob->domainId->value, $blob->sizeBytes, $blob->disk,
                    $blob->objectKey, $blob->hash->hex, $ticket->generation]) !== 1) {
                throw new \LogicException('The deletion is no longer pending.');
            }
        });
    }

    /** Учитываем высвобождение места только после подтверждения удаления за пределами транзакции. */
    public function finish(BlobDeletion $ticket): void
    {
        $this->transactions->run(function () use ($ticket): void {
            $blob = $ticket->blob;
            $this->capacity->lockDomains([$blob->domainId]);
            if (DB::update('UPDATE prc_document_blobs SET evicted_at=clock_timestamp()
                WHERE id=? AND storage_domain_id=? AND size_bytes=? AND disk=? AND object_key=?
                  AND deletion_generation=? AND deletion_marked_at IS NOT NULL AND evicted_at IS NULL',
                [$blob->id->value, $blob->domainId->value, $blob->sizeBytes, $blob->disk, $blob->objectKey, $ticket->generation]) !== 1
                || DB::update('UPDATE prc_storage_domains SET accounted_durable_bytes=accounted_durable_bytes-?
                    WHERE id=? AND accounted_durable_bytes>=?', [$blob->sizeBytes, $blob->domainId->value, $blob->sizeBytes]) !== 1) {
                throw new \LogicException('Unconfirmed document eviction or inconsistent capacity.');
            }
        });
    }

    /** @return array<string, list<LedgerRow>> */
    private function targets(int $platformId, bool $lock = false): array
    {
        $targets = [];
        $sourceCapabilityDownload = SourceCapability::Download->value;
        foreach (LedgerRow::all("SELECT id,canonical_origin,endpoint_policy,endpoint_policy_schema_version,endpoint_policy->>'origin' AS origin
            FROM prc_source_targets WHERE platform_id=? AND provider_key IS NULL
              AND capability='{$sourceCapabilityDownload}' AND retired_at IS NULL ORDER BY id".($lock ? ' FOR SHARE' : ''), [$platformId]) as $target) {
            $targets[$target->string('canonical_origin')][] = $target;
        }

        return $targets;
    }

    /** @param  array<string, list<LedgerRow>>  $targets */
    private function candidate(LedgerRow $row, BlobRetentionPolicy $policy, array $targets, ?RetentionPlatforms $platforms = null): ?BlobRetentionCandidate
    {
        try {
            $url = new SafeUrl($row->string('source'));
        } catch (\InvalidArgumentException) {
            return null;
        }
        $closedAt = $row->nullableString('closed_at');
        $closed = $closedAt === null ? null : CarbonImmutable::parse($closedAt);
        $now = CarbonImmutable::parse($row->string('as_of'));
        $status = $row->string('document_status');
        if ($status === DocumentStatus::Expanded->value && ! $this->evicted->archiveReleased($row->int('version_id'), $policy)) {
            return null;
        }
        $screenings = $row->nullableString('screenings');
        $classification = $status === DocumentStatus::Prepared->value && $screenings !== null
            ? $policy->classification($row->string('names'), $screenings)
            : null;
        $finished = $row->nullableString('processed_at');
        $procurementStatus = $row->string('procurement_status');
        $published = $row->bool('verified_publication');
        $strict = Config::boolean('intel.ir.enabled');
        if ($published && ! VerifiedPublication::completeAnchors($row)) {
            return null;
        }
        if ($strict && $status === 'prepared' && ! $published && $classification !== RetentionMode::AfterProcessing) {
            return null;
        }
        if ((! $published && ! $policy->due($status, $classification, $procurementStatus, $closed,
            $finished === null ? null : CarbonImmutable::parse($finished), Config::integer('documents.retention.after_analysis_hours'), $now))
            || $url->origin->scheme !== 'https' || $url->origin->port !== 443
            || ! ($platforms ?? RetentionPlatforms::configured())->permits($row->string('platform_code'), $url->origin->host)) {
            return null;
        }

        $matches = $targets[$url->origin->value()] ?? [];
        if (count($matches) !== 1 || $matches[0]->int('endpoint_policy_schema_version') !== SourceTargetDefinition::ENDPOINT_POLICY_SCHEMA_VERSION
            || $matches[0]->nullableString('origin') !== $url->origin->value()) {
            return null;
        }
        try {
            $plan = $this->access->resolveFromCatalog(new DownloadInput(
                $row->int('source_document_id'), new ProcessUuid($row->string('intent_id')),
                $row->int('head_generation'), new ContentHash($row->string('access_hash')),
            ), $row, false, $targets);
        } catch (\LogicException|\JsonException|\ValueError) {
            return null;
        }
        if (! $plan instanceof DocumentFetchPlan || $plan->request->url->reveal() !== $url->reveal()
            || $plan->request->targetId->value !== $matches[0]->string('id')
            || $row->int('size_bytes') <= 0 || $row->int('size_bytes') > Config::integer('documents.download.max_bytes')
            || $row->int('source_size') <= 0 || $row->int('source_size') > $plan->request->profile->maxEntityBytes
            || $plan->request->profile->maxEntityBytes > Config::integer('documents.download.max_bytes')) {
            return null;
        }

        $archive = null;
        if ($row->int('source_document_id') !== $row->int('document_id')) {
            $budget = ArchiveBudget::resolve();
            $path = $row->string('normalized_entry_path');
            try {
                if ($budget->maxDepth < 1 || $row->int('child_ordinal') >= $budget->maxEntries
                    || $row->int('size_bytes') > min($budget->maxEntryBytes, $budget->maxTotalBytes)
                    || ArchiveEntryPath::normalize($path, $budget->maxPathLength) !== $path) {
                    return null;
                }
            } catch (ArchiveValidationException) {
                return null;
            }
            $archive = new BlobReference(new ProcessUuid($row->string('source_blob_id')), new ProcessUuid($row->string('source_domain')),
                new ContentHash($row->string('source_hash')), $row->string('source_disk'), $row->string('source_key'), $row->int('source_size'));
        }

        return new BlobRetentionCandidate(ArtifactRepository::reference($row), $row->int('deletion_generation'),
            $row->int('procurement_id'), $row->int('document_id'), $row->int('version_id'), $row->nullableString('run_id'),
            $status !== DocumentStatus::Prepared->value ? null : new BlobReference(new ProcessUuid($row->string('repr_id')), new ProcessUuid($row->string('repr_domain')),
                new ContentHash($row->string('repr_hash')), $row->string('repr_disk'), $row->string('repr_key'), $row->int('repr_size')),
            hash('sha256', json_encode([$status, $classification?->value, $finished, $procurementStatus, $closedAt, $row->string('binding'), $row->string('names'), $screenings], JSON_THROW_ON_ERROR)),
            $row->int('source_document_id'), $row->int('source_version_id'), $archive,
            $archive === null ? null : $row->string('source_format'),
            $archive === null ? null : $row->string('normalized_entry_path'),
            $published || (! $strict && $policy->mode !== RetentionMode::AfterAnalysis && $policy->afterClosure($procurementStatus, $closed, $now)));
    }

    private function selection(BlobRetentionPolicy $policy): string
    {
        $strict = Config::boolean('intel.ir.enabled') ? 'TRUE' : 'FALSE';
        $proof = RetentionStorageSnapshot::proof();
        // Original and prepared text can share the same object in documents.originals.
        // Both policies must permit immediate release of the single current representation.
        $jointRelease = 'FALSE';
        if (Config::boolean('intel.ir.enabled') && Config::boolean('documents.retention.representations_enabled')) {
            $representations = app(CleanupPolicyRepository::class)->get(CleanupHandlerKey::DocumentsNonEstimates);
            if ($representations->active() && $representations->hours() === 0) {
                $jointRelease = 'TRUE';
            }
        }
        $published = VerifiedPublication::predicate($policy);
        $fields = VerifiedPublication::FIELDS;
        $noBrowseHubReferences = ArtifactGcRepository::noBrowseHubReferencesSql();
        $noAnalysisReferences = ArtifactGcRepository::NO_ANALYSIS_REFERENCES_SQL;
        $screenings = EvictedDocumentRepository::SCREENINGS_SQL;
        $storageRevision = RetentionStorageSnapshot::REVISION_SQL;
        $procurementEventTypeStatusChanged = ProcurementEventType::StatusChanged->value;
        $closure = $policy->mode !== RetentionMode::AfterProcessing ? <<<SQL
            CASE WHEN p.status IN ('completed','cancelled') THEN (SELECT CASE WHEN e.new_value=p.status THEN e.occurred_at END
             FROM prc_events e WHERE e.procurement_id=p.id AND e.field='status' AND e.event_type='{$procurementEventTypeStatusChanged}'
             ORDER BY e.occurred_at DESC, e.id DESC LIMIT 1) END
            SQL : 'NULL::timestamptz';

        $finished = $policy->mode === RetentionMode::AfterAnalysis || ($policy->ttlHours ?? 0) > 0
            ? '(SELECT max(x.finished_at) FROM prc_ai_analyses x WHERE x.analysis_run_id=a.id)'
            : 'NULL::timestamptz';

        $workFailedItem = WorkState::FailedItem->value;
        $workSucceeded = WorkState::Succeeded->value;
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $stageScreening = StageCode::Screening->value;
        $stagePrepare = StageCode::Prepare->value;
        $subjectDocumentVersions = SubjectKind::DocumentVersion->value;
        $stageDownload = StageCode::Download->value;
        $subjectDocuments = SubjectKind::Document->value;
        $intentTerminal = IntentState::Terminal->value;
        $documentExpanded = DocumentStatus::Expanded->value;
        $discoveryComplete = DiscoveryOutcome::Complete->value;
        $runKindManual = RunKind::Manual->value;
        $reservationTransferred = StorageReservationStatus::Transferred->value;
        $roleDefault = AnalysisRunRole::Default->value;
        $documentPrepared = DocumentStatus::Prepared->value;
        $workStateTerminal = WorkStateSql::TERMINAL;

        return <<<SQL
            SELECT d.status AS document_status, COALESCE({$published},false) AS verified_publication, CASE WHEN d.status='expanded' THEN d.updated_at ELSE {$finished} END AS processed_at,
                   {$fields},
                   b.*, encode(b.content_hash,'hex') AS hash, d.id AS document_id, p.id AS procurement_id,
                   v.id AS version_id, a.id AS run_id, src.access_descriptor->>'url' AS source,
                   v.normalized_entry_path, v.child_ordinal, src.id AS source_document_id, sv.id AS source_version_id, lower(sv.extension) AS source_format,
                   sb.id AS source_blob_id, sb.storage_domain_id AS source_domain, sb.disk AS source_disk,
                   sb.object_key AS source_key, sb.size_bytes AS source_size, encode(sb.content_hash,'hex') AS source_hash,
                   src.title, src.access_schema_version, src.access_descriptor_version, src.access_descriptor::text AS descriptor,
                   pl.code AS platform_code, p.detail_url AS procurement_detail_url, p.source_identity_value AS procurement_identity_value,
                   p.procedure_type AS procurement_procedure_type, p.procedure_type_raw AS procurement_procedure_type_raw,
                   d.platform_id, src.head_generation, prior.id AS intent_id, encode(prior.access_policy_hash,'hex') AS access_hash,
                   statement_timestamp() AS as_of, p.status AS procurement_status, {$closure} AS closed_at,
                   rb.id AS repr_id, rb.storage_domain_id AS repr_domain, rb.disk AS repr_disk,
                   rb.object_key AS repr_key, rb.size_bytes AS repr_size, encode(rb.content_hash,'hex') AS repr_hash,
                   concat_ws(' ', d.title, d.kind, v.filename, d.extension, v.extension, v.normalized_entry_path, src.title, sv.filename) AS names,
                   jsonb_build_array(proof.payload,d.head_generation,v.analysis_generation,d.acquisition_cycle_seq,
                       src.head_generation,src.acquisition_cycle_seq,src.source_document_key,src.source_key_version,
                       prior.id,prior.expected_head_generation,prior.access_policy_hash,src.access_descriptor,
                       src.access_descriptor_version,sb.deletion_generation,v.normalized_entry_path,a.representation_id,rb.deletion_generation,
                       (SELECT encode(sha256(convert_to(mv.payload::text,'UTF8')),'hex') FROM prc_document_version_runtime_states mv WHERE mv.document_version_id=sv.id AND mv.namespace='multivolume_archive_manifest'),
                       {$storageRevision},sb.xmin::text,sb.ctid::text,ss.xmin::text,ss.ctid::text)::text AS binding,
                   {$screenings} AS screenings
            FROM prc_documents d
            JOIN prc_documents src ON src.id=COALESCE(d.parent_document_id,d.id)
                AND src.platform_id=d.platform_id AND src.procurement_id=d.procurement_id
                AND src.parent_document_id IS NULL AND src.removed_at IS NULL AND src.retention_pinned_at IS NULL
                AND src.deduplicated_by_document_id IS NULL
            JOIN prc_document_versions sv ON sv.id=src.current_version_id AND sv.document_id=src.id AND sv.parent_version_id IS NULL
            JOIN prc_document_blobs sb ON sb.id=sv.blob_id AND sb.content_hash=sv.content_hash AND sb.size_bytes=sv.size_bytes
                AND sb.disk=sv.disk AND sb.object_key=sv.storage_path AND sb.verified_at IS NOT NULL
                AND sb.deletion_marked_at IS NULL AND sb.evicted_at IS NULL
            JOIN prc_storage_reservations ss ON ss.id=sb.id AND ss.status='{$reservationTransferred}'
                AND ss.disk=sb.disk AND ss.object_key=sb.object_key AND ss.domain_id=sb.storage_domain_id AND ss.repair_attempt_id IS NULL
            JOIN prc_operation_intents prior ON prior.subject_kind='{$subjectDocuments}' AND prior.subject_id=src.id::text
                AND prior.stage='{$stageDownload}' AND prior.state='{$intentTerminal}' AND prior.cycle_seq=src.acquisition_cycle_seq
                AND prior.expected_head_generation IN (src.head_generation-1,src.head_generation)
            JOIN prc_platforms pl ON pl.id=d.platform_id AND pl.code IN (SELECT jsonb_array_elements_text(?::jsonb))
            JOIN prc_procurements p ON p.id=d.procurement_id AND p.platform_id=d.platform_id
            JOIN prc_procurement_documents pd ON pd.document_id=d.id AND pd.procurement_id=p.id AND pd.removed_at IS NULL
            JOIN prc_document_versions v ON v.id=d.current_version_id AND v.document_id=d.id
            LEFT JOIN prc_document_version_runtime_states proof ON proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
            LEFT JOIN prc_analysis_runs a ON d.status='{$documentPrepared}' AND a.id=v.current_analysis_run_id AND a.document_version_id=v.id AND a.run_role='{$roleDefault}'
                AND a.expected_document_head_generation=d.head_generation AND a.expected_analysis_generation=v.analysis_generation
            LEFT JOIN prc_document_representations rep ON rep.id=a.representation_id AND rep.document_version_id=v.id
                AND rep.content_hash=a.representation_hash AND rep.range_key='complete'
                AND rep.coverage_manifest_schema_version=1 AND rep.coverage_manifest->'complete'='true'::jsonb
                AND rep.coverage_manifest->'missing'='[]'::jsonb
                AND COALESCE(rep.coverage_manifest->'quality_label','"complete"'::jsonb)='"complete"'::jsonb
            LEFT JOIN prc_document_blobs rb ON rb.id=rep.blob_id AND rb.content_hash=rep.content_hash
                AND rb.disk=rep.disk AND rb.object_key=rep.storage_path AND rb.size_bytes=rep.size_bytes
                AND rb.size_bytes>0 AND rb.deletion_marked_at IS NULL AND rb.evicted_at IS NULL
            LEFT JOIN prc_storage_reservations rs ON rs.id=rb.id
            JOIN prc_document_blobs b ON b.id=v.blob_id AND b.content_hash=v.content_hash AND b.size_bytes=v.size_bytes
                AND b.disk=v.disk AND b.object_key=v.storage_path
            JOIN prc_storage_reservations s ON s.id=b.id AND s.status='{$reservationTransferred}' AND s.domain_id=b.storage_domain_id
                AND s.disk=b.disk AND s.object_key=b.object_key AND s.repair_attempt_id IS NULL
            WHERE b.deletion_marked_at IS NULL AND b.evicted_at IS NULL AND b.object_key='documents/uploads/'||b.id||'/object'
              AND ((NOT {$strict} AND proof.id IS NULL AND rep.meta->'ir_required' IS DISTINCT FROM 'true'::jsonb) OR ({$strict} AND d.status='expanded' AND proof.id IS NULL) OR ({$strict} AND d.status='prepared' AND v.content_hash=rep.content_hash AND {$proof}
                   AND proof.payload->>'prepared'=encode(rep.content_hash,'hex')))
              AND (rs.id IS NULL OR (rs.status='{$reservationTransferred}' AND rs.repair_attempt_id IS NULL
                  AND rs.disk=rb.disk AND rs.object_key=rb.object_key AND rs.domain_id=rb.storage_domain_id))
              AND (
                  (d.status='prepared' AND rb.id IS NOT NULL AND ((a.screening_disposition IN ('ignore','retain','review')
                      AND a.publication_status<>'published') OR {$published})
                      AND lower(v.extension) NOT IN ('zip','rar','7z')
                      AND lower(COALESCE(d.extension,'')) NOT IN ('zip','rar','7z'))
                  OR (d.status='{$documentExpanded}'
                      AND EXISTS (SELECT FROM prc_document_versions cv JOIN prc_documents child ON child.id=cv.document_id
                          WHERE cv.parent_version_id=v.id AND child.parent_document_id=d.id
                            AND child.current_version_id=cv.id AND child.removed_at IS NULL)
                      AND NOT EXISTS (SELECT FROM prc_document_versions cv JOIN prc_document_blobs cb ON cb.id=cv.blob_id
                          WHERE cv.parent_version_id=v.id AND cb.evicted_at IS NULL))
              )
              AND d.status IN ('prepared','expanded') AND d.retention_pinned_at IS NULL AND d.removed_at IS NULL
              AND src.access_schema_version=1 AND src.source_document_key IS NOT NULL AND btrim(src.source_document_key) <> ''
              AND src.access_descriptor->>'url' LIKE 'https://%/%' AND src.access_descriptor=jsonb_build_object('url',src.access_descriptor->>'url','expires_at',null)
              AND d.deduplicated_by_document_id IS NULL
              AND ((d.parent_document_id IS NULL AND v.parent_version_id IS NULL AND d.archive_depth=0)
                  OR (d.parent_document_id=src.id AND v.parent_version_id=sv.id AND v.normalized_entry_path IS NOT NULL
                      AND d.archive_depth=1 AND src.archive_depth=0 AND src.status='{$documentExpanded}'
                      AND lower(sv.extension) IN ('zip','rar','7z') AND b.id<>sb.id
                      AND EXISTS (SELECT FROM prc_procurement_documents m WHERE m.document_id=src.id AND m.procurement_id=p.id AND m.removed_at IS NULL)
                      AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.stage='{$stagePrepare}' AND w.document_version_id=sv.id
                          AND w.state='{$workFailedItem}' AND NOT EXISTS (SELECT FROM prc_process_work retry
                              WHERE retry.work_identity->'manual_retry'->>'retry_of_work_id'=w.id::text))
                      AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.subject_kind='{$subjectDocumentVersions}'
                          AND i.subject_id=sv.id::text AND i.stage='{$stagePrepare}' AND i.state<>'{$intentTerminal}')))
              -- Скалярный подзапрос удерживает проверки ссылок у текущей версии.
              AND (SELECT ({$published} OR NOT EXISTS (SELECT FROM prc_estimates e WHERE e.document_version_id=v.id))
                  AND {$noAnalysisReferences}
                  AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.subject_kind='{$subjectDocuments}'
                      AND i.subject_id=src.id::text AND i.stage='{$stageDownload}' AND i.id<>prior.id AND i.cycle_seq>=prior.cycle_seq)
                  AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.intent_id=prior.id AND
                      (w.stage<>'{$stageDownload}' OR w.document_id IS DISTINCT FROM src.id OR w.state<>'{$workSucceeded}'
                       OR w.input_revision<>prior.expected_head_generation))
                  AND NOT EXISTS (SELECT FROM prc_process_work w JOIN prc_process_runs origin ON origin.id=w.origin_run_id
                      WHERE w.intent_id=prior.id AND origin.configuration_snapshot->>'restore_request_id' IS NOT NULL
                      AND NOT EXISTS (SELECT FROM prc_process_runs request
                          WHERE request.id::text=origin.configuration_snapshot->>'restore_request_id'
                            AND request.kind='{$runKindManual}' AND request.requested_by IS NOT NULL
                            AND request.trigger_key LIKE 'document-analysis:' || src.id::text || ':%'
                            AND request.configuration_snapshot->>'document_id'=src.id::text
                            AND request.configuration_snapshot->>'restore_version_id'=sv.id::text
                            AND origin.configuration_snapshot->>'restore_deletion_generation'=sb.deletion_generation::text
                            AND request.discovery_outcome='{$discoveryComplete}' AND request.cancel_requested_at IS NULL))
                  AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.subject_kind='{$subjectDocumentVersions}'
                      AND i.subject_id=v.id::text AND i.stage='{$stageScreening}' AND i.expected_head_generation<>d.head_generation)
                  AND NOT EXISTS (SELECT FROM prc_documents child WHERE child.deduplicated_by_document_id=d.id)
                  AND NOT EXISTS (
                      SELECT FROM prc_document_version_runtime_states mv
                      WHERE mv.document_version_id=v.id AND mv.namespace='multivolume_archive_companion'
                        AND EXISTS (
                            SELECT FROM prc_document_versions cv
                            JOIN prc_document_blobs cb ON cb.id=cv.blob_id
                            WHERE cv.parent_version_id=(mv.payload->>'parent_version_id')::bigint
                              AND cb.evicted_at IS NULL
                        )
                  )
                  AND (d.status='{$documentExpanded}' OR NOT EXISTS (SELECT FROM prc_documents child WHERE child.parent_document_id=d.id))
                  AND NOT EXISTS (SELECT FROM prc_procurement_documents other WHERE other.document_id IN (d.id,src.id) AND other.procurement_id<>p.id)
                  AND NOT EXISTS (SELECT FROM prc_document_versions other WHERE other.document_id=d.id AND other.id<>v.id)
                  AND NOT EXISTS (SELECT FROM prc_document_versions other WHERE other.content_hash=v.content_hash AND other.id<>v.id)
                  AND NOT EXISTS (SELECT FROM prc_document_versions other WHERE other.blob_id=b.id AND other.id<>v.id)
                  AND (d.status='{$documentExpanded}' OR NOT EXISTS (SELECT FROM prc_document_versions child WHERE child.parent_version_id=v.id))
                  AND NOT EXISTS (SELECT FROM prc_document_representations r WHERE r.blob_id=b.id
                      AND (NOT {$jointRelease} OR r.id IS DISTINCT FROM rep.id OR r.document_version_id<>v.id))
                  AND NOT EXISTS (SELECT FROM prc_ai_fixtures f WHERE f.document_id=d.id OR f.sha256=encode(b.content_hash,'hex'))
                  AND NOT EXISTS (SELECT FROM prc_ai_analyses x WHERE x.document_version_id=v.id AND (
                      (x.step<>'screening' AND (a.publication_status<>'published' OR x.analysis_run_id IS DISTINCT FROM a.id)) OR x.status<>'succeeded' OR x.finished_at IS NULL OR x.review_status='rejected'
                      OR NOT EXISTS (SELECT FROM prc_analysis_runs h WHERE h.id=x.analysis_run_id AND h.document_version_id=v.id)))
                  AND NOT EXISTS (SELECT FROM prc_analysis_runs r WHERE r.document_version_id=v.id AND (
                      r.run_role<>'default' OR r.reused_from_run_id IS NOT NULL OR (r.publication_status='published' AND r.id IS DISTINCT FROM a.id)
                      OR EXISTS (SELECT FROM prc_analysis_runs reused WHERE reused.reused_from_run_id=r.id)))
                  AND NOT EXISTS (SELECT FROM prc_document_representations r WHERE r.document_version_id=v.id AND (
                      r.meta->>'reused_from_representation_id' IS NOT NULL OR EXISTS (
                          SELECT FROM prc_document_representations reused WHERE reused.meta->>'reused_from_representation_id'=r.id::text)))
                  AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.state<>'{$intentTerminal}' AND (
                      (i.subject_kind='{$subjectDocuments}' AND i.subject_id IN (d.id::text,src.id::text) AND i.stage='{$stageDownload}')
                      OR (i.subject_kind='{$subjectDocumentVersions}' AND i.subject_id=v.id::text AND i.stage IN ('{$stagePrepare}','{$stageScreening}'))))
                  AND NOT EXISTS (SELECT FROM prc_process_runs r WHERE r.trigger_key LIKE 'document-analysis:%'
                      AND r.discovery_outcome='{$discoveryCollecting}' AND (split_part(r.trigger_key,':',2) IN (d.id::text,src.id::text)
                          OR r.configuration_snapshot->>'document_id' IN (d.id::text,src.id::text)))
                  AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.state NOT IN ({$workStateTerminal})
                      AND (w.document_id IN (d.id,src.id) OR w.document_version_id IN (v.id,sv.id) OR w.analysis_run_id=a.id OR w.id=s.work_id))
                  AND NOT EXISTS (SELECT FROM prc_process_work w JOIN prc_analysis_runs r ON r.id=w.analysis_run_id
                      WHERE r.document_version_id=v.id AND w.state NOT IN ({$workStateTerminal}))
                  AND NOT EXISTS (SELECT FROM prc_process_work w JOIN prc_analysis_windows win ON win.id=w.analysis_window_id
                      JOIN prc_analysis_runs r ON r.id=win.run_id WHERE r.document_version_id=v.id
                      AND w.state NOT IN ({$workStateTerminal}))
                  AND NOT EXISTS (SELECT FROM prc_browsehub_task_links l WHERE l.document_id IN (d.id,src.id) AND l.is_active)
                  AND NOT EXISTS (SELECT FROM prc_outbound_operations o WHERE o.id=s.operation_id AND o.state='open')
                  AND {$noBrowseHubReferences}
              )
            SQL;
    }
}
