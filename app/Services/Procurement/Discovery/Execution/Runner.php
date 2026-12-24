<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use App\Enums\Procurement\Discovery\CallOutcome;
use App\Enums\Procurement\Discovery\JobState;
use App\Enums\Procurement\Discovery\RunStatus;
use App\Services\Procurement\Discovery\AgentHub\AgentHubTransport;
use App\Services\Procurement\Discovery\AgentHub\DiscoveryTask;
use App\Services\Procurement\Discovery\AgentHub\StoredReceiptCapture;
use App\Services\Procurement\Discovery\Operator\Access;
use App\Services\Procurement\Discovery\Operator\ManualQueue;
use App\Services\Procurement\Discovery\Repositories\CallRepository;
use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Sampling\NoveltySampler;
use App\Services\Procurement\Discovery\Sampling\Profile;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\DiscoveryValidator;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * @phpstan-import-type Pick from NoveltySampler
 *
 * @phpstan-type Report array{run:string,requested:?int,stop_reason:?string,progress:Progress}
 * @phpstan-type Progress array{cursor:int,calls:int,bytes:int,types:list<string>,documents:list<string>,skipped:array<string,int>}
 */
final readonly class Runner
{
    public const int RESERVE_BYTES = 262144;

    private Transport $transport;

    public const array LIMITS = ['calls' => 40, 'seconds' => 1800, 'bytes' => 5242880, 'response' => 65536, 'input' => 65536];

    public function __construct(
        private Admission $admission, private Catalog $catalog,
        private DiscoveryValidator $validator, private Acceptance $acceptance, ?Transport $transport = null,
        private CallRepository $calls = new CallRepository, private ?Capture $capture = null,
    ) {
        $this->transport = $transport ?? (app()->runningUnitTests() ? new FixtureTransport : new AgentHubTransport);
    }

    public function contract(): string
    {
        return Text::hash([Profile::VERSION, $this->transport->target(), DiscoveryTask::PROMPT, self::LIMITS,
            hash_file('sha256', dirname(__DIR__).'/Validation/document-discovery.v1.schema.json')]);
    }

    /** @param Pick $pick */
    private function check(array $pick, ?Builder $visible): ?string
    {
        return $visible ? ManualQueue::check($pick, $visible) : $this->catalog->check($pick);
    }

    /** @return ($dryRun is true ? array{dry_run:true,limits:array<string,int>,candidates:list<array{version:int,reason:string,rank:int}>,skipped:array<string,int>} : Report) */
    public function start(RunRequest $request, bool $dryRun): array
    {
        $actor = $this->admission->actor();
        $recipe = $dryRun ? '' : Text::hash([$request, $this->contract()]);
        $row = $dryRun ? null : SqlRow::one('SELECT id,recipe_hash FROM discovery.runs WHERE command_id=? AND actor_id=?', [$request->commandId, $actor]);
        if (! $row) {
            $selection = $this->catalog->sample($request->year, $request->seed, $request->limit, $request->goal === 'documents');
            $limits = self::LIMITS + ['representatives' => $request->limit];
            if ($dryRun) {
                return ['dry_run' => true, 'limits' => $limits, 'candidates' => array_map(static fn (array $p) => [
                    'version' => $p['version'], 'reason' => $p['reason'], 'rank' => $p['rank'],
                ], $selection['picks']), 'skipped' => $selection['skipped']];
            }
            DB::table('discovery.runs')->insertOrIgnore([
                'command_id' => $request->commandId, 'mode' => $request->mode, 'goal' => $request->goal, 'target_count' => $request->count,
                'year' => $request->year, 'seed' => $request->seed, 'selection' => Text::json($selection + ['contract' => $this->contract()]), 'limits' => Text::json($limits),
                'progress' => Text::json(['cursor' => 0, 'calls' => 0, 'bytes' => 0, 'types' => [], 'documents' => [], 'skipped' => $selection['skipped']]),
                'recipe_hash' => $recipe, 'actor_id' => $actor, 'status' => RunStatus::Planned->value,
            ]);
            $row = SqlRow::one('SELECT id,recipe_hash FROM discovery.runs WHERE command_id=? AND actor_id=?', [$request->commandId, $actor]);
        }
        if (! $row || $row->string('recipe_hash') !== $recipe) {
            throw new DomainException('command_conflict');
        }

        return $this->resume($row->string('id'));
    }

    /** @return Report */
    public function resume(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new DomainException('invalid_run');
        }
        $this->admission->check();
        $manual = DB::table('discovery.runs')->where('id', $id)->value('mode') === 'manual';
        while (true) {
            $this->admission->check();
            $actor = $manual ? Access::actor('submit') : $this->admission->actor();
            $run = $this->run($id, $actor);
            $progress = $this->progress($run);
            if (in_array($run->string('status'), [RunStatus::Completed->value, RunStatus::Failed->value, RunStatus::Cancelled->value], true)) {
                return ['run' => $id, 'requested' => $run->nullableInt('target_count'), 'stop_reason' => $run->nullableString('stop_reason'), 'progress' => $progress];
            }
            if ($run->nullableString('contract') !== $this->contract()) {
                throw new DomainException('recipe_changed');
            }
            $picks = $this->picks($run);
            $pick = $picks[$progress['cursor']] ?? null;
            $goal = $run->nullableString('goal');
            $stop = match (true) {
                $goal !== null && count($goal === 'types' ? $progress['types'] : $progress['documents']) >= $run->int('target_count') => 'goal_reached',
                $pick === null => $progress['cursor'] >= $run->int('max_picks') ? 'limit_reached' : 'pool_exhausted',
                default => null,
            };
            if ($stop !== null) {
                $runPaused = RunStatus::Paused->value;
                $runRunning = RunStatus::Running->value;
                $runPlanned = RunStatus::Planned->value;
                $runCompleted = RunStatus::Completed->value;
                DB::update("UPDATE discovery.runs SET status='{$runCompleted}',stop_reason=?,finished_at=clock_timestamp(),updated_at=clock_timestamp()
                    WHERE id=? AND status IN ('{$runPlanned}','{$runRunning}','{$runPaused}') AND (progress->>'cursor')::int=?", [$stop, $id, $progress['cursor']]);

                continue;
            }
            if ($run->string('status') === RunStatus::Paused->value) {
                throw new DomainException('run_paused');
            }
            $visible = $manual ? ManualQueue::visibility($pick) : null;
            $fragment = $this->check($pick, $visible) === null
                ? $this->catalog->fragment($pick['version'], $pick['representation']) : null;
            $work = DB::transaction(fn () => $this->reserve($id, $actor, $progress, $pick, $fragment, $visible));
            if (! $work) {
                continue;
            }
            $this->admission->check();
            if (! $work->capture) {
                $this->calls->dispatch($id, $work);
            }
            try {
                $receipt = $work->capture
                    ? $this->capture()->fetch($work)
                    : $this->transport->receipt($work->key, $work->text, $work->policy);
                if ($receipt instanceof Receipt && ! hash_equals($work->key, $receipt->requestKey)) {
                    throw new DomainException('unmatched_receipt');
                }
            } catch (Throwable $error) {
                $this->calls->record($id, $work, MissingReceipt::Unavailable);
                throw $error;
            }
            $resolution = $this->calls->record($id, $work, $receipt);
            if ($resolution === CallResolution::Unknown) {
                throw new DomainException('unknown');
            }
            if ($receipt instanceof MissingReceipt || $resolution !== CallResolution::Submitted) {
                continue;
            }
            $visible = $manual ? ManualQueue::visibility($pick) : null;
            if (! $manual && $this->admission->actor() !== $actor) {
                throw new DomainException('actor_changed');
            }
            DB::transaction(fn () => $this->finish($id, $actor, $work, $pick, $receipt, $visible));
        }
    }

    private function capture(): Capture
    {
        return $this->capture ?? ($this->transport instanceof Capture ? $this->transport : app(StoredReceiptCapture::class));
    }

    private function run(string $id, int $actor, bool $lock = false): SqlRow
    {
        return SqlRow::one("SELECT *, selection->>'contract' AS contract,selection->>'representation_hash' AS representation_hash,(limits->>'representatives')::int AS max_picks,
            clock_timestamp()>=created_at+interval '30 minutes' AS expired
            FROM discovery.runs WHERE id=? AND actor_id=?".($lock ? ' FOR UPDATE' : ''), [$id, $actor]) ?? throw new DomainException('unknown_run');
    }

    /** @return Progress */
    private function progress(SqlRow $run): array
    {
        /** @var Progress $progress */
        $progress = json_decode($run->string('progress'), true, flags: JSON_THROW_ON_ERROR);

        return $progress;
    }

    /** @return list<Pick> */
    private function picks(SqlRow $run): array
    {
        /** @var array{picks:list<array{version:int,document:int,procurements:list<int>,hash:string,bytes:int,representation:?int,complete:bool,family:string,profile:array{signature:string,structure:string,tokens:list<string>,demand:bool,weak:bool},reason:string,rank:int}>} $selection */
        $selection = json_decode($run->string('selection'), true, flags: JSON_THROW_ON_ERROR);
        $picks = [];
        foreach ($selection['picks'] as $pick) {
            $pick['profile'] = new Profile(...$pick['profile']);
            $picks[] = $pick;
        }

        return $picks;
    }

    private function lockPolicy(): int
    {
        $this->admission->check();

        return SqlRow::one('SELECT revision FROM discovery.policy WHERE id=1 FOR UPDATE')?->int('revision') ?? throw new DomainException('missing_policy');
    }

    /**
     * @param  Progress  $expected
     * @param  Pick  $pick
     * @param  array{text:string,filename:string,hash:string,complete:bool}|null  $fragment
     */
    private function reserve(string $id, int $actor, array $expected, array $pick, ?array $fragment, ?Builder $visible): ?Work
    {
        $revision = $this->lockPolicy();
        $this->calls->releaseUndispatched();
        $run = $this->run($id, $actor, true);
        $progress = $this->progress($run);
        if ($expected['cursor'] !== $progress['cursor'] || ! in_array($run->string('status'), [RunStatus::Planned->value, RunStatus::Running->value], true)) {
            return null;
        }
        $pending = $this->calls->pending();
        if ($pending && ($pending->string('run_id') !== $id || $pending->int('document_version_id') !== $pick['version'] || $pending->bool('busy'))) {
            throw new DomainException('busy');
        }
        $reason = $this->check($pick, $visible) ?? ($fragment === null ? 'source_unavailable' : null);
        if ($fragment && $pick['reason'] === 'manual' && $run->nullableString('representation_hash') !== $fragment['hash']) {
            $reason = 'input_changed';
        }
        if ($reason !== null || ! $fragment) {
            if ($pending && $reason === 'source_unavailable') {
                // A failed storage read tells us nothing about an in-flight provider call.
                throw new DomainException('source_unavailable');
            }
            if ($pending) {
                $this->invalidate($pending->string('id'), $pending->string('request_key'), $reason ?? 'source_unavailable');
            }
            $this->advance($id, $progress, $reason);

            return null;
        }
        $text = Text::mask($fragment['text']);
        try {
            $policy = Taxonomy::load($id)->prompt($fragment['filename'], $text);
        } catch (DomainException $error) {
            if ($error->getMessage() !== 'policy_too_large' || $pending) {
                throw $error;
            }
            $this->advance($id, $progress, 'policy_too_large');

            return null;
        }
        $complete = $pick['complete'] && $fragment['complete'];
        $snapshot = ['contract' => $this->contract(), 'version' => $pick['version'], 'hash' => $pick['hash'], 'bytes' => $pick['bytes'], 'representation' => $pick['representation'],
            'representation_hash' => $fragment['hash'], 'fragment_hash' => hash('sha256', $text), 'policy' => Text::hash($policy),
            'revision' => $revision, 'recipe' => $run->string('recipe_hash'), 'procurements' => $pick['procurements']];
        $input = Text::hash($snapshot);
        $lease = (string) Str::uuid();
        $budget = CallBudget::configured(! $pending && $this->transport instanceof AgentHubTransport && ! app()->runningUnitTests());
        $payload = Text::payload($text, $policy);
        if ($pending) {
            $job = $pending->string('id');
            $key = $pending->string('request_key');
            if ($pending->string('input_hash') !== $input || $pending->string('payload_hash') !== hash('sha256', $payload)) {
                $this->invalidate($job, $key, 'input_changed');
                $this->advance($id, $progress, 'input_changed');

                return null;
            }
        } else {
            $cost = strlen($payload) + strlen(DiscoveryTask::PROMPT);
            if ($run->bool('expired') || $progress['calls'] >= self::LIMITS['calls'] || $cost > self::LIMITS['input'] ||
                self::LIMITS['bytes'] < $progress['bytes'] + $cost + self::RESERVE_BYTES) {
                DB::update("UPDATE discovery.jobs SET state='".JobState::Skipped->value."',reason='budget_exhausted' WHERE run_id=? AND state='".JobState::Queued->value."'", [$id]);
                DB::update("UPDATE discovery.runs SET status='".RunStatus::Completed->value."',stop_reason='budget_exhausted',finished_at=clock_timestamp() WHERE id=?", [$id]);

                return null;
            }
            $this->admission->storage($cost + self::RESERVE_BYTES);
            $cluster = SqlRow::one('INSERT INTO discovery.clusters(algorithm_version,signature,family,features)
                VALUES (?,?,?,?) ON CONFLICT(algorithm_version,signature) DO UPDATE SET last_seen_at=clock_timestamp() RETURNING id',
                [Profile::VERSION, $pick['profile']->signature, $pick['family'], Text::json($pick['profile'])])?->string('id');
            if ($pick['reason'] === 'manual') {
                $queued = SqlRow::one("UPDATE discovery.jobs SET cluster_id=?,checkpoint=?,input_hash=?,policy_revision=?
                    WHERE run_id=? AND state='".JobState::Queued->value."' RETURNING id", [$cluster, Text::json($snapshot), $input, $revision, $id]);
                $job = $queued?->string('id') ?? throw new DomainException('busy');
            } else {
                $job = (string) Str::uuid();
                $inserted = DB::table('discovery.jobs')->insertOrIgnore([
                    'id' => $job, 'run_id' => $id, 'document_version_id' => $pick['version'], 'content_hash' => $pick['hash'], 'size_bytes' => $pick['bytes'],
                    'cluster_id' => $cluster, 'rank' => $pick['rank'], 'selection_reason' => $pick['reason'], 'scope' => Text::json(['document' => $pick['document'], 'procurements' => $pick['procurements']]),
                    'state' => JobState::Queued->value, 'checkpoint' => Text::json($snapshot), 'input_hash' => $input, 'policy_revision' => $revision,
                ]);
                if (! $inserted) {
                    $this->advance($id, $progress, 'busy');

                    return null;
                }
            }
            $key = Text::hash([$job, 'f1', $input, 1]);
            $this->calls->reserve($job, $key, $payload, $this->transport->target(), $cost + self::RESERVE_BYTES, $budget);
            $progress['calls']++;
            $progress['bytes'] += $cost + self::RESERVE_BYTES;
            $this->save($id, $progress);
        }
        DB::update('UPDATE discovery.jobs SET state=?,lease_token=?,lease_until=clock_timestamp()+make_interval(secs => ?) WHERE id=?',
            [$pending ? JobState::Reconciling->value : JobState::AwaitingReceipt->value, $lease, $budget->lease, $job]);

        return new Work($job, $lease, $key, $input, $text, $policy, $complete, $pending !== null);
    }

    /** @param Pick $pick */
    private function finish(string $id, int $actor, Work $work, array $pick, Receipt $receipt, ?Builder $visible): void
    {
        $json = $receipt->body;
        $revision = $this->lockPolicy();
        $progress = $this->progress($this->run($id, $actor, true));
        $callSubmitted = CallOutcome::Submitted->value;
        $jobReconciling = JobState::Reconciling->value;
        $jobAwaitingReceipt = JobState::AwaitingReceipt->value;
        $row = SqlRow::one("SELECT j.checkpoint,j.policy_revision FROM discovery.jobs j JOIN discovery.calls c ON c.job_id=j.id
            WHERE j.id=? AND j.run_id=? AND j.lease_token=? AND j.input_hash=? AND j.state IN ('{$jobAwaitingReceipt}','{$jobReconciling}')
            AND c.outcome='{$callSubmitted}' AND c.request_key=? AND c.raw_hash=? FOR UPDATE OF j,c",
            [$work->job, $id, $work->lease, $work->inputHash, $work->key, hash('sha256', $json)]) ?? throw new DomainException('stale_lease');
        try {
            if ($revision !== $row->int('policy_revision') || $this->check($pick, $visible) !== null) {
                throw new DomainException('input_changed');
            }
            $result = $this->validator->validate($json, ['f1' => $work->text], $work->policy, Taxonomy::load($id));
        } catch (DomainException|JsonException $error) {
            $reason = $error instanceof JsonException ? 'invalid_json' : $error->getMessage();
            $this->invalidate($work->job, $work->key, $reason);
            $this->advance($id, $progress, $reason);

            return;
        }
        /** @var array<string,mixed> $snapshot */
        $snapshot = json_decode($row->string('checkpoint'), true, flags: JSON_THROW_ON_ERROR);
        $new = $this->acceptance->store($work->job, $pick['version'], $work->inputHash, $snapshot, $work->complete, $result);
        $progress['types'] = [...$progress['types'], ...$new];
        if ($work->complete && $result->outcome === Outcome::Found && $pick['reason'] !== 'control') {
            $progress['documents'][] = $pick['hash'];
        }
        $insufficient = $result->outcome === Outcome::Insufficient;
        if (DB::update("UPDATE discovery.calls SET outcome='".CallOutcome::Accepted->value."',masked_response=?,updated_at=clock_timestamp()
            WHERE request_key=? AND clock_timestamp()<coalesce((usage->>'resolve_by')::timestamptz,created_at+interval '24 hours')",
            [Text::json($result->clean), $work->key]) !== 1) {
            throw new DomainException('resolution_expired');
        }
        DB::update('UPDATE discovery.jobs SET state=?,reason=?,lease_token=NULL,lease_until=NULL,updated_at=clock_timestamp() WHERE id=?',
            [$insufficient ? JobState::Skipped->value : ($work->complete ? JobState::Succeeded->value : JobState::Partial->value), $result->outcome->value, $work->job]);
        $this->advance($id, $progress, $insufficient ? Outcome::Insufficient->value : null);
    }

    private function invalidate(string $job, string $key, string $reason): void
    {
        DB::update("UPDATE discovery.calls SET outcome='".CallOutcome::Invalid->value."' WHERE request_key=?", [$key]);
        DB::update("UPDATE discovery.jobs SET state='".JobState::Failed->value."',reason=?,lease_token=NULL,lease_until=NULL WHERE id=?", [$reason, $job]);
    }

    /** @param Progress $progress */
    private function advance(string $id, array $progress, ?string $reason): void
    {
        if ($reason !== null) {
            DB::update("UPDATE discovery.jobs SET state='".JobState::Skipped->value."',reason=? WHERE run_id=? AND state='".JobState::Queued->value."'", [$reason, $id]);
            $progress['skipped'][$reason] = ($progress['skipped'][$reason] ?? 0) + 1;
        }
        $progress['cursor']++;
        $this->save($id, $progress);
    }

    /** @param Progress $progress */
    private function save(string $id, array $progress): void
    {
        DB::update("UPDATE discovery.runs SET status='".RunStatus::Running->value."',progress=?,updated_at=clock_timestamp() WHERE id=?", [Text::json($progress), $id]);
    }
}
