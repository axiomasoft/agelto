<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Operator;

use App\Enums\Procurement\Discovery\CallOutcome;
use App\Enums\Procurement\Discovery\JobState;
use App\Enums\Procurement\Discovery\RunStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\User;
use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Execution\Runner;
use App\Services\Procurement\Discovery\Sampling\Candidate;
use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Sampling\NoveltySampler;
use App\Services\Procurement\Discovery\Sampling\Profile;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @phpstan-import-type Pick from NoveltySampler */
final readonly class ManualQueue
{
    public function __construct(private Admission $admission, private Catalog $catalog, private Runner $runner) {}

    public function enqueue(string $command, int $version, string $hash, string $reason): string
    {
        $actor = Access::actor('submit');
        $this->admission->check();
        $reason = Text::mask(Text::spaces($reason));
        if (! Str::isUuid($command) || $reason === '' || mb_strlen($reason) > 500) {
            throw new DomainException('invalid_submission');
        }
        $source = Access::versions()->where('v.id', $version)->first();
        abort_if(! $source, 403);
        $row = SqlRow::from($source);
        if (! hash_equals($row->string('hash'), $hash)) {
            throw new DomainException('version_changed');
        }
        $kindTextGrid = RepresentationKind::TextGrid->value;
        $kindText = RepresentationKind::Text->value;
        $representation = SqlRow::one(<<<SQL
            SELECT r.id, (r.range_key='complete' AND r.coverage_manifest->'complete'='true'::jsonb
                AND r.coverage_manifest->'missing'='[]'::jsonb) IS TRUE AS complete
            FROM prc_document_representations r JOIN prc_document_blobs b ON b.id=r.blob_id
            WHERE r.document_version_id=? AND r.kind IN ('{$kindText}','{$kindTextGrid}') AND b.deletion_marked_at IS NULL
            AND b.disk=r.disk AND b.object_key=r.storage_path AND b.size_bytes=r.size_bytes AND b.content_hash=r.content_hash
            ORDER BY complete DESC,r.id DESC LIMIT 1
            SQL, [$version]) ?? throw new DomainException('source_unavailable');
        /** @var list<int> $purchases */
        $purchases = json_decode($row->string('purchases'), true, flags: JSON_THROW_ON_ERROR);
        $candidate = new Candidate($version, $row->int('document_id'), $purchases, $row->int('platform_id'), $hash, $row->int('size_bytes'),
            $row->string('filename'), $row->string('extension'), $row->string('mime'), $representation->int('id'), $representation->bool('complete'), 'none');
        $fragment = $this->catalog->fragment($version, $candidate->representation) ?? throw new DomainException('source_unavailable');
        $pick = ['version' => $version, 'document' => $candidate->document, 'procurements' => $purchases, 'hash' => $hash, 'bytes' => $candidate->bytes,
            'representation' => $candidate->representation, 'complete' => $candidate->complete, 'family' => $candidate->family(),
            'profile' => Profile::build($candidate, $fragment['text']), 'reason' => 'manual', 'rank' => 1];
        $contract = $this->runner->contract();
        $recipe = Text::hash([$command, $actor, $version, $hash, $reason, $contract]);

        $visible = self::visibility($pick);

        return DB::transaction(function () use ($command, $actor, $pick, $reason, $contract, $recipe, $fragment, $visible): string {
            $this->admission->check();
            $policy = SqlRow::one('SELECT revision FROM discovery.policy WHERE id=1 FOR UPDATE') ?? throw new DomainException('missing_policy');
            $old = SqlRow::one('SELECT id,recipe_hash FROM discovery.runs WHERE command_id=?', [$command]);
            if ($old) {
                return $old->string('recipe_hash') === $recipe ? $old->string('id') : throw new DomainException('command_conflict');
            }
            if ($failure = self::check($pick, $visible)) {
                throw new DomainException($failure);
            }
            $existing = SqlRow::one("SELECT j.run_id FROM discovery.jobs j JOIN discovery.analyses a ON a.job_id=j.id
                WHERE j.document_version_id=? AND j.content_hash=? AND a.superseded_at IS NULL AND a.review_state<>'disputed'
                AND a.coverage->'complete'='true'::jsonb AND a.clean_result->>'outcome'='".Outcome::Found->value."'
                AND a.source_snapshot->>'contract'=? AND a.source_snapshot->>'representation_hash'=? AND j.policy_revision=?
                AND a.source_snapshot->'procurements'=?::jsonb", [$pick['version'], $pick['hash'], $contract, $fragment['hash'], $policy->int('revision'), Text::json($pick['procurements'])]);
            if ($existing) {
                return $existing->string('run_id');
            }
            $this->admission->storage(Runner::RESERVE_BYTES);
            $run = (string) Str::uuid();
            DB::table('discovery.runs')->insert([
                'id' => $run, 'command_id' => $command, 'mode' => 'manual', 'actor_id' => $actor, 'recipe_hash' => $recipe, 'status' => RunStatus::Planned->value,
                'selection' => Text::json(['picks' => [$pick], 'reason' => $reason, 'contract' => $contract, 'representation_hash' => $fragment['hash']]),
                'limits' => Text::json(['representatives' => 1, 'calls' => 1] + Runner::LIMITS),
                'progress' => Text::json(['cursor' => 0, 'calls' => 0, 'bytes' => 0, 'types' => [], 'documents' => [], 'skipped' => []]),
            ]);
            $inserted = DB::table('discovery.jobs')->insertOrIgnore([
                'run_id' => $run, 'document_version_id' => $pick['version'], 'content_hash' => $pick['hash'], 'size_bytes' => $pick['bytes'],
                'scope' => Text::json(['document' => $pick['document'], 'procurements' => $pick['procurements']]), 'selection_reason' => 'manual',
                'state' => JobState::Queued->value, 'rank' => 1, 'checkpoint' => '{}', 'policy_revision' => $policy->int('revision'),
            ]);
            if (! $inserted) {
                throw new DomainException('busy');
            }

            return $run;
        });
    }

    /** @param Pick $pick */
    public static function visibility(array $pick): Builder
    {
        Access::actor('submit');
        $source = Access::versions()->where('v.id', $pick['version'])->where('v.document_id', $pick['document'])
            ->where('v.size_bytes', $pick['bytes'])->whereRaw("v.content_hash=decode(?,'hex')", [$pick['hash']]);

        return DB::query()->fromSub($source, 'src')->whereRaw('src.purchases=?::jsonb', [Text::json($pick['procurements'])]);
    }

    /** @param Pick $pick */
    public static function check(array $pick, Builder $visible): ?string
    {
        if (! $visible->exists()) {
            return 'version_changed';
        }
        $blocked = DB::scalar("SELECT EXISTS(SELECT FROM discovery.analyses a JOIN discovery.blacklist b ON b.code=a.clean_result->>'excluded_code'
            WHERE b.kind='type' AND a.document_version_id=? AND a.superseded_at IS NULL AND a.review_state='verified'
            AND a.coverage->'complete'='true'::jsonb AND a.clean_result->>'outcome'='".Outcome::Excluded->value."')", [$pick['version']]);

        return $blocked ? 'excluded' : null;
    }

    /** @return list<array<string,mixed>> */
    public function drain(int $limit): array
    {
        $this->admission->check();
        if (! app()->runningInConsole() || $limit < 1 || $limit > 20) {
            throw new DomainException('invalid_drain');
        }
        $runRunning = RunStatus::Running->value;
        $runPlanned = RunStatus::Planned->value;
        $runs = SqlRow::all("SELECT id,actor_id FROM discovery.runs WHERE mode='manual' AND status IN ('{$runPlanned}','{$runRunning}')
            ORDER BY (status='{$runRunning}') DESC,created_at,id LIMIT ?", [$limit]);
        $reports = [];
        $previous = Auth::user();
        foreach ($runs as $run) {
            $id = $run->string('id');
            try {
                $user = User::query()->find($run->int('actor_id')) ?? throw new DomainException('discovery_unauthorized');
                Auth::setUser($user);
                $reports[] = $this->runner->resume($id);
            } catch (DomainException|HttpException $error) {
                $reason = $error instanceof HttpException ? 'discovery_unauthorized' : $error->getMessage();
                if (! in_array($reason, ['discovery_unauthorized', 'recipe_changed', 'version_changed', 'invalid_run'], true)
                    || ! $this->isolateQueued($id, $reason)) {
                    // In particular, never drain past a busy or unresolved global call.
                    throw $error;
                }
                $reports[] = ['run' => $id, 'stop_reason' => $reason];
            } finally {
                if ($previous) {
                    Auth::setUser($previous);
                } else {
                    Auth::forgetGuards();
                }
            }
        }

        return $reports;
    }

    private function isolateQueued(string $id, string $reason): bool
    {
        return DB::transaction(function () use ($id, $reason): bool {
            DB::table('discovery.policy')->where('id', 1)->lockForUpdate()->firstOrFail();
            DB::table('discovery.runs')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (DB::table('discovery.calls')->whereIn('outcome', [CallOutcome::Reserved->value, CallOutcome::Submitted->value, CallOutcome::Unknown->value])->exists()
                || DB::table('discovery.jobs')->where('run_id', $id)->where('state', JobState::Queued->value)
                    ->update(['state' => JobState::Failed->value, 'reason' => $reason]) !== 1) {
                return false;
            }
            DB::table('discovery.runs')->where('id', $id)->update([
                'status' => RunStatus::Failed->value, 'stop_reason' => $reason, 'finished_at' => DB::raw('clock_timestamp()'),
            ]);

            return true;
        });
    }
}
