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
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\ProcurementEventType;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEvent;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Intelligence\Membership\UpsertReferenceWithDelta;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Repositories\Procurement\ProcurementStoreRepository;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Sole acquisition reference writer. Runs after the declared identity/subject locks in fenced finalization. */
final readonly class DocumentCatalogRepository
{
    public function __construct(
        private WorkStoreRepository $works,
        private ProcurementStoreRepository $procurements,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?PackageMembershipEventRepository $membershipEvents = null,
    ) {}

    public function upsertReference(Procurement $procurement, DocumentReference $reference, ContentHash $accessPolicyHash): ReferenceUpsertResult
    {
        $outcome = $this->upsertReferenceWithDelta($procurement, $reference, $accessPolicyHash);
        if ($outcome->membershipEvent !== null) {
            $this->membershipEvents()->scheduleAfterCommit([$outcome->membershipEvent]);
        }

        return $outcome->result;
    }

    public function upsertReferenceWithDelta(
        Procurement $procurement,
        DocumentReference $reference,
        ContentHash $accessPolicyHash,
        ?string $sourceRevisionRef = null,
        ?\DateTimeInterface $observedAt = null,
    ): UpsertReferenceWithDelta {
        CallerTransaction::require('Document reference publication');
        if ($reference->procurement->platform->value !== $procurement->registry?->platform?->getAttribute('code')
            || $reference->procurement->type->value !== $procurement->source_identity_type
            || $reference->procurement->value->value !== $procurement->source_identity_value) {
            throw new \InvalidArgumentException('Document reference belongs to another procurement.');
        }
        $access = json_encode(['url' => $reference->url->reveal(), 'expires_at' => $reference->expiresAt?->format(DATE_ATOM)], JSON_THROW_ON_ERROR);
        $extension = DocumentExtensionDetector::fromName($reference->title, $reference->url->reveal());
        $kind = $reference->kind !== null && trim($reference->kind) !== '' ? trim($reference->kind) : null;
        // source_url remains NULL: the legacy downloader must never claim a Process reference.
        // The locked local head records first observation. A later URL rotation,
        // restore or second procurement must not replace it with a newer revision.
        DB::insert('INSERT INTO prc_documents(uuid,procurement_id,first_seen_revision_id,platform_id,external_id,title,kind,extension,status,source_document_key,
            source_key_version,access_descriptor,access_schema_version,access_descriptor_version,reference_observed_at,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?::jsonb,1,1,clock_timestamp(),clock_timestamp(),clock_timestamp())
            ON CONFLICT(platform_id,source_document_key) WHERE source_document_key IS NOT NULL DO NOTHING',
            [(string) Str::uuid(), $procurement->id, $procurement->getAttribute('current_revision_id'), $procurement->platform_id, $reference->externalId, $reference->title, $kind, $extension,
                DocumentStatus::Discovered->value, $reference->sourceKey->value, $reference->sourceKey->version, $access]);
        $row = LedgerRow::one('SELECT d.id,d.source_key_version,d.head_generation,d.current_version_id,d.failed_permanently,
            d.acquisition_cycle_seq,d.parent_document_id,'.DocumentAccessReadRepository::LIVE_REFERENCE_SQL.' AS live
            FROM prc_documents d WHERE d.platform_id=? AND d.source_document_key=? FOR UPDATE OF d',
            [$procurement->platform_id, $reference->sourceKey->value]) ?? throw new \LogicException('Missing document reference.');
        if ($row->int('source_key_version') !== $reference->sourceKey->version) {
            throw new \InvalidArgumentException('Document key codec version conflict.');
        }
        $id = $row->int('id');
        DB::update('UPDATE prc_documents SET title=?,kind=COALESCE(?,kind),extension=COALESCE(extension,?),access_descriptor_version=access_descriptor_version + CASE WHEN access_descriptor IS DISTINCT FROM ?::jsonb THEN 1 ELSE 0 END,
            access_descriptor=?::jsonb,reference_observed_at=clock_timestamp(),removed_at=NULL,updated_at=clock_timestamp() WHERE id=?', [$reference->title, $kind, $extension, $access, $access, $id]);
        $previousLink = LedgerRow::one(
            'SELECT removed_at FROM prc_procurement_documents WHERE procurement_id = ? AND document_id = ? FOR UPDATE',
            [$procurement->id, $id],
        );
        $linkUpsert = LedgerRow::one(
            'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
             VALUES (?, ?, clock_timestamp(), NULL)
             ON CONFLICT (procurement_id, document_id)
             DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
             RETURNING (xmax = 0) AS inserted, observed_at',
            [$procurement->id, $id],
        ) ?? throw new \LogicException('Missing document membership upsert result.');
        $membershipEvent = null;
        if ($row->nullableInt('parent_document_id') === null) {
            $eventKind = match (true) {
                $previousLink === null && $linkUpsert->bool('inserted') => MembershipEventKind::Added,
                $previousLink !== null && $previousLink->nullableString('removed_at') !== null => MembershipEventKind::Restored,
                default => null,
            };
            if ($eventKind !== null) {
                $currentVersionId = $row->nullableInt('current_version_id');
                $eventObservedAt = $observedAt !== null
                    ? CarbonImmutable::instance($observedAt)->utc()->toDateTimeImmutable()
                    : CarbonImmutable::parse($linkUpsert->string('observed_at'), 'UTC')->utc()->toDateTimeImmutable();
                $membershipEvent = new MembershipEvent(
                    epochMonth: $this->procurementEpochMonth($procurement),
                    subjectKind: SubjectKindCode::Procurement,
                    subjectId: $procurement->id,
                    documentId: $id,
                    eventKind: $eventKind,
                    observedAt: $eventObservedAt,
                    documentVersionId: $currentVersionId,
                    contentHash: $currentVersionId !== null ? $this->versionContentHash($currentVersionId) : null,
                    sourceRevisionRef: $sourceRevisionRef,
                );
            }
        }
        // A retired pending intent has never owned work. A returning reference gets a new
        // cycle, without reviving failed, cancelled or completed downloads.
        $cycle = 1;
        if ($row->int('acquisition_cycle_seq') > 0 && $row->nullableInt('current_version_id') === null && ! $row->bool('failed_permanently')) {
            $prior = LedgerRow::one("SELECT i.cycle_seq,i.state,i.id,i.expected_head_generation,
                    EXISTS (SELECT FROM prc_process_work w WHERE w.intent_id=i.id) AS started
                FROM prc_operation_intents i WHERE i.subject_kind='".SubjectKind::Document->value."' AND i.subject_id=?
                    AND i.stage='".StageCode::Download->value."' AND i.cycle_seq=?", [(string) $id, $row->int('acquisition_cycle_seq')]);
            if ($prior !== null && $prior->string('state') !== IntentState::Terminal->value) {
                return new UpsertReferenceWithDelta(
                    new ReferenceUpsertResult(new DocumentReferenceId($id), new ProcessUuid($prior->string('id')),
                        IntentState::from($prior->string('state'))),
                    $membershipEvent,
                );
            }
            $intentActive = IntentState::Active->value;
            $intentPending = IntentState::Pending->value;
            $subjectDocuments = SubjectKind::Document->value;
            $stageDownload = StageCode::Download->value;
            if ($prior !== null && ! $row->bool('live') && ! $prior->bool('started')
                && $prior->int('expected_head_generation') === $row->int('head_generation')
                && LedgerRow::one("SELECT 1 FROM prc_operation_intents WHERE stage='{$stageDownload}' AND subject_kind='{$subjectDocuments}'
                    AND subject_id=? AND state IN ('{$intentPending}','{$intentActive}')", [(string) $id]) === null) {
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
            DB::update("UPDATE prc_operation_intents SET pending_reason='".BlockedReason::HandlerNotActivated->value."' WHERE id=?", [$intent->value]);
        }

        return new UpsertReferenceWithDelta(
            new ReferenceUpsertResult(new DocumentReferenceId($id), new ProcessUuid($intent->value),
                $existing === null ? IntentState::Pending : IntentState::from($existing->string('state'))),
            $membershipEvent,
        );
    }

    /** @param list<int> $active */
    public function reconcile(int $procurementId, array $active): void
    {
        $deltas = $this->reconcileWithDeltas($procurementId, $active);
        if ($deltas !== []) {
            $this->membershipEvents()->scheduleAfterCommit($deltas);
        }
    }

    /**
     * @param  list<int>  $active
     * @return list<MembershipEvent>
     */
    public function reconcileWithDeltas(
        int $procurementId,
        array $active,
        ?string $sourceRevisionRef = null,
        ?\DateTimeInterface $observedAt = null,
    ): array {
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
            FROM prc_documents d
            LEFT JOIN prc_document_versions v ON v.id = d.current_version_id
            WHERE pd.document_id = d.id
              AND pd.procurement_id = ?
              AND pd.removed_at IS NULL
              AND pd.document_id NOT IN (SELECT id FROM active_tree)
            RETURNING
                pd.document_id,
                (d.parent_document_id IS NULL) AS is_root,
                d.current_version_id,
                encode(v.content_hash, 'hex') AS content_hash,
                pd.removed_at AS observed_at
            SQL, [$activeJson, $procurementId]);
        $epochMonth = null;
        $deltas = [];
        foreach ($removed as $row) {
            if (! $row instanceof \stdClass || ! is_int($row->document_id)) {
                throw new \LogicException('Invalid document relationship identity.');
            }
            $documentDeduplicatedSibling = DocumentStatus::DeduplicatedSibling->value;
            $documentDiscovered = DocumentStatus::Discovered->value;
            $documentPrepared = DocumentStatus::Prepared->value;
            DB::update(
                "UPDATE prc_documents
                 SET status = CASE WHEN current_version_id IS NOT NULL THEN '{$documentPrepared}' ELSE '{$documentDiscovered}' END,
                     deduplicated_by_document_id = NULL,
                     deduplication_reason = NULL,
                     updated_at = clock_timestamp()
                 WHERE procurement_id = ? AND deduplicated_by_document_id = ? AND status = '{$documentDeduplicatedSibling}'",
                [$procurementId, $row->document_id],
            );
            $this->procurements->storeEvent(procurementId: $procurementId,
                eventType: ProcurementEventType::DocumentRemoved, occurredAt: now(), entityRef: ['document_id' => $row->document_id]);
            if (($row->is_root ?? false) === true) {
                $epochMonth ??= $this->procurementEpochMonthById($procurementId);
                $versionId = isset($row->current_version_id) && (is_int($row->current_version_id) || is_string($row->current_version_id))
                    ? (int) $row->current_version_id
                    : null;
                $contentHash = isset($row->content_hash) && is_string($row->content_hash) ? trim($row->content_hash) : null;
                $rowObservedAt = isset($row->observed_at) && is_string($row->observed_at)
                    ? CarbonImmutable::parse($row->observed_at, 'UTC')->utc()->toDateTimeImmutable()
                    : CarbonImmutable::now('UTC')->toDateTimeImmutable();
                $eventObservedAt = $observedAt !== null
                    ? CarbonImmutable::instance($observedAt)->utc()->toDateTimeImmutable()
                    : $rowObservedAt;
                $deltas[] = new MembershipEvent(
                    epochMonth: $epochMonth,
                    subjectKind: SubjectKindCode::Procurement,
                    subjectId: $procurementId,
                    documentId: $row->document_id,
                    eventKind: MembershipEventKind::Removed,
                    observedAt: $eventObservedAt,
                    documentVersionId: $versionId,
                    contentHash: $contentHash,
                    sourceRevisionRef: $sourceRevisionRef,
                );
            }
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
            ),
            upserted AS (
                INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at)
                SELECT ?, id, clock_timestamp(), NULL
                FROM active_tree
                ON CONFLICT (procurement_id, document_id)
                DO UPDATE SET observed_at = clock_timestamp(), removed_at = NULL
                WHERE prc_procurement_documents.removed_at IS NOT NULL
                RETURNING document_id, (xmax = 0) AS inserted, observed_at
            )
            SELECT
                u.document_id,
                u.inserted,
                u.observed_at,
                (d.parent_document_id IS NULL) AS is_root,
                d.current_version_id,
                encode(v.content_hash, 'hex') AS content_hash
            FROM upserted u
            JOIN prc_documents d ON d.id = u.document_id
            LEFT JOIN prc_document_versions v ON v.id = d.current_version_id
            SQL, [$activeJson, $procurementId]);
        foreach ($restored as $row) {
            if (! $row instanceof \stdClass || ! is_int($row->document_id) || ($row->is_root ?? false) !== true) {
                continue;
            }
            $epochMonth ??= $this->procurementEpochMonthById($procurementId);
            $versionId = isset($row->current_version_id) && (is_int($row->current_version_id) || is_string($row->current_version_id))
                ? (int) $row->current_version_id
                : null;
            $contentHash = isset($row->content_hash) && is_string($row->content_hash) ? trim($row->content_hash) : null;
            $rowObservedAt = isset($row->observed_at) && is_string($row->observed_at)
                ? CarbonImmutable::parse($row->observed_at, 'UTC')->utc()->toDateTimeImmutable()
                : CarbonImmutable::now('UTC')->toDateTimeImmutable();
            $eventObservedAt = $observedAt !== null
                ? CarbonImmutable::instance($observedAt)->utc()->toDateTimeImmutable()
                : $rowObservedAt;
            $deltas[] = new MembershipEvent(
                epochMonth: $epochMonth,
                subjectKind: SubjectKindCode::Procurement,
                subjectId: $procurementId,
                documentId: $row->document_id,
                eventKind: ($row->inserted ?? false) === true ? MembershipEventKind::Added : MembershipEventKind::Restored,
                observedAt: $eventObservedAt,
                documentVersionId: $versionId,
                contentHash: $contentHash,
                sourceRevisionRef: $sourceRevisionRef,
            );
        }
        if ($removed !== [] || $restored !== []) {
            ($this->deduplicator ?? app(ProcurementSiblingDeduplicator::class))
                ->deduplicateEstimatesForProcurementLocked($procurementId);
        }
        // Removing one procurement link cannot delete shared immutable bytes or cancel document work.

        return $deltas;
    }

    private function membershipEvents(): PackageMembershipEventRepository
    {
        return $this->membershipEvents ?? app(PackageMembershipEventRepository::class);
    }

    private function procurementEpochMonth(Procurement $procurement): string
    {
        $publishedAt = $procurement->getAttribute('published_at');
        if ($publishedAt instanceof \DateTimeInterface) {
            return MembershipEvent::epochMonthFromTimestamp($publishedAt);
        }

        return $this->procurementEpochMonthById($procurement->id);
    }

    private function procurementEpochMonthById(int $procurementId): string
    {
        $row = LedgerRow::one(
            "SELECT to_char(date_trunc('month', COALESCE(published_at, first_seen_at) AT TIME ZONE 'UTC'), 'YYYY-MM-DD') AS epoch_month
             FROM prc_procurements WHERE id = ?",
            [$procurementId],
        ) ?? throw new \LogicException('Missing procurement for membership epoch_month.');

        return $row->string('epoch_month');
    }

    private function versionContentHash(int $versionId): ?string
    {
        $hash = LedgerRow::one("SELECT encode(content_hash, 'hex') AS content_hash FROM prc_document_versions WHERE id = ?", [$versionId])
            ?->nullableString('content_hash');

        return $hash !== null ? trim($hash) : null;
    }
}
