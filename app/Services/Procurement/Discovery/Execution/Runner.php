<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Sampling\NoveltySampler;
use App\Services\Procurement\Discovery\Sampling\Profile;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\DiscoveryValidator;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/**
 * @phpstan-import-type Pick from NoveltySampler
 *
 * @phpstan-type Report array{run:string,requested:?int,stop_reason:?string,progress:Progress}
 * @phpstan-type Progress array{cursor:int,calls:int,bytes:int,types:list<string>,documents:list<string>,skipped:array<string,int>}
 */
final readonly class Runner
{
    private const array LIMITS = ['calls' => 40, 'seconds' => 1800, 'bytes' => 5242880, 'response' => 65536, 'input' => 65536];

    public function __construct(
        private Admission $admission, private Catalog $catalog, private FixtureTransport $transport,
        private DiscoveryValidator $validator, private Acceptance $acceptance,
    ) {}

    /** @return ($dryRun is true ? array{dry_run:true,limits:array<string,int>,candidates:list<array{version:int,reason:string,rank:int}>,skipped:array<string,int>} : Report) */
    public function start(RunRequest $request, bool $dryRun): array
    {
        $actor = $this->admission->actor();
        $recipe = Text::hash([$request, Profile::VERSION, 'fixture/1', self::LIMITS, hash_file('sha256', dirname(__DIR__).'/Validation/document-discovery.v1.schema.json')]);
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
                'year' => $request->year, 'seed' => $request->seed, 'selection' => Text::json($selection), 'limits' => Text::json($limits),
                'progress' => Text::json(['cursor' => 0, 'calls' => 0, 'bytes' => 0, 'types' => [], 'documents' => [], 'skipped' => $selection['skipped']]),
                'recipe_hash' => $recipe, 'actor_id' => $actor, 'status' => 'planned',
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
        while (true) {
            $actor = $this->admission->actor();
            $run = $this->run($id, $actor);
            $progress = $this->progress($run);
            if (in_array($run->string('status'), ['completed', 'failed', 'cancelled'], true)) {
                return ['run' => $id, 'requested' => $run->nullableInt('target_count'), 'stop_reason' => $run->nullableString('stop_reason'), 'progress' => $progress];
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
                DB::update("UPDATE discovery.runs SET status='completed',stop_reason=?,finished_at=clock_timestamp(),updated_at=clock_timestamp()
                    WHERE id=? AND status IN ('planned','running','paused') AND (progress->>'cursor')::int=?", [$stop, $id, $progress['cursor']]);

                continue;
            }
            if ($run->string('status') === 'paused') {
                throw new DomainException('run_paused');
            }
            $fragment = $this->catalog->check($pick) === null
                ? $this->catalog->fragment($pick['version'], $pick['representation']) : null;
            $work = DB::transaction(fn () => $this->reserve($id, $actor, $progress, $pick, $fragment));
            if (! $work) {
                continue;
            }
            $receipt = $this->transport->receipt($work->key, $work->text, $work->policy);
            DB::transaction(fn () => $this->finish($id, $actor, $work, $pick, $receipt));
        }
    }

    private function run(string $id, int $actor, bool $lock = false): SqlRow
    {
        return SqlRow::one("SELECT *, (limits->>'representatives')::int AS max_picks,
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

    private function lockPolicy(int $actor): int
    {
        if ($actor !== $this->admission->actor()) {
            throw new DomainException('actor_changed');
        }

        return SqlRow::one('SELECT revision FROM discovery.policy WHERE id=1 FOR UPDATE')?->int('revision') ?? throw new DomainException('missing_policy');
    }

    /**
     * @param  Progress  $expected
     * @param  Pick  $pick
     * @param  array{text:string,filename:string,hash:string,complete:bool}|null  $fragment
     */
    private function reserve(string $id, int $actor, array $expected, array $pick, ?array $fragment): ?Work
    {
        $revision = $this->lockPolicy($actor);
        $run = $this->run($id, $actor, true);
        $progress = $this->progress($run);
        if ($expected['cursor'] !== $progress['cursor'] || ! in_array($run->string('status'), ['planned', 'running'], true)) {
            return null;
        }
        $pending = SqlRow::one("SELECT j.id,j.input_hash,j.run_id,j.document_version_id,c.request_key,j.lease_until>clock_timestamp() AS busy
            FROM discovery.calls c JOIN discovery.jobs j ON j.id=c.job_id WHERE c.outcome IN ('reserved','submitted','unknown') FOR UPDATE");
        if ($pending && ($pending->string('run_id') !== $id || $pending->int('document_version_id') !== $pick['version'] || $pending->bool('busy'))) {
            throw new DomainException('busy');
        }
        $reason = $this->catalog->check($pick) ?? ($fragment === null ? 'source_unavailable' : null);
        if ($reason !== null || ! $fragment) {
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
        $snapshot = ['version' => $pick['version'], 'hash' => $pick['hash'], 'bytes' => $pick['bytes'], 'representation' => $pick['representation'],
            'representation_hash' => $fragment['hash'], 'fragment_hash' => hash('sha256', $text), 'policy' => Text::hash($policy),
            'revision' => $revision, 'recipe' => $run->string('recipe_hash'), 'procurements' => $pick['procurements']];
        $input = Text::hash($snapshot);
        $lease = (string) Str::uuid();
        if ($pending) {
            $job = $pending->string('id');
            $key = $pending->string('request_key');
            if ($pending->string('input_hash') !== $input) {
                $this->invalidate($job, $key, 'input_changed');
                $this->advance($id, $progress, 'input_changed');

                return null;
            }
        } else {
            $cost = strlen(Text::json([$text, $policy]));
            if ($run->bool('expired') || $progress['calls'] >= self::LIMITS['calls'] || $cost > self::LIMITS['input'] ||
                self::LIMITS['bytes'] < $progress['bytes'] + $cost + 131072) {
                DB::update("UPDATE discovery.runs SET status='completed',stop_reason='budget_exhausted',finished_at=clock_timestamp() WHERE id=?", [$id]);

                return null;
            }
            $cluster = SqlRow::one('INSERT INTO discovery.clusters(algorithm_version,signature,family,features)
                VALUES (?,?,?,?) ON CONFLICT(algorithm_version,signature) DO UPDATE SET last_seen_at=clock_timestamp() RETURNING id',
                [Profile::VERSION, $pick['profile']->signature, $pick['family'], Text::json($pick['profile'])])?->string('id');
            $job = (string) Str::uuid();
            $key = Text::hash([$job, 'f1', $input, 1]);
            DB::table('discovery.jobs')->insert([
                'id' => $job, 'run_id' => $id, 'document_version_id' => $pick['version'], 'content_hash' => $pick['hash'], 'size_bytes' => $pick['bytes'],
                'cluster_id' => $cluster, 'rank' => $pick['rank'], 'selection_reason' => $pick['reason'], 'scope' => Text::json(['document' => $pick['document'], 'procurements' => $pick['procurements']]),
                'state' => 'queued', 'checkpoint' => Text::json($snapshot), 'input_hash' => $input, 'policy_revision' => $revision,
            ]);
            DB::table('discovery.calls')->insert(['job_id' => $job, 'fragment_key' => 'f1', 'attempt' => 1, 'request_key' => $key, 'payload_hash' => $input,
                'target' => 'fixture/1', 'outcome' => 'reserved', 'usage' => Text::json(['reserved_bytes' => $cost + 131072])]);
            $progress['calls']++;
            $progress['bytes'] += $cost + 131072;
            $this->save($id, $progress);
        }
        DB::update("UPDATE discovery.jobs SET state='awaiting_receipt',lease_token=?,lease_until=clock_timestamp()+interval '120 seconds' WHERE id=?", [$lease, $job]);

        return new Work($job, $lease, $key, $input, $text, $policy, $complete);
    }

    /** @param Pick $pick */
    private function finish(string $id, int $actor, Work $work, array $pick, Receipt $receipt): void
    {
        if (! hash_equals($work->key, $receipt->requestKey)) {
            throw new DomainException('unmatched_receipt');
        }
        $json = $receipt->body;
        $revision = $this->lockPolicy($actor);
        $progress = $this->progress($this->run($id, $actor, true));
        $row = SqlRow::one("SELECT checkpoint,policy_revision FROM discovery.jobs WHERE id=? AND run_id=? AND lease_token=?
            AND lease_until>clock_timestamp() AND input_hash=? AND state='awaiting_receipt' FOR UPDATE",
            [$work->job, $id, $work->lease, $work->inputHash]) ?? throw new DomainException('stale_lease');
        try {
            if ($revision !== $row->int('policy_revision') || $this->catalog->check($pick) !== null) {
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
        DB::update("UPDATE discovery.calls SET outcome='accepted',receipt_ref=?,raw_hash=?,masked_response=?,updated_at=clock_timestamp()
            WHERE request_key=?", ['fixture/'.$work->key, hash('sha256', $json), Text::json($result->clean), $work->key]);
        DB::update('UPDATE discovery.jobs SET state=?,reason=?,lease_token=NULL,lease_until=NULL,updated_at=clock_timestamp() WHERE id=?',
            [$insufficient ? 'skipped' : ($work->complete ? 'succeeded' : 'partial'), $result->outcome->value, $work->job]);
        $this->advance($id, $progress, $insufficient ? 'insufficient' : null);
    }

    private function invalidate(string $job, string $key, string $reason): void
    {
        DB::update("UPDATE discovery.calls SET outcome='invalid',receipt_ref=? WHERE request_key=?", ['fixture/'.$key, $key]);
        DB::update("UPDATE discovery.jobs SET state='failed',reason=?,lease_token=NULL,lease_until=NULL WHERE id=?", [$reason, $job]);
    }

    /** @param Progress $progress */
    private function advance(string $id, array $progress, ?string $reason): void
    {
        if ($reason !== null) {
            $progress['skipped'][$reason] = ($progress['skipped'][$reason] ?? 0) + 1;
        }
        $progress['cursor']++;
        $this->save($id, $progress);
    }

    /** @param Progress $progress */
    private function save(string $id, array $progress): void
    {
        DB::update("UPDATE discovery.runs SET status='running',progress=?,updated_at=clock_timestamp() WHERE id=?", [Text::json($progress), $id]);
    }
}
