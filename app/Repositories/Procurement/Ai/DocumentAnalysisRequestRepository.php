<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\RunKind;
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

    public function __construct(private RunStoreRepository $runs) {}

    public function enqueueLocked(int $documentId, ProcessUuid $commandId, PinnedLlmContext $context, int $actorId, bool $forceFresh = false): void
    {
        CallerTransaction::require('Manual document analysis request');
        $document = LedgerRow::one('SELECT id, current_version_id, source_document_key FROM prc_documents WHERE id=? AND removed_at IS NULL FOR UPDATE', [$documentId]);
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
        $configuration = CanonicalJson::encode($payload);
        $existing = LedgerRow::one('SELECT trigger_key, requested_by, configuration_snapshot::text AS configuration FROM prc_process_runs WHERE id=?', [$id->value]);
        if ($existing !== null) {
            if ($existing->nullableString('trigger_key') !== $trigger || $existing->nullableInt('requested_by') !== $actorId
                || CanonicalJson::encode(CanonicalJson::decodeObject($existing->string('configuration'))) !== $configuration) {
                throw new \InvalidArgumentException('Параметры повторной команды отличаются.');
            }

            return;
        }
        if ($this->hasPending($documentId)) {
            throw new \InvalidArgumentException('Этот документ уже поставлен в очередь анализа.');
        }
        $this->runs->storeRun($id, RunKind::Manual, $trigger, null, new VersionedPayload($configuration, 1),
            $actorId, ProcessUuid::derived('document-analysis-requested:'.$id->value), ProcessUuid::derived('document-analysis-project:'.$id->value));
    }

    /** @return list<LedgerRow> */
    public function pending(): array
    {
        return LedgerRow::all("SELECT r.id, r.requested_by, d.id AS document_id, d.current_version_id, d.head_generation,
                r.configuration_snapshot->>'command_id' AS command_id, r.configuration_snapshot->>'llm' AS llm,
                COALESCE((r.configuration_snapshot->>'force_fresh')::boolean, false) AS force_fresh,
                b.disk, b.object_key
            FROM prc_process_runs r
            JOIN prc_documents d ON d.id=CASE WHEN r.trigger_key LIKE ? THEN (r.configuration_snapshot->>'document_id')::bigint END
            LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
            LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE r.discovery_outcome='collecting' AND r.cancel_requested_at IS NULL
              AND (d.removed_at IS NOT NULL OR NOT EXISTS (
                  SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='prc_documents'
                  AND i.subject_id=d.id::text AND i.stage='download' AND i.state IN ('active','pending')
              ))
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
