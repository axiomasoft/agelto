<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Repositories;

use App\Enums\Procurement\Discovery\CallOutcome;
use App\Enums\Procurement\Discovery\JobState;
use App\Enums\Procurement\Discovery\RunStatus;
use App\Services\Procurement\Discovery\Execution\CallBudget;
use App\Services\Procurement\Discovery\Execution\CallResolution;
use App\Services\Procurement\Discovery\Execution\MissingReceipt;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Work;
use App\Services\Procurement\Discovery\Text;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Support\Facades\DB;

final class CallRepository
{
    /** Called under policy → run locks. */
    public function pending(): ?SqlRow
    {
        $callUnknown = CallOutcome::Unknown->value;
        $callSubmitted = CallOutcome::Submitted->value;
        $callReserved = CallOutcome::Reserved->value;

        return SqlRow::one(<<<SQL
            SELECT j.id,j.input_hash,j.run_id,j.document_version_id,c.request_key,c.payload_hash,
                coalesce(j.lease_until>clock_timestamp(),false) AS busy,
                c.raw_hash, c.usage->>'resolve_by' IS NOT NULL AS contracted,
                coalesce((c.usage->>'resolve_by')::timestamptz<=clock_timestamp(),false) AS expired,
                (c.outcome='{$callReserved}' AND c.usage->'dispatch_started_at'='null'::jsonb) IS TRUE AS unsent
            FROM discovery.calls c JOIN discovery.jobs j ON j.id=c.job_id
            WHERE c.outcome IN ('{$callReserved}','{$callSubmitted}','{$callUnknown}') FOR UPDATE OF j,c
            SQL);
    }

    public function reserve(string $job, string $key, string $payload, string $target, int $bytes, CallBudget $budget): void
    {
        $callReserved = CallOutcome::Reserved->value;
        DB::insert(<<<SQL
            INSERT INTO discovery.calls(job_id,fragment_key,attempt,request_key,payload_hash,target,outcome,usage,created_at)
            VALUES (?,'f1',1,?,?,?,'{$callReserved}',jsonb_build_object('reserved_bytes',?::int,
                'dispatch_started_at',NULL,'resolve_by',clock_timestamp()+make_interval(secs => ?)),clock_timestamp())
            SQL, [$job, $key, hash('sha256', $payload), $target, $bytes, $budget->resolution]);
    }

    /** The caller holds policy. Legacy reservations without a marker are ambiguous. */
    public function releaseUndispatched(): void
    {
        $row = SqlRow::one("SELECT j.run_id FROM discovery.calls c JOIN discovery.jobs j ON j.id=c.job_id
            WHERE c.outcome='".CallOutcome::Reserved->value."' AND c.usage->'dispatch_started_at'='null'::jsonb AND j.lease_until<=clock_timestamp()");
        if ($row !== null) {
            $run = $row->string('run_id');
            $this->lockRun($run);
            $pending = $this->pending();
            if ($pending && $pending->string('run_id') === $run && $pending->bool('unsent') && ! $pending->bool('busy')) {
                $this->close($run, $pending->string('id'), $pending->string('request_key'), CallResolution::Released);
            }
        }
    }

    public function dispatch(string $run, Work $work): void
    {
        DB::transaction(function () use ($run, $work): void {
            $this->lockRun($run);
            $callReserved = CallOutcome::Reserved->value;
            $jobAwaitingReceipt = JobState::AwaitingReceipt->value;
            if (DB::update(<<<SQL
                UPDATE discovery.calls c SET usage=usage || jsonb_build_object('dispatch_started_at',clock_timestamp()),
                    updated_at=clock_timestamp()
                FROM discovery.jobs j WHERE j.id=c.job_id AND j.run_id=? AND j.lease_token=? AND j.lease_until>clock_timestamp()
                    AND j.state='{$jobAwaitingReceipt}' AND c.request_key=? AND c.outcome='{$callReserved}'
                    AND c.usage->'dispatch_started_at'='null'::jsonb
                SQL, [$run, $work->lease, $work->key]) !== 1) {
                throw new DomainException('stale_lease');
            }
        });
    }

    /** Serialize receipt writes with takeover, even when the previous lease just expired. */
    public function record(string $run, Work $work, Receipt|MissingReceipt $result): CallResolution
    {
        return DB::transaction(function () use ($run, $work, $result): CallResolution {
            $this->lockRun($run);
            $callUnknown = CallOutcome::Unknown->value;
            $callSubmitted = CallOutcome::Submitted->value;
            $callReserved = CallOutcome::Reserved->value;
            $row = SqlRow::one(<<<SQL
                SELECT c.raw_hash, c.usage->>'resolve_by' IS NOT NULL AS contracted,
                    clock_timestamp() >= coalesce((c.usage->>'resolve_by')::timestamptz, c.created_at+interval '24 hours') AS expired
                FROM discovery.jobs j JOIN discovery.calls c ON c.job_id=j.id
                WHERE j.run_id=? AND j.id=? AND j.lease_token=? AND c.request_key=?
                    AND c.outcome IN ('{$callReserved}','{$callSubmitted}','{$callUnknown}') FOR UPDATE OF j,c
                SQL, [$run, $work->job, $work->lease, $work->key]) ?? throw new DomainException('stale_lease');

            $resolution = CallResolution::decide($result, $row->bool('expired'), $row->bool('contracted'), $row->nullableString('raw_hash'));
            if ($resolution === CallResolution::Unknown) {
                DB::update("UPDATE discovery.calls SET outcome='".CallOutcome::Unknown->value."',updated_at=clock_timestamp() WHERE request_key=?", [$work->key]);
                DB::update("UPDATE discovery.jobs SET reason=?,
                    lease_until=CASE WHEN state='reconciling' THEN clock_timestamp() ELSE lease_until END WHERE id=?", [$row->bool('expired') ? JobState::ManualReview->value : JobState::Unknown->value, $work->job]);
            } elseif ($result instanceof Receipt && $resolution !== CallResolution::Conflict) {
                DB::update("UPDATE discovery.calls SET receipt_ref=coalesce(receipt_ref,?),raw_hash=?,
                    usage=CASE WHEN raw_hash IS NULL THEN usage || ?::jsonb ELSE usage END,
                    outcome='".CallOutcome::Submitted->value."',updated_at=clock_timestamp() WHERE request_key=?",
                    [$result->reference ?? 'fixture/'.$work->key, hash('sha256', $result->body),
                        Text::json(['prompt_tokens' => $result->promptTokens, 'completion_tokens' => $result->completionTokens]), $work->key]);
            }
            if (! in_array($resolution, [CallResolution::Unknown, CallResolution::Submitted], true)) {
                $this->close($run, $work->job, $work->key, $resolution);
            }

            return $resolution;
        });
    }

    private function lockRun(string $run): void
    {
        DB::table('discovery.policy')->where('id', 1)->lockForUpdate()->firstOrFail();
        DB::table('discovery.runs')->where('id', $run)->lockForUpdate()->firstOrFail();
    }

    public function abandon(string $run, string $key, int $actor, string $reason, bool $confirmedNotFound = false): void
    {
        DB::transaction(function () use ($run, $key, $actor, $reason, $confirmedNotFound): void {
            $this->lockRun($run);
            $pending = $this->pending();
            if (! $pending || $pending->string('run_id') !== $run || $pending->string('request_key') !== $key || $pending->bool('busy')) {
                throw new DomainException('stale_resolution');
            }
            $resolution = $pending->bool('unsent') ? CallResolution::Released : CallResolution::Abandoned;
            if ($confirmedNotFound && $resolution !== CallResolution::Released) {
                $resolution = CallResolution::decide(MissingReceipt::NotFound, $pending->bool('expired'),
                    $pending->bool('contracted'), $pending->nullableString('raw_hash'));
                if ($resolution !== CallResolution::Lost) {
                    throw new DomainException('loss_not_established');
                }
            }
            $this->close($run, $pending->string('id'), $key, $resolution, $actor, $reason);
        });
    }

    /** Keep the existing CHECK and unique active index. The terminal reason is retained with the evidence. */
    private function close(string $run, string $job, string $key, CallResolution $resolution, ?int $actor = null, ?string $reason = null): void
    {
        $released = $resolution === CallResolution::Released;
        DB::update("UPDATE discovery.calls SET outcome=?,updated_at=clock_timestamp(),
            usage=usage || jsonb_build_object('resolution',?::text,'resolved_at',clock_timestamp(),'actor_id',?::bigint,'reason',?::text)
            WHERE request_key=?", [$released ? CallOutcome::Refused->value : CallOutcome::Failed->value, $resolution->value, $actor, $reason, $key]);
        $jobFailed = JobState::Failed->value;
        DB::update("UPDATE discovery.jobs SET state='{$jobFailed}',reason=?,lease_token=NULL,lease_until=NULL,updated_at=clock_timestamp()
            WHERE id=?", [$resolution->value, $job]);
        if ($released) {
            DB::update("UPDATE discovery.runs r SET progress=progress || jsonb_build_object('calls',(progress->>'calls')::int-1,
                'bytes',(progress->>'bytes')::int-(c.usage->>'reserved_bytes')::int)
                FROM discovery.calls c WHERE r.id=? AND c.request_key=?", [$run, $key]);
        }
        $runFailed = RunStatus::Failed->value;
        DB::update("UPDATE discovery.runs SET status='{$runFailed}',stop_reason=?,finished_at=clock_timestamp(),updated_at=clock_timestamp()
            WHERE id=?", [$resolution->value, $run]);
    }
}
