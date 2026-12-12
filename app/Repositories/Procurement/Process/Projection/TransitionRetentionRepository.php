<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class TransitionRetentionRepository
{
    private const string TERMINAL_WORK = "('succeeded','failed_item','cancelled','superseded')";

    /**
     * @param  array{time: string, id: string}|null  $cursor
     * @return list<ProcessUuid>
     */
    public function candidates(string $cutoff, string $auditCutoff, int $limit, ?array &$cursor = null): array
    {
        $terminalWork = self::TERMINAL_WORK;
        $after = $cursor === null ? '' : 'AND (t.occurred_at, t.event_id) > (?::timestamptz, ?::uuid)';
        $bindings = $cursor === null ? [] : [$cursor['time'], $cursor['id']];
        $rows = LedgerRow::all(
            "SELECT t.event_id, t.occurred_at::text AS occurred_at FROM prc_process_transitions t
             WHERE t.occurred_at < ?::timestamptz
               AND (t.actor_kind <> 'operator' OR t.occurred_at < ?::timestamptz)
               AND (
                 (t.entity_kind = 'work' AND EXISTS (SELECT 1 FROM prc_process_work w WHERE w.id = t.work_id AND w.state IN {$terminalWork})
                   AND EXISTS (SELECT 1 FROM prc_process_transitions n WHERE n.work_id = t.work_id AND n.entity_seq > t.entity_seq))
                 OR (t.entity_kind = 'incident' AND EXISTS (SELECT 1 FROM prc_process_incidents i WHERE i.id = t.incident_id AND i.state = 'resolved')
                   AND EXISTS (SELECT 1 FROM prc_process_transitions n WHERE n.incident_id = t.incident_id AND n.entity_seq > t.entity_seq))
                 OR (t.entity_kind = 'control' AND EXISTS (SELECT 1 FROM prc_process_transitions n WHERE n.control_id = t.control_id AND n.entity_seq > t.entity_seq))
                 OR (t.entity_kind = 'run' AND EXISTS (SELECT 1 FROM prc_process_runs r WHERE r.id = t.run_id AND r.discovery_outcome <> 'collecting')
                   AND NOT EXISTS (SELECT 1 FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id
                                   WHERE rw.run_id = t.run_id AND rw.accounting_role = 'required' AND w.state NOT IN {$terminalWork})
                   AND EXISTS (SELECT 1 FROM prc_process_transitions n WHERE n.run_id = t.run_id AND n.entity_seq > t.entity_seq))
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
}
