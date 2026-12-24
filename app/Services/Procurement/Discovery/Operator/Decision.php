<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Operator;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Discovery\Taxonomy\Novelty;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Support\Database\SqlRow;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class Decision
{
    public function __construct(
        public string $command, public string $analysis, public ?string $term, public int $revision,
        public string $action, public string $reason, public ?string $analyzer = null,
    ) {}

    public function apply(): void
    {
        $actor = Access::actor('decide');
        $reason = Text::mask(Text::spaces($this->reason));
        if (! Str::isUuid($this->command) || ! Str::isUuid($this->analysis) || ($this->term !== null && ! Str::isUuid($this->term)) ||
            $reason === '' || mb_strlen($reason) > 500) {
            throw new DomainException('invalid_decision');
        }

        // AzGuard compiles permissions outside domain transactions. Execute the scoped SQL under the lock.
        $visible = Access::analyses()->whereKey($this->analysis);
        DB::transaction(function () use ($actor, $reason, $visible): void {
            $policy = SqlRow::one('SELECT revision FROM discovery.policy WHERE id=1 FOR UPDATE') ?? throw new DomainException('missing_policy');
            abort_unless($visible->exists(), 403);
            $hash = Text::hash([$actor, $this]);
            $previous = SqlRow::one("SELECT new_state->>'command_hash' AS hash FROM discovery.decisions WHERE command_id=?", [$this->command]);
            if ($previous) {
                if ($previous->nullableString('hash') !== $hash) {
                    throw new DomainException('command_conflict');
                }

                return;
            }
            $analysis = SqlRow::one("SELECT review_revision,review_state,clean_result->>'outcome' AS outcome FROM discovery.analyses
                WHERE id=? AND superseded_at IS NULL FOR UPDATE", [$this->analysis]) ?? throw new DomainException('stale_analysis');
            if ($this->term === null) {
                if ($analysis->int('review_revision') !== $this->revision || $analysis->string('outcome') !== Outcome::Excluded->value
                    || ! in_array($this->action, ['verified', 'disputed'], true)) {
                    throw new DomainException('invalid_review');
                }
                $old = ['review_state' => $analysis->string('review_state')];
                $new = ['review_state' => $this->action];
                DB::update('UPDATE discovery.analyses SET review_state=?,review_revision=review_revision+1,updated_at=clock_timestamp() WHERE id=?', [$this->action, $this->analysis]);
            } else {
                $term = SqlRow::one("SELECT t.revision,t.status,d.new_state FROM discovery.terms t
                    JOIN discovery.mentions m ON m.term_id=t.id AND m.analysis_id=? AND m.novelty<>'".Novelty::ProbableAlias->value."'
                    LEFT JOIN discovery.decisions d ON d.term_id=t.id AND d.revision=t.revision
                    WHERE t.id=? AND t.kind='type' AND t.merged_into_id IS NULL FOR UPDATE OF t", [$this->analysis, $this->term]);
                if (! $term || $term->int('revision') !== $this->revision) {
                    throw new DomainException('stale_term');
                }
                /** @var array<string,mixed> $old */
                $old = json_decode($term->nullableString('new_state') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $old['status'] = $term->string('status');
                $new = $this->transition($old);
                DB::update('UPDATE discovery.terms SET status=?,revision=revision+1,updated_at=clock_timestamp() WHERE id=?', [$new['status'], $this->term]);
            }
            $next = $policy->int('revision') + 1;
            DB::update("UPDATE discovery.policy SET revision=?,updated_at=clock_timestamp(),
                blacklist_hash=(SELECT encode(sha256(convert_to(coalesce(jsonb_agg(b ORDER BY b.id,b.normalized_name),'[]')::text,'UTF8')),'hex')
                FROM discovery.blacklist b) WHERE id=1", [$next]);
            DB::table('discovery.decisions')->insert([
                'command_id' => $this->command, 'actor_id' => $actor, 'term_id' => $this->term, 'analysis_id' => $this->term === null ? $this->analysis : null,
                'revision' => $this->revision + 1, 'policy_revision' => $next, 'reason' => $reason, 'old_state' => Text::json($old),
                'new_state' => Text::json($new + ['action' => $this->action, 'evidence_analysis' => $this->analysis, 'command_hash' => $hash]),
            ]);
        });
    }

    /**
     * @param  array<string,mixed>  $old
     * @return array{status:string,confirmed:bool,analyzer?:string,matcher?:string}
     */
    public function transition(array $old): array
    {
        $confirmed = ($old['confirmed'] ?? false) === true;
        if ($old['status'] === 'ignored_forever') {
            throw new DomainException('terminal_term');
        }
        if ($this->action === 'ignored_forever') {
            return ['status' => 'ignored_forever', 'confirmed' => $confirmed];
        }
        if ($old['status'] === 'candidate' && $this->action === 'confirm' && ! $confirmed) {
            return ['status' => 'candidate', 'confirmed' => true];
        }
        if ($old['status'] !== 'candidate' || $this->action !== 'propose' || ! $confirmed || $this->analyzer === null) {
            throw new DomainException('invalid_transition');
        }
        $matcher = config('discovery.bindings.'.$this->analyzer);
        $type = AiDocumentType::tryFrom($this->analyzer);
        if (! is_string($matcher) || ! $type || ! app(DocumentAnalyzerRegistry::class)->for($type)) {
            throw new DomainException('analyzer_required');
        }

        return ['status' => 'approved_for_pipeline', 'confirmed' => true, 'analyzer' => $this->analyzer, 'matcher' => $matcher];
    }
}
