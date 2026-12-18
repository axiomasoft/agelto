<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\DocumentReferenceId;
use App\Dto\Procurement\Document\Storage\ReferenceUpsertResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\ProcurementEventType;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Repositories\Procurement\ProcurementStoreRepository;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Sole acquisition reference writer. Runs after the declared identity/subject locks in fenced finalization. */
final readonly class DocumentCatalogRepository
{
    public function __construct(
        private WorkStoreRepository $works,
        private ProcurementStoreRepository $procurements,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
    ) {}

    public function upsertReference(Procurement $procurement, DocumentReference $reference, ContentHash $accessPolicyHash): ReferenceUpsertResult
    {
        CallerTransaction::require('Document reference publication');
        if ($reference->procurement->platform->value !== $procurement->registry?->platform?->getAttribute('code')
            || $reference->procurement->type->value !== $procurement->source_identity_type
            || $reference->procurement->value->value !== $procurement->source_identity_value) {
            throw new \InvalidArgumentException('Document reference belongs to another procurement.');
        }
        $access = json_encode(['url' => $reference->url->reveal(), 'expires_at' => $reference->expiresAt?->format(DATE_ATOM)], JSON_THROW_ON_ERROR);
        $extension = DocumentExtensionDetector::fromName($reference->title, $reference->url->reveal());
        // source_url remains NULL: the legacy downloader must never claim a Process reference.
        DB::insert('INSERT INTO prc_documents(uuid,procurement_id,platform_id,external_id,title,extension,status,source_document_key,
            source_key_version,access_descriptor,access_schema_version,access_descriptor_version,reference_observed_at,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?::jsonb,1,1,clock_timestamp(),clock_timestamp(),clock_timestamp())
            ON CONFLICT(platform_id,source_document_key) WHERE source_document_key IS NOT NULL DO NOTHING',
            [(string) Str::uuid(), $procurement->id, $procurement->platform_id, $reference->externalId, $reference->title, $extension,
                DocumentStatus::Discovered->value, $reference->sourceKey->value, $reference->sourceKey->version, $access]);
        $row = LedgerRow::one('SELECT d.id,d.source_key_version,d.head_generation,d.current_version_id,d.failed_permanently,
            d.acquisition_cycle_seq,'.DocumentAccessReadRepository::LIVE_REFERENCE_SQL.' AS live
            FROM prc_documents d WHERE d.platform_id=? AND d.source_document_key=? FOR UPDATE OF d',
            [$procurement->platform_id, $reference->sourceKey->value]) ?? throw new \LogicException('Missing document reference.');
        if ($row->int('source_key_version') !== $reference->sourceKey->version) {
            throw new \InvalidArgumentException('Document key codec version conflict.');
        }
        $id = $row->int('id');
        DB::update('UPDATE prc_documents SET title=?,extension=COALESCE(extension,?),access_descriptor_version=access_descriptor_version + CASE WHEN access_descriptor IS DISTINCT FROM ?::jsonb THEN 1 ELSE 0 END,
            access_descriptor=?::jsonb,reference_observed_at=clock_timestamp(),removed_at=NULL,updated_at=clock_timestamp() WHERE id=?', [$reference->title, $extension, $access, $access, $id]);
        DB::insert('INSERT INTO prc_procurement_documents(procurement_id,document_id,observed_at) VALUES (?,?,clock_timestamp())
            ON CONFLICT(procurement_id,document_id) DO UPDATE SET observed_at=clock_timestamp(),removed_at=NULL', [$procurement->id, $id]);
        // A retired pending intent has never owned work. A returning reference gets a new
        // cycle, without reviving failed, cancelled or completed downloads.
        $cycle = 1;
        if ($row->int('acquisition_cycle_seq') > 0 && $row->nullableInt('current_version_id') === null && ! $row->bool('failed_permanently')) {
            $prior = LedgerRow::one("SELECT i.cycle_seq,i.state,i.id,i.expected_head_generation,
                    EXISTS (SELECT FROM prc_process_work w WHERE w.intent_id=i.id) AS started
                FROM prc_operation_intents i WHERE i.subject_kind='prc_documents' AND i.subject_id=?
                    AND i.stage='download' AND i.cycle_seq=?", [(string) $id, $row->int('acquisition_cycle_seq')]);
            if ($prior !== null && $prior->string('state') !== 'terminal') {
                return new ReferenceUpsertResult(new DocumentReferenceId($id), new ProcessUuid($prior->string('id')),
                    IntentState::from($prior->string('state')));
            }
            if ($prior !== null && ! $row->bool('live') && ! $prior->bool('started')
                && $prior->int('expected_head_generation') === $row->int('head_generation')
                && LedgerRow::one("SELECT 1 FROM prc_operation_intents WHERE stage='download' AND subject_kind='prc_documents'
                    AND subject_id=? AND state IN ('pending','active')", [(string) $id]) === null) {
                $cycle = $prior->int('cycle_seq') + 1;
            }
        }
        $key = ContentHash::of('document-acquisition:'.$id.':'.$cycle);
        $intent = ProcessUuid::derived('document-intent:'.$key->hex);
        $existing = LedgerRow::one('SELECT state FROM prc_operation_intents WHERE id=?', [$intent->value]);
        if ($existing === null) {
            DB::update('UPDATE prc_documents SET acquisition_cycle_seq=? WHERE id=?', [$cycle, $id]);
            $this->works->storeIntent($intent, $key, StageCode::Download, new SubjectKey(SubjectKind::Document, $id),
                ContentHash::of('document-reference:v1'), $accessPolicyHash, $cycle, $row->int('head_generation'), IntentState::Pending);
            DB::update("UPDATE prc_operation_intents SET pending_reason='handler_not_activated' WHERE id=?", [$intent->value]);
        }

        return new ReferenceUpsertResult(new DocumentReferenceId($id), new ProcessUuid($intent->value),
            $existing === null ? IntentState::Pending : IntentState::from($existing->string('state')));
    }

    /** @param list<int> $active */
    public function reconcile(int $procurementId, array $active): void
    {
        CallerTransaction::require('Document relationship reconciliation');
        $activeJson = json_encode($active, JSON_THROW_ON_ERROR);
        $removed = DB::select(<<<'SQL'
            WITH RECURSIVE active_tree AS (
                SELECT d.id, d.current_version_id
                FROM prc_documents d
                WHERE d.id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb))
                  AND d.removed_at IS NULL
                UNION
                SELECT c.id, c.current_version_id
                FROM prc_documents c
                JOIN prc_document_versions vc ON vc.id = c.current_version_id
                JOIN active_tree p ON c.parent_document_id = p.id
                  AND vc.parent_version_id = p.current_version_id
                WHERE c.removed_at IS NULL
            )
            UPDATE prc_procurement_documents pd
            SET removed_at = clock_timestamp()
            WHERE pd.procurement_id = ?
              AND pd.removed_at IS NULL
              AND pd.document_id NOT IN (SELECT id FROM active_tree)
            RETURNING pd.document_id
            SQL, [$activeJson, $procurementId]);
        foreach ($removed as $row) {
            if (! $row instanceof \stdClass || ! is_int($row->document_id)) {
                throw new \LogicException('Invalid document relationship identity.');
            }
            DB::update(
                "UPDATE prc_documents
                 SET status = CASE WHEN current_version_id IS NOT NULL THEN 'prepared' ELSE 'discovered' END,
                     deduplicated_by_document_id = NULL,
                     deduplication_reason = NULL,
                     updated_at = clock_timestamp()
                 WHERE procurement_id = ? AND deduplicated_by_document_id = ? AND status = 'deduplicated_sibling'",
                [$procurementId, $row->document_id],
            );
            $this->procurements->storeEvent(procurementId: $procurementId,
                eventType: ProcurementEventType::DocumentRemoved, occurredAt: now(), entityRef: ['document_id' => $row->document_id]);
        }
        $restored = DB::select(<<<'SQL'
            WITH RECURSIVE active_tree AS (
                SELECT d.id, d.current_version_id
                FROM prc_documents d
                WHERE d.id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb))
                  AND d.removed_at IS NULL
                UNION
                SELECT c.id, c.current_version_id
                FROM prc_documents c
                JOIN prc_document_versions vc ON vc.id = c.current_version_id
                JOIN active_tree p ON c.parent_document_id = p.id
                  AND vc.parent_version_id = p.current_version_id
                WHERE c.removed_at IS NULL
            )
            INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
            SELECT ?, id, clock_timestamp(), NULL
            FROM active_tree
            ON CONFLICT (procurement_id, document_id)
            DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
            WHERE prc_procurement_documents.removed_at IS NOT NULL
            RETURNING document_id
            SQL, [$activeJson, $procurementId]);
        if ($removed !== [] || $restored !== []) {
            ($this->deduplicator ?? app(ProcurementSiblingDeduplicator::class))
                ->deduplicateEstimatesForProcurementLocked($procurementId);
        }
        // Removing one procurement link cannot delete shared immutable bytes or cancel document work.
    }
}
