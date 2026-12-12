<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Read-only выборки ledger для correlation и operator read model; ничего не пишет и не блокирует. */
final readonly class RunReadRepository
{
    /**
     * Origin run и cohort work для correlation attempt: источник — БД, не Redis payload.
     *
     * @return array{run_id: ?ProcessUuid, cohort_key: string}|null null — work не найдена
     */
    public function correlationFor(WorkId $workId): ?array
    {
        $row = LedgerRow::one(
            "SELECT w.origin_run_id,
                    CASE WHEN p.code IS NOT NULL AND w.cohort_key = ('platform:' || w.platform_id::text) THEN 'platform:' || p.code ELSE w.cohort_key END AS cohort_key
             FROM prc_process_work w LEFT JOIN prc_platforms p ON p.id = w.platform_id
             WHERE w.id = ?",
            [$workId->value->value],
        );
        if ($row === null) {
            return null;
        }
        $runId = $row->nullableString('origin_run_id');

        return ['run_id' => $runId === null ? null : new ProcessUuid($runId), 'cohort_key' => $row->string('cohort_key')];
    }

    /**
     * Header run (discovery contract, факт старта, explicit cancel) и links, сгруппированные по ТЕКУЩЕМУ
     * состоянию work и accounting_role, ОДНИМ statement (один snapshot): reducer не смешивает cancel флаг
     * более раннего чтения с work states более позднего. Одна work может быть нужна нескольким runs; read
     * relation не удваивает executed, `created` — только relation=created. Строки без links (`state` NULL)
     * — run без work.
     *
     * @return array{header: array{outcome: string, reason: ?string, started: bool, cancelled: bool}, groups: list<array{state: string, role: string, links: int, created: int}>}|null null — run не найден
     */
    public function runSnapshot(ProcessUuid $runId): ?array
    {
        $rows = LedgerRow::all(
            "SELECT r.discovery_outcome, r.discovery_reason_code, r.started_at IS NOT NULL AS started, r.cancel_requested_at IS NOT NULL AS cancelled,
                    g.state, g.accounting_role, g.links, g.created
             FROM prc_process_runs r
             LEFT JOIN (
                 SELECT rw.run_id, w.state, rw.accounting_role, count(*) AS links,
                        count(*) FILTER (WHERE rw.relation = 'created') AS created
                 FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id
                 WHERE rw.run_id = ? GROUP BY rw.run_id, w.state, rw.accounting_role
             ) g ON g.run_id = r.id
             WHERE r.id = ?",
            [$runId->value, $runId->value],
        );
        if ($rows === []) {
            return null;
        }
        $groups = [];
        foreach ($rows as $row) {
            if ($row->nullableString('state') === null) {
                continue;
            }
            $groups[] = [
                'state' => $row->string('state'),
                'role' => $row->string('accounting_role'),
                'links' => $row->int('links'),
                'created' => $row->int('created'),
            ];
        }

        return [
            'header' => ['outcome' => $rows[0]->string('discovery_outcome'), 'reason' => $rows[0]->nullableString('discovery_reason_code'),
                'started' => $rows[0]->bool('started'), 'cancelled' => $rows[0]->bool('cancelled')],
            'groups' => $groups,
        ];
    }

    /** @return list<array{role: string, stage: string, state: string, reason: ?string, count: int, first_due_at: ?string, example_work_id: string}> */
    public function workGroups(ProcessUuid $runId): array
    {
        $rows = LedgerRow::all("SELECT rw.accounting_role, w.stage, w.state, w.reason_code, count(*) AS total,
                min(w.id::text) AS example_id, min(w.due_at) AS first_due_at
            FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id
            WHERE rw.run_id = ? GROUP BY rw.accounting_role, w.stage, w.state, w.reason_code
            ORDER BY (rw.accounting_role = 'required') DESC,
                (w.state IN ('blocked','failed_item')) DESC, (w.state = 'deferred') DESC,
                total DESC, w.stage, w.state, w.reason_code LIMIT 20", [$runId->value]);

        return array_map(static fn (LedgerRow $row): array => [
            'role' => $row->string('accounting_role'), 'stage' => $row->string('stage'),
            'state' => $row->string('state'), 'reason' => $row->nullableString('reason_code'),
            'count' => $row->int('total'), 'first_due_at' => $row->nullableString('first_due_at'),
            'example_work_id' => $row->string('example_id'),
        ], $rows);
    }

    /** @param Builder<Model> $query
     * @return Builder<Model>
     */
    public function withWorkCounts(Builder $query): Builder
    {
        $required = AccountingRole::Required->value;
        $counts = DB::table(table: 'prc_process_run_work', as: 'links')
            ->join(table: 'prc_process_work as work', first: 'work.id', operator: '=', second: 'links.work_id')
            ->whereColumn(first: 'links.run_id', operator: '=', second: 'prc_process_runs.id')
            ->selectRaw('count(*) as linked_total')
            ->selectRaw(expression: 'count(*) filter (where links.accounting_role = ?) as required_total', bindings: [$required]);

        foreach (WorkState::cases() as $state) {
            $counts->selectRaw(
                expression: "count(*) filter (where links.accounting_role = ? and work.state = ?) as required_{$state->value}",
                bindings: [$required, $state->value],
            );
        }

        return $query->with('requestedBy')
            ->addSelect(['prc_process_runs.*', 'work_counts.*'])
            ->leftJoinLateral(query: $counts, as: 'work_counts')
            ->withCasts(['required_total' => 'integer']);
    }
}
