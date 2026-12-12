<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;

/** Open manual Process runs are the durable queue before a document has an analysis input. */
final readonly class DocumentAnalysisRequestRepository
{
    public const string TRIGGER_PREFIX = 'document-analysis:';

    public function __construct(private RunStoreRepository $runs, private DocumentWorkRepository $documents) {}

    public function lockDocumentHead(int $documentId): ?LedgerRow
    {
        CallerTransaction::require('Manual analysis document lock');

        return LedgerRow::one('SELECT d.head_generation, d.current_version_id, d.removed_at, v.current_analysis_run_id
            FROM prc_documents d LEFT JOIN prc_document_versions v ON v.id=d.current_version_id WHERE d.id=? FOR UPDATE OF d', [$documentId]);
    }

    public function enqueueLocked(int $documentId, ProcessUuid $commandId, PinnedLlmContext $context, int $actorId, bool $forceFresh = false): void
    {
        CallerTransaction::require('Manual document analysis request');
        $document = LedgerRow::one('SELECT d.id, d.current_version_id, d.source_document_key, v.current_analysis_run_id, v.parent_version_id, b.deletion_generation
            FROM prc_documents d LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
            LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE d.id=? AND d.removed_at IS NULL FOR UPDATE OF d', [$documentId]);
        if ($document === null || ($document->nullableInt('current_version_id') === null && $document->nullableString('source_document_key') === null)) {
            throw new \InvalidArgumentException('Для анализа нужна действующая ссылка на документ или сохранённая копия.');
        }
        $id = ProcessUuid::derived('analysis-command:'.$commandId->value);
        $trigger = self::prefix($documentId).$commandId->value;
        $payload = [
            'pipeline' => 'document_analysis',
            'document_id' => $documentId,
            'command_id' => $commandId->value,
            'llm' => $context->json,
        ];
        if ($forceFresh) {
            $payload['force_fresh'] = true;
        }
        $existing = LedgerRow::one('SELECT trigger_key, requested_by, configuration_snapshot::text AS configuration FROM prc_process_runs WHERE id=?', [$id->value]);
        if ($existing !== null) {
            // The version was captured by the server, not supplied by the caller.
            $original = CanonicalJson::decodeObject($existing->string('configuration'));
            unset($original->restore_version_id, $original->previous_analysis_run_id, $original->archive_deletion_generation);
            if ($existing->nullableString('trigger_key') !== $trigger || $existing->nullableInt('requested_by') !== $actorId
                || CanonicalJson::encode($original) !== CanonicalJson::encode($payload)) {
                throw new \InvalidArgumentException('Параметры повторной команды отличаются.');
            }

            return;
        }
        if ($this->hasPending($documentId)) {
            throw new \InvalidArgumentException('Этот документ уже поставлен в очередь анализа.');
        }
        $marked = $this->documents->markedSourceLocked($document->nullableInt('current_version_id'));
        if ($marked !== null && ! $marked->bool('evicted')) {
            throw new \InvalidArgumentException('Очистка исходного файла ещё не завершена.');
        }
        // A rerun may restore the original bytes, but must never analyze a replacement.
        if ($document->nullableString('current_analysis_run_id') !== null) {
            $payload['previous_analysis_run_id'] = $document->string('current_analysis_run_id');
        }
        if ($marked !== null || isset($payload['previous_analysis_run_id']) || $document->nullableInt('parent_version_id') !== null) {
            $payload['restore_version_id'] = $document->int('current_version_id');
        }
        if ($document->nullableInt('parent_version_id') !== null) {
            $payload['archive_deletion_generation'] = $document->int('deletion_generation');
        }
        $configuration = CanonicalJson::encode($payload);
        $this->runs->storeRun($id, RunKind::Manual, $trigger, null, new VersionedPayload($configuration, 1),
            $actorId, ProcessUuid::derived('document-analysis-requested:'.$id->value), ProcessUuid::derived('document-analysis-project:'.$id->value));
    }

    /** @return list<LedgerRow> */
    public function pending(): array
    {
        return LedgerRow::all("SELECT r.id, r.requested_by, d.id AS document_id, d.current_version_id, d.head_generation,
                r.configuration_snapshot->>'command_id' AS command_id, r.configuration_snapshot->>'llm' AS llm,
                COALESCE((r.configuration_snapshot->>'force_fresh')::boolean, false) AS force_fresh,
                (r.configuration_snapshot->>'restore_version_id')::bigint AS restore_version_id,
                r.configuration_snapshot->>'previous_analysis_run_id' AS previous_analysis_run_id,
                EXISTS (SELECT 1 FROM prc_process_runs o WHERE o.trigger_key='archive-member-restore:' || r.id::text) AS archive_attempted,
                v.parent_version_id, d.parent_document_id, b.deletion_marked_at IS NOT NULL AS deletion_marked, b.disk, b.object_key
            FROM prc_process_runs r
            JOIN prc_documents d ON d.id=CASE WHEN r.trigger_key LIKE ? THEN (r.configuration_snapshot->>'document_id')::bigint END
            LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
            LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE r.discovery_outcome='collecting' AND r.cancel_requested_at IS NULL
              AND (d.removed_at IS NOT NULL
                  OR (r.configuration_snapshot->>'restore_version_id' IS NOT NULL
                      AND r.configuration_snapshot->>'restore_version_id' IS DISTINCT FROM d.current_version_id::text)
                  OR (NOT EXISTS (
                  SELECT 1 FROM prc_process_runs o JOIN prc_process_work w ON w.origin_run_id=o.id
                  WHERE o.trigger_key='archive-member-restore:' || r.id::text AND w.stage='prepare'
                    AND w.state IN ('ready','admitted','running','deferred','blocked')
              ) AND NOT EXISTS (
                  SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                  AND i.subject_id=d.id::text AND i.stage='download' AND i.state IN ('active','pending')
              )))
            ORDER BY r.requested_at,r.id LIMIT 50", [self::TRIGGER_PREFIX.'%']);
    }

    /** The caller already holds the document lock. */
    public function lockPending(ProcessUuid $id): bool
    {
        CallerTransaction::require('Manual document analysis allocation');

        return LedgerRow::one("SELECT id FROM prc_process_runs WHERE id=? AND trigger_key LIKE ?
            AND discovery_outcome='collecting' AND cancel_requested_at IS NULL FOR UPDATE",
            [$id->value, self::TRIGGER_PREFIX.'%']) !== null;
    }

    public function hasPending(int $documentId): bool
    {
        return DB::table('prc_process_runs')->where('trigger_key', 'like', self::prefix($documentId).'%')
            ->where('discovery_outcome', 'collecting')->whereNull('cancel_requested_at')->exists();
    }

    private static function prefix(int $documentId): string
    {
        return self::TRIGGER_PREFIX.$documentId.':';
    }
}
