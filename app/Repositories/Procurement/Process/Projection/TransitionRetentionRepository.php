<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\DiscoveryOutcome;
use App\Enums\Procurement\Process\Governance\IncidentState;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Repositories\Storage\PartitionRepository;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Репозиторий политики удержания и холодного архива партиций `prc_process_transitions` (ADR 0012, M3.2).
 * По утверждённому решению ADR 0012 последний tombstone-переход сущности старше TTL в
 * `prc_process_transitions` не удерживается: актуальное состояние хранится в доменных таблицах.
 */
final readonly class TransitionRetentionRepository
{
    private const string TERMINAL_WORK = '('.WorkStateSql::TERMINAL.')';

    private const int EXPORT_CHUNK_SIZE = 1000;

    /** @var list<string> */
    private const array ARCHIVE_COLUMNS = [
        'event_id',
        'entity_kind',
        'work_id',
        'run_id',
        'control_id',
        'incident_id',
        'entity_seq',
        'previous_state',
        'new_state',
        'reason_code',
        'actor_kind',
        'actor_id',
        'generation',
        'details',
        'details_schema_version',
        'occurred_at',
        'schema_version',
    ];

    /**
     * @param  array{time: string, id: string}|null  $cursor
     * @return list<ProcessUuid>
     */
    public function candidates(string $cutoff, string $auditCutoff, int $limit, ?array &$cursor = null): array
    {
        $terminalWork = self::TERMINAL_WORK;
        $after = $cursor === null ? '' : 'AND (t.occurred_at, t.event_id) > (?::timestamptz, ?::uuid)';
        $bindings = $cursor === null ? [] : [$cursor['time'], $cursor['id']];
        $discoveryCollecting = DiscoveryOutcome::Collecting->value;
        $entityRun = TransitionEntityKind::Run->value;
        $entityWork = TransitionEntityKind::Work->value;
        $entityControl = TransitionEntityKind::Control->value;
        $entityIncident = TransitionEntityKind::Incident->value;
        $resolved = IncidentState::Resolved->value;
        $required = AccountingRole::Required->value;
        $rows = LedgerRow::all(
            "SELECT t.event_id, t.occurred_at::text AS occurred_at FROM prc_process_transitions t
             WHERE t.occurred_at < ?::timestamptz
               AND (t.actor_kind <> 'operator' OR t.occurred_at < ?::timestamptz)
               AND (
                 (t.entity_kind = '{$entityWork}' AND EXISTS (SELECT 1 FROM prc_process_work w WHERE w.id = t.work_id AND w.state IN {$terminalWork}))
                 OR (t.entity_kind = '{$entityIncident}' AND EXISTS (SELECT 1 FROM prc_process_incidents i WHERE i.id = t.incident_id AND i.state = '{$resolved}'))
                 OR (t.entity_kind = '{$entityControl}')
                 OR (t.entity_kind = '{$entityRun}' AND EXISTS (SELECT 1 FROM prc_process_runs r WHERE r.id = t.run_id AND r.discovery_outcome <> '{$discoveryCollecting}')
                   AND NOT EXISTS (SELECT 1 FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id
                                   WHERE rw.run_id = t.run_id AND rw.accounting_role = '{$required}' AND w.state NOT IN {$terminalWork}))
               )
             {$after}
             ORDER BY t.occurred_at, t.event_id
             LIMIT ?",
            [$cutoff, $auditCutoff, ...$bindings, $limit],
        );

        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        $cursor = $last !== null && count($rows) === $limit
            ? ['time' => $last->string('occurred_at'), 'id' => $last->string('event_id')]
            : null;

        return array_map(static fn (LedgerRow $row): ProcessUuid => new ProcessUuid($row->string('event_id')), $rows);
    }

    public function partitionExists(string $partitionName): bool
    {
        $qualifiedSql = $this->validatedQuotedRelation($partitionName);

        return DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$qualifiedSql]) === true;
    }

    public function partitionRowCount(string $partitionName): int
    {
        $quoted = $this->validatedQuotedRelation($partitionName);
        $row = LedgerRow::one("SELECT count(*) AS n FROM {$quoted}");

        return ($row ?? throw new \LogicException('Aggregate query always returns a row.'))->int('n');
    }

    /**
     * Потоковый детерминированный экспорт партиции в COPY-совместимый CSV (HEADER true)
     * в указанный временный файл с keyset-пагинацией по `(occurred_at, event_id)`.
     *
     * @return array{row_count: int, raw_sha256: string, raw_bytes: int}
     */
    public function exportPartitionToCsvFile(string $partitionName, string $targetPath): array
    {
        $quoted = $this->validatedQuotedRelation($partitionName);
        $handle = fopen($targetPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open archive temp file for writing: '.$targetPath);
        }

        $hashCtx = hash_init('sha256');
        $rawBytes = 0;
        $rowCount = 0;
        $writeLine = static function (string $line) use ($handle, $hashCtx, &$rawBytes): void {
            $written = fwrite($handle, $line);
            if ($written !== strlen($line)) {
                throw new RuntimeException('Failed to write complete CSV line to archive temp file.');
            }
            hash_update($hashCtx, $line);
            $rawBytes += $written;
        };

        try {
            $writeLine(implode(',', self::ARCHIVE_COLUMNS)."\n");

            $lastOccurredAt = null;
            $lastEventId = null;

            do {
                if ($lastOccurredAt === null) {
                    $rows = DB::select(
                        "SELECT event_id::text AS event_id, entity_kind, work_id::text AS work_id,
                                run_id::text AS run_id, control_id::text AS control_id, incident_id::text AS incident_id,
                                entity_seq, previous_state, new_state, reason_code, actor_kind, actor_id,
                                generation, details::text AS details, details_schema_version,
                                occurred_at::text AS occurred_at, schema_version
                         FROM {$quoted}
                         ORDER BY occurred_at ASC, event_id ASC
                         LIMIT ?",
                        [self::EXPORT_CHUNK_SIZE],
                    );
                } else {
                    $rows = DB::select(
                        "SELECT event_id::text AS event_id, entity_kind, work_id::text AS work_id,
                                run_id::text AS run_id, control_id::text AS control_id, incident_id::text AS incident_id,
                                entity_seq, previous_state, new_state, reason_code, actor_kind, actor_id,
                                generation, details::text AS details, details_schema_version,
                                occurred_at::text AS occurred_at, schema_version
                         FROM {$quoted}
                         WHERE (occurred_at, event_id) > (?::timestamptz, ?::uuid)
                         ORDER BY occurred_at ASC, event_id ASC
                         LIMIT ?",
                        [$lastOccurredAt, $lastEventId, self::EXPORT_CHUNK_SIZE],
                    );
                }

                foreach ($rows as $row) {
                    if (! $row instanceof \stdClass || ! is_string($row->occurred_at) || ! is_string($row->event_id)) {
                        throw new RuntimeException('Invalid transition archive cursor.');
                    }
                    $fields = [];
                    foreach (self::ARCHIVE_COLUMNS as $column) {
                        $value = $row->{$column} ?? null;
                        $fields[] = self::formatPgCsvField($value);
                    }
                    $writeLine(implode(',', $fields)."\n");
                    $rowCount++;
                    $lastOccurredAt = $row->occurred_at;
                    $lastEventId = $row->event_id;
                }
            } while (count($rows) === self::EXPORT_CHUNK_SIZE);
        } finally {
            fclose($handle);
        }

        return [
            'row_count' => $rowCount,
            'raw_sha256' => hash_final($hashCtx),
            'raw_bytes' => $rawBytes,
        ];
    }

    /**
     * Помечает полную историю (с нуля без checkpoint) как неполную после архивации и допуска DROP партиции.
     * Checkpoint-rebuild продолжает работать от последнего закрытого checkpoint.
     *
     * @param  list<string>  $projectorKeys
     */
    public function markHistoryArchived(array $projectorKeys): void
    {
        if ($projectorKeys === []) {
            return;
        }
        $placeholders = LedgerRow::placeholders(count($projectorKeys));
        DB::update(
            "UPDATE prc_process_projection_states
             SET history_complete = false,
                 history_pruned_at = COALESCE(history_pruned_at, clock_timestamp())
             WHERE projector_key IN ({$placeholders})",
            $projectorKeys,
        );
    }

    private function validatedQuotedRelation(string $partitionName): string
    {
        if (preg_match(PartitionRepository::TABLE_IDENTIFIER_PATTERN, $partitionName) !== 1) {
            throw new RuntimeException('Invalid partition identifier: '.$partitionName);
        }

        // Валидатор допускает только простые имена и одну необязательную схему.
        return '"'.str_replace('.', '"."', $partitionName).'"';
    }

    /** Форматирует поле по правилам PostgreSQL COPY CSV: NULL -> пусто без кавычек, "" -> '""'. */
    private static function formatPgCsvField(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_scalar($value)) {
            throw new RuntimeException('Invalid transition archive field.');
        }
        $string = is_bool($value) ? ($value ? 't' : 'f') : (string) $value;
        if ($string === '') {
            return '""';
        }
        if (strpbrk($string, ",\"\n\r") !== false) {
            return '"'.str_replace('"', '""', $string).'"';
        }

        return $string;
    }
}
