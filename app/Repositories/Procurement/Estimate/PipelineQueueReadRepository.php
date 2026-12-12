<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Repositories\Procurement\Process\Support\TelemetryValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class PipelineQueueReadRepository
{
    /** @var list<string> */
    private const array LANE_ORDER = [
        'download',
        'prepare',
        'analysis',
        'analysis.screening',
        'analysis.extraction',
        'publication',
    ];

    /** @var list<string> */
    private const array STAGE_ORDER = [
        'download',
        'prepare',
        'screening',
        'extraction',
        'publication',
    ];

    /** @return list<array{lane_key: string, active: int, outstanding: int, max_running: int, max_outstanding: int}> */
    public function lanes(): array
    {
        $lanes = DB::table('prc_process_lanes')
            ->whereIn('lane_key', self::LANE_ORDER)
            ->get(['id', 'lane_key', 'max_running', 'max_outstanding'])
            ->keyBy('lane_key');

        $countsByLaneId = [];
        $rows = DB::table('prc_process_reservations')
            ->selectRaw("lane_id, count(*) AS outstanding, count(*) FILTER (WHERE state = 'running') AS running")
            ->groupBy('lane_id')
            ->get();

        foreach ($rows as $row) {
            $countsByLaneId[TelemetryValue::text($row->lane_id)] = [
                'active' => TelemetryValue::count($row->running),
                'outstanding' => TelemetryValue::count($row->outstanding),
            ];
        }

        $result = [];
        foreach (self::LANE_ORDER as $laneKey) {
            $lane = $lanes->get($laneKey);
            if ($lane === null) {
                continue;
            }
            $counts = $countsByLaneId[TelemetryValue::text($lane->id)] ?? ['active' => 0, 'outstanding' => 0];
            $result[] = [
                'lane_key' => $laneKey,
                'active' => $counts['active'],
                'outstanding' => $counts['outstanding'],
                'max_running' => TelemetryValue::count($lane->max_running),
                'max_outstanding' => TelemetryValue::count($lane->max_outstanding),
            ];
        }

        return $result;
    }

    /** @return list<array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}> */
    public function queues(): array
    {
        /** @var array<string, array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}> $byStage */
        $byStage = [];
        foreach (self::STAGE_ORDER as $stage) {
            $byStage[$stage] = [
                'stage' => $stage,
                'ready' => 0,
                'admitted' => 0,
                'running' => 0,
                'deferred' => 0,
                'blocked' => 0,
                'failed_item' => 0,
                'total_pending' => 0,
            ];
        }

        $rows = DB::table('prc_process_work as w')
            ->whereIn('w.stage', self::STAGE_ORDER)
            ->whereIn('w.state', ['ready', 'admitted', 'running', 'deferred', 'blocked', 'failed_item'])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', 'failed_item')
                    ->orWhereNotExists(static function (Builder $sub): void {
                        $sub->select(DB::raw('1'))
                            ->from('prc_process_work as s')
                            ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
                    });
            })
            ->selectRaw('w.stage, w.state, count(*) AS total')
            ->groupBy('w.stage', 'w.state')
            ->get();

        foreach ($rows as $row) {
            $stage = TelemetryValue::text($row->stage);
            $state = TelemetryValue::text($row->state);
            if (! isset($byStage[$stage])) {
                continue;
            }
            $count = TelemetryValue::count($row->total);
            match ($state) {
                'ready' => $byStage[$stage]['ready'] = $count,
                'admitted' => $byStage[$stage]['admitted'] = $count,
                'running' => $byStage[$stage]['running'] = $count,
                'deferred' => $byStage[$stage]['deferred'] = $count,
                'blocked' => $byStage[$stage]['blocked'] = $count,
                'failed_item' => $byStage[$stage]['failed_item'] = $count,
                default => null,
            };
            if (in_array($state, ['ready', 'admitted', 'deferred'], true)) {
                $byStage[$stage]['total_pending'] += $count;
            }
        }

        return array_values($byStage);
    }

    /** @return list<array{id: string, stage: string, state: string, reason_code: string, document_id: ?int, updated_at: string, transition_seq: int}> */
    public function recentFailures(): array
    {
        $rows = DB::table('prc_process_work as w')
            ->whereIn('w.stage', self::STAGE_ORDER)
            ->whereIn('w.state', ['failed_item', 'blocked'])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', 'failed_item')
                    ->orWhereNotExists(static function (Builder $sub): void {
                        $sub->select(DB::raw('1'))
                            ->from('prc_process_work as s')
                            ->whereRaw("s.work_identity->'manual_retry'->>'retry_of_work_id' = w.id::text");
                    });
            })
            ->orderByDesc('w.updated_at')
            ->limit(10)
            ->get(['w.id', 'w.stage', 'w.state', 'w.reason_code', 'w.document_id', 'w.updated_at', 'w.transition_seq']);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => TelemetryValue::text($row->id),
                'stage' => TelemetryValue::text($row->stage),
                'state' => TelemetryValue::text($row->state),
                'reason_code' => is_string($row->reason_code) && $row->reason_code !== '' ? $row->reason_code : 'unknown',
                'document_id' => $row->document_id !== null ? TelemetryValue::count($row->document_id) : null,
                'updated_at' => TelemetryValue::text($row->updated_at),
                'transition_seq' => TelemetryValue::count($row->transition_seq),
            ];
        }

        return $result;
    }
}
