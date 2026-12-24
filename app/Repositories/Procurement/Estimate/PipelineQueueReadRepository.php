<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\ManagedLane;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\TelemetryValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class PipelineQueueReadRepository
{
    /** @var list<string> */
    private const array LANE_ORDER = [
        ManagedLane::Download->value,
        ManagedLane::Prepare->value,
        ManagedLane::Analysis->value,
        ManagedLane::AnalysisScreening->value,
        ManagedLane::AnalysisExtraction->value,
        ManagedLane::Publication->value,
    ];

    /** @var list<string> */
    private const array STAGE_ORDER = [
        StageCode::Download->value,
        StageCode::Prepare->value,
        StageCode::Screening->value,
        StageCode::Extraction->value,
        StageCode::Publication->value,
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
            ->selectRaw("lane_id, count(*) AS outstanding, count(*) FILTER (WHERE state = '".AdmissionGroupState::Running->value."') AS running")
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
            ->whereIn('w.state', [WorkState::Ready->value, WorkState::Admitted->value, WorkState::Running->value, WorkState::Deferred->value, WorkState::Blocked->value, WorkState::FailedItem->value])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', WorkState::FailedItem->value)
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
                WorkState::Ready->value => $byStage[$stage]['ready'] = $count,
                WorkState::Admitted->value => $byStage[$stage]['admitted'] = $count,
                WorkState::Running->value => $byStage[$stage]['running'] = $count,
                WorkState::Deferred->value => $byStage[$stage]['deferred'] = $count,
                WorkState::Blocked->value => $byStage[$stage]['blocked'] = $count,
                WorkState::FailedItem->value => $byStage[$stage]['failed_item'] = $count,
                default => null,
            };
            if (in_array($state, [WorkState::Ready->value, WorkState::Admitted->value, WorkState::Deferred->value], true)) {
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
            ->whereIn('w.state', [WorkState::FailedItem->value, WorkState::Blocked->value])
            ->where(static function (Builder $query): void {
                $query->where('w.state', '<>', WorkState::FailedItem->value)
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
