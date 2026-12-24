<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\Evaluation\EvalCiStatus;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Document\DocumentRepresentation;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\LlmCallReadRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Чтение `prc_ai_eval_runs` — `estimate:eval:compare`.
 */
final readonly class EvalRunReadRepository
{
    public function find(int $id): ?EvalRun
    {
        return EvalRun::query()->find($id);
    }

    public function findCompletedByFingerprint(string $fingerprint): ?EvalRun
    {
        return EvalRun::query()
            ->where('provider', '!=', 'dry-run')
            ->whereNotIn('ci_status', [EvalCiStatus::DryRun->value, EvalCiStatus::InsufficientData->value, EvalCiStatus::Queued->value, EvalCiStatus::Running->value])
            ->whereNotNull('finished_at')
            ->whereNotNull('metrics')
            ->whereRaw("metrics->>'run_fingerprint' = ?", [$fingerprint])
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->whereHas('results')
            ->orderByDesc('id')
            ->first();
    }

    public function findInFlightByFingerprint(string $fingerprint, ?int $excludeRunId = null): ?EvalRun
    {
        $query = EvalRun::query()
            ->where('provider', '!=', 'dry-run')
            ->whereNull('finished_at')
            ->whereNotIn('ci_status', [EvalCiStatus::DryRun->value, EvalCiStatus::InsufficientData->value, EvalCiStatus::Queued->value])
            ->whereNotNull('metrics')
            ->whereRaw("metrics->>'run_fingerprint' = ?", [$fingerprint])
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->orderByDesc('id');

        if ($excludeRunId !== null) {
            $query->where('id', '!=', $excludeRunId);
        }

        return $query->first();
    }

    public function latestPassedBaseline(string $task, string $documentType, string $datasetVersion, int $excludeRunId): ?EvalRun
    {
        return EvalRun::query()
            ->where('id', '!=', $excludeRunId)
            ->where('task', $task)
            ->where('document_type', $documentType)
            ->where('dataset_version', $datasetVersion)
            ->where('provider', '!=', 'dry-run')
            ->where('model', '!=', 'dry-run')
            ->where('ci_status', EvalCiStatus::Pass->value)
            ->whereNotNull('finished_at')
            ->whereNotNull('metrics')
            ->whereRaw("COALESCE((metrics->>'is_dry_run')::boolean, false) = false")
            ->whereRaw("metrics->>'canonical_eval_run_id' IS NULL")
            ->whereRaw("COALESCE((metrics->>'is_canonical')::boolean, true) = true")
            ->whereHas('results')
            ->orderByDesc('id')
            ->first();
    }

    public function lockRun(int $runId): ?EvalRun
    {
        return EvalRun::query()->whereKey($runId)->lockForUpdate()->first();
    }

    public function lockFingerprint(string $fingerprint): void
    {
        DB::selectOne('SELECT pg_advisory_lock(hashtext(?))', ['eval_gate:'.$fingerprint]);
    }

    public function unlockFingerprint(string $fingerprint): void
    {
        DB::selectOne('SELECT pg_advisory_unlock(hashtext(?))', ['eval_gate:'.$fingerprint]);
    }

    /** @return EloquentCollection<int, EvalResult> */
    public function resultsByExample(EvalRun $run): EloquentCollection
    {
        return EvalResult::query()
            ->where('eval_run_id', $run->id)
            ->get()
            ->keyBy('dataset_example_id');
    }

    /** @return EloquentCollection<int, EvalResult> */
    public function orderedResults(EvalRun $resultsRun): EloquentCollection
    {
        return EvalResult::query()
            ->where('eval_run_id', $resultsRun->id)
            ->with('datasetExample.fixture')
            ->orderBy('id')
            ->get();
    }

    public function routingPolicy(int $routingPolicyId): ?LlmRoutingPolicy
    {
        return LlmRoutingPolicy::query()
            ->with(['model', 'pinnedAccount.provider', 'pinnedAccount.quotaSnapshots'])
            ->find($routingPolicyId);
    }

    public function candidatePrompt(int $promptId): Prompt
    {
        return Prompt::query()->findOrFail($promptId);
    }

    public function candidateDictionary(int $dictionaryId): ParsingDictionary
    {
        return ParsingDictionary::query()
            ->with(['entries' => static function ($query): void {
                $query->where('is_active', true)->orderBy('sort_order')->orderBy('canonical_key');
            }])
            ->findOrFail($dictionaryId);
    }

    /** @param array<int,int> $versionIds
     * @return EloquentCollection<int,DocumentRepresentation>
     */
    public function representations(array $versionIds): EloquentCollection
    {
        return DocumentRepresentation::query()->whereIn('document_version_id', $versionIds)->orderByDesc('id')->get();
    }

    /** @return EloquentCollection<int,EvalResult> */
    public function f1Results(EvalRun $run): EloquentCollection
    {
        return EvalResult::query()
            ->where('eval_run_id', $run->id)
            ->where('metric', 'f1')
            ->with('datasetExample.fixture')
            ->get();
    }

    public function usage(EvalRun $run, LlmCallReadRepository $llmCalls): ProviderRow
    {
        if ($run->started_at === null || $run->finished_at === null) {
            throw new \LogicException('Невозможно рассчитать расход EvalRun без начала и окончания прогона.');
        }

        $requests = DB::table('llm_provider_requests')
            ->where(column: 'consumer_correlation_id', operator: "eval-run:{$run->id}")
            ->select('logical_request_id');
        $query = $llmCalls->query()->toBase()
            ->whereIn(column: 'logical_request_id', values: $requests)
            ->where(column: 'called_at', operator: '>=', value: $run->started_at->format('Y-m-d H:i:s.uP'))
            ->where(column: 'called_at', operator: '<', value: $run->finished_at->format('Y-m-d H:i:s.uP'))
            ->where(column: 'currency', operator: 'USD')
            ->selectRaw('count(*) as calls, coalesce(sum(prompt_tokens), 0) as prompt_tokens,
                coalesce(sum(completion_tokens), 0) as completion_tokens, coalesce(sum(cost_micros), 0) as cost_micros');

        return ProviderRow::one(sql: $query->toSql(), bindings: $query->getBindings())
            ?? throw new \LogicException('Агрегат расхода EvalRun не вернул строку.');
    }

    public function refresh(EvalRun $run): EvalRun
    {
        return $run->refresh();
    }
}
