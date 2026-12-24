<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\ManualAnalysisCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Open manual Process runs are the durable queue before a document has an analysis input. */
final readonly class DocumentAnalysisRequestRepository
{
    public const string TRIGGER_PREFIX = 'document-analysis:';

    /** @var list<string> */
    private const array COMMAND_KEYS = [
        'pipeline',
        'document_id',
        'command_id',
        'llm',
        'force_fresh',
        'restore_version_id',
        'previous_analysis_run_id',
        'archive_deletion_generation',
    ];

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
    public function pending(?string $afterRequestedAt = null, ?string $afterId = null, int $limit = 50): array
    {
        if (($afterRequestedAt === null) !== ($afterId === null)) {
            throw new \InvalidArgumentException('Курсор списка ручных заявок требует оба значения (requested_at, id).');
        }

        $bindings = [self::TRIGGER_PREFIX.'%'];
        $cursorSql = '';
        if ($afterRequestedAt !== null && $afterId !== null) {
            $cursorSql = ' AND (r.requested_at, r.id) > (?::timestamptz, ?::uuid)';
            $bindings[] = $afterRequestedAt;
            $bindings[] = $afterId;
        }
        $bindings[] = max(1, $limit);

        // Типы полей JSON проверяются по одной заявке. Ошибка приведения в SELECT
        // остановила бы все 50 команд. Документ берём из независимого ключа запуска.
        $stageDownload = StageCode::Download->value;
        $subjectDocuments = SubjectKind::Document->value;
        $stagePrepare = StageCode::Prepare->value;
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $runKindManual = RunKind::Manual->value;
        $workStateOutstanding = WorkStateSql::OUTSTANDING;
        $workStateOpenIntents = WorkStateSql::OPEN_INTENTS;

        return LedgerRow::all("SELECT r.id, r.requested_at::text AS requested_at, r.trigger_key, r.requested_by, r.xmin::text, r.ctid::text,
                r.configuration_snapshot::text AS configuration, r.configuration_schema_version,
                encode(r.configuration_hash, 'hex') AS configuration_hash,
                d.id AS document_id, d.current_version_id, d.head_generation,
                EXISTS (SELECT 1 FROM prc_process_runs o WHERE o.trigger_key='archive-member-restore:' || r.id::text) AS archive_attempted,
                v.parent_version_id, d.parent_document_id, b.deletion_marked_at IS NOT NULL AS deletion_marked, b.disk, b.object_key
            FROM prc_process_runs r
            LEFT JOIN prc_documents d ON d.id = CASE
                WHEN pg_input_is_valid(split_part(r.trigger_key, ':', 2), 'bigint')
                THEN split_part(r.trigger_key, ':', 2)::bigint END
            LEFT JOIN prc_document_versions v ON v.id=d.current_version_id
            LEFT JOIN prc_document_blobs b ON b.id=v.blob_id
            WHERE r.trigger_key LIKE ? AND r.kind='{$runKindManual}' AND r.discovery_outcome='{$discoveryCollecting}' AND r.cancel_requested_at IS NULL
              AND (d.id IS NULL OR d.removed_at IS NOT NULL
                  OR (r.configuration_snapshot->>'restore_version_id' IS NOT NULL
                      AND r.configuration_snapshot->>'restore_version_id' IS DISTINCT FROM d.current_version_id::text)
                  OR (NOT EXISTS (
                  SELECT 1 FROM prc_process_runs o JOIN prc_process_work w ON w.origin_run_id=o.id
                  WHERE o.trigger_key='archive-member-restore:' || r.id::text AND w.stage='{$stagePrepare}'
                    AND w.state IN ({$workStateOutstanding})
              ) AND NOT EXISTS (
                  SELECT 1 FROM prc_operation_intents i WHERE i.subject_kind='{$subjectDocuments}'
                  AND i.subject_id=d.id::text AND i.stage='{$stageDownload}' AND i.state IN ({$workStateOpenIntents})
              ))){$cursorSql}
            ORDER BY r.requested_at, r.id LIMIT ?", $bindings);
    }

    public function command(LedgerRow $request): ManualAnalysisCommand
    {
        $object = CanonicalJson::decodeObject($request->string('configuration'));
        $payload = get_object_vars($object);
        $documentId = $request->nullableInt('document_id');
        $actorId = $request->nullableInt('requested_by');
        $restore = $payload['restore_version_id'] ?? null;
        $previous = $payload['previous_analysis_run_id'] ?? null;
        $forceFresh = $payload['force_fresh'] ?? false;
        $archive = $payload['archive_deletion_generation'] ?? null;
        // В версии 1 отсутствующие параметры опускаются, явный null теряет привязку.
        if ($request->int('configuration_schema_version') !== 1 || in_array(null, $payload, true)
            || array_diff(array_keys($payload), self::COMMAND_KEYS) !== []
            || ! hash_equals($request->string('configuration_hash'), CanonicalJson::hash($object))
            || $documentId === null || $documentId < 1 || $actorId === null || $actorId < 1
            || ($payload['pipeline'] ?? null) !== 'document_analysis'
            || ($payload['document_id'] ?? null) !== $documentId
            || ! is_string($payload['command_id'] ?? null) || ! is_string($payload['llm'] ?? null)
            || ! is_bool($forceFresh)
            || ($restore !== null && (! is_int($restore) || $restore < 1))
            || ($previous !== null && (! is_string($previous) || $restore === null))
            || ($archive !== null && (! is_int($archive) || $archive < 0 || $restore === null))) {
            throw new \InvalidArgumentException('Неверные параметры ручного анализа.');
        }

        $command = new ProcessUuid($payload['command_id']);
        $id = ProcessUuid::derived('analysis-command:'.$command->value);
        if ($request->string('id') !== $id->value || $request->string('trigger_key') !== self::prefix($documentId).$command->value) {
            throw new \InvalidArgumentException('Команда не соответствует заявке на анализ.');
        }

        return new ManualAnalysisCommand(
            requestId: $id, commandId: $command, actorId: $actorId, documentId: $documentId,
            context: PinnedLlmContext::restore($payload['llm']), forceFresh: $forceFresh,
            restoreVersionId: $restore, previousRunId: $previous === null ? null : new ProcessUuid($previous),
        );
    }

    /** xmin и ctid используются только между чтением очереди и блокировкой той же строки. */
    public function lockPending(LedgerRow $request): bool
    {
        CallerTransaction::require('Manual document analysis allocation');

        return LedgerRow::one("SELECT id FROM prc_process_runs WHERE id=? AND xmin::text=? AND ctid::text=?
            AND discovery_outcome='".DiscoveryOutcome::Collecting->value."' AND cancel_requested_at IS NULL FOR UPDATE",
            [$request->string('id'), $request->string('xmin'), $request->string('ctid')]) !== null;
    }

    public function hasPending(int $documentId): bool
    {
        return DB::table('prc_process_runs')->where('trigger_key', 'like', self::prefix($documentId).'%')
            ->where('discovery_outcome', DiscoveryOutcome::Collecting->value)->whereNull('cancel_requested_at')->exists();
    }

    /**
     * @param  list<int>  $documentIds
     * @return array<int, true>
     */
    public function pendingDocumentIds(array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $prefixLen = strlen(self::TRIGGER_PREFIX);
        $keys = DB::table('prc_process_runs')
            ->where('discovery_outcome', DiscoveryOutcome::Collecting->value)
            ->whereNull('cancel_requested_at')
            ->where(static function (Builder $query) use ($documentIds): void {
                foreach ($documentIds as $documentId) {
                    $query->orWhere('trigger_key', 'like', self::prefix($documentId).'%');
                }
            })
            ->pluck('trigger_key')
            ->all();

        $pending = [];
        foreach ($keys as $key) {
            if (! is_string($key) || ! str_starts_with($key, self::TRIGGER_PREFIX)) {
                continue;
            }
            $rest = substr($key, $prefixLen);
            $colon = strpos($rest, ':');
            if ($colon === false) {
                continue;
            }
            $idPart = substr($rest, 0, $colon);
            if (ctype_digit($idPart)) {
                $pending[(int) $idPart] = true;
            }
        }

        return $pending;
    }

    private static function prefix(int $documentId): string
    {
        return self::TRIGGER_PREFIX.$documentId.':';
    }
}
