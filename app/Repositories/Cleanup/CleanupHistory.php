<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupResult;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class CleanupHistory
{
    /** @return array<string,int> */
    public function lastAttempts(): array
    {
        $times = [];
        foreach (DB::table('cleanup_handler_runs')->selectRaw('handler, max(started_at) as last_at')->groupBy('handler')->get() as $row) {
            if (! is_string($row->handler) || ! is_string($row->last_at)) {
                throw new \UnexpectedValueException('Некорректная запись истории очистки.');
            }
            $times[$row->handler] = (new DateTimeImmutable($row->last_at))->getTimestamp();
        }

        return $times;
    }

    public function start(DateTimeImmutable $now): int
    {
        $expired = DB::table('cleanup_runs')->select('id')
            ->where('started_at', '<', $now->modify('-30 days')->format('Y-m-d H:i:s.uP'))
            ->orderBy('started_at')->limit(500)->lock('FOR UPDATE SKIP LOCKED');
        DB::table('cleanup_runs')->whereIn('id', $expired)->delete();

        return DB::table('cleanup_runs')->insertGetId(['started_at' => $now->format('Y-m-d H:i:s.uP'), 'status' => 'running']);
    }

    public function record(int $run, string $key, ?CleanupPolicy $policy, DateTimeImmutable $start, int $durationMs, CleanupResult $result): void
    {
        DB::table('cleanup_handler_runs')->insert([
            'cleanup_run_id' => $run,
            'handler' => $key,
            'started_at' => $start->format('Y-m-d H:i:s.uP'),
            'duration_ms' => $durationMs,
            'policy' => $policy === null ? null : json_encode($policy, JSON_THROW_ON_ERROR),
            'status' => $result->status(),
            'eligible' => $result->eligible,
            'deleted' => $result->deleted,
            'archived' => $result->archived,
            'failed' => $result->failed,
            'skipped' => $result->skipped,
            'candidate_bytes' => $result->bytes,
            'reason' => $result->reason,
        ]);
    }

    public function finish(int $run, bool $failed, DateTimeImmutable $now): void
    {
        DB::table('cleanup_runs')->where('id', $run)->update([
            'finished_at' => $now->format('Y-m-d H:i:s.uP'),
            'status' => $failed ? 'failed' : 'success',
        ]);
    }

    /** @return array<int,\stdClass> */
    public function recent(): array
    {
        return DB::table('cleanup_handler_runs as h')->join('cleanup_runs as r', 'r.id', 'h.cleanup_run_id')
            ->select(['h.*', 'r.status as run_status'])->orderByDesc('h.id')->limit(30)->get()->all();
    }
}
