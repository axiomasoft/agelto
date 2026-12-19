<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Models\Procurement\Ai\EvalRun;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class EvalRunAllocation
{
    public function __construct(
        private EvalRunReadRepository $evalRunReads,
        private EvalRunStoreRepository $evalRuns,
        private EvalVerdict $gate,
    ) {}

    /**
     * @return array{finalized: ?EvalRun, run: ?EvalRun, tracked_to_link: ?EvalRun}
     */
    public function resolveOrAllocateRun(
        string $fingerprint,
        string $task,
        string $documentType,
        string $datasetVersion,
        string $providerCode,
        string $modelKey,
        ComposedPrompt $composed,
        bool $force,
        ?int $runId,
    ): array {
        if ($runId !== null) {
            return DB::transaction(function () use (
                $fingerprint,
                $task,
                $documentType,
                $datasetVersion,
                $providerCode,
                $modelKey,
                $composed,
                $force,
                $runId,
            ): array {
                $tracked = $this->evalRunReads->lockRun($runId)
                    ?? throw new RuntimeException("EvalRun #{$runId} не найден.");

                $boundFingerprint = $tracked->metrics?->get('run_fingerprint');
                $canonicalOfTracked = $this->gate->resolveCanonicalRun($tracked);
                $effectiveFingerprint = is_string($boundFingerprint) && $boundFingerprint !== ''
                    ? $boundFingerprint
                    : $canonicalOfTracked->metrics?->get('run_fingerprint');

                if ($this->isFinalizedRun($tracked)) {
                    if ($effectiveFingerprint === $fingerprint || $effectiveFingerprint === null) {
                        return ['finalized' => $tracked, 'run' => null, 'tracked_to_link' => null];
                    }

                    // Finalized tracked run had different inputs: allocate/reuse a separate canonical run without reopening $tracked.
                    return $this->allocateCanonicalWithoutTracked(
                        $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
                    );
                }

                if (is_string($boundFingerprint) && $boundFingerprint !== '') {
                    if ($boundFingerprint === $fingerprint) {
                        $metrics = array_merge($tracked->metrics->all(), [
                            'is_dry_run' => false,
                            'is_canonical' => true,
                            'rules_hash' => $composed->rulesHash,
                            'run_fingerprint' => $fingerprint,
                        ]);
                        $this->evalRuns->finish($tracked, [
                            'document_type' => $documentType,
                            'task' => $task,
                            'dataset_version' => $datasetVersion,
                            'provider' => $providerCode,
                            'model' => $modelKey,
                            'prompt_version_set' => $composed->promptVersionSet,
                            'metrics' => $metrics,
                            'ci_status' => 'running',
                            'finished_at' => null,
                        ]);

                        return ['finalized' => null, 'run' => $this->evalRunReads->refresh($tracked), 'tracked_to_link' => null];
                    }

                    // Unfinished tracked run already bound to a different fingerprint: allocate a new canonical run.
                    return $this->allocateCanonicalWithoutTracked(
                        $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
                    );
                }

                // Fresh queued run (not yet bound to any fingerprint).
                if (! $force) {
                    $existing = $this->evalRunReads->findCompletedByFingerprint($fingerprint);
                    if ($existing !== null && $existing->id !== $tracked->id) {
                        $gate = $this->gate->evaluateFinalizedHit($existing);
                        $linked = $this->linkTrackedRunToCanonical($tracked, $existing, $gate, $fingerprint);

                        return ['finalized' => $linked, 'run' => null, 'tracked_to_link' => null];
                    }

                    $inFlight = $this->evalRunReads->findInFlightByFingerprint($fingerprint, excludeRunId: $tracked->id);
                    if ($inFlight !== null) {
                        return ['finalized' => null, 'run' => $inFlight, 'tracked_to_link' => $tracked];
                    }
                }

                $metrics = array_merge($tracked->metrics?->all() ?? [], [
                    'is_dry_run' => false,
                    'is_canonical' => true,
                    'rules_hash' => $composed->rulesHash,
                    'run_fingerprint' => $fingerprint,
                ]);
                $this->evalRuns->finish($tracked, [
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $datasetVersion,
                    'provider' => $providerCode,
                    'model' => $modelKey,
                    'prompt_version_set' => $composed->promptVersionSet,
                    'metrics' => $metrics,
                    'ci_status' => 'running',
                    'finished_at' => null,
                ]);

                return ['finalized' => null, 'run' => $this->evalRunReads->refresh($tracked), 'tracked_to_link' => null];
            });
        }

        return $this->allocateCanonicalWithoutTracked(
            $fingerprint, $task, $documentType, $datasetVersion, $providerCode, $modelKey, $composed, $force,
        );
    }

    /**
     * @return array{finalized: ?EvalRun, run: ?EvalRun, tracked_to_link: ?EvalRun}
     */
    private function allocateCanonicalWithoutTracked(
        string $fingerprint,
        string $task,
        string $documentType,
        string $datasetVersion,
        string $providerCode,
        string $modelKey,
        ComposedPrompt $composed,
        bool $force,
    ): array {
        if (! $force) {
            $existing = $this->evalRunReads->findCompletedByFingerprint($fingerprint);
            if ($existing !== null) {
                return ['finalized' => $existing, 'run' => null, 'tracked_to_link' => null];
            }

            $inFlight = $this->evalRunReads->findInFlightByFingerprint($fingerprint);
            if ($inFlight !== null) {
                return ['finalized' => null, 'run' => $inFlight, 'tracked_to_link' => null];
            }
        }

        $created = $this->evalRuns->start([
            'document_type' => $documentType,
            'task' => $task,
            'dataset_version' => $datasetVersion,
            'provider' => $providerCode,
            'model' => $modelKey,
            'prompt_version_set' => $composed->promptVersionSet,
            'metrics' => [
                'is_dry_run' => false,
                'is_canonical' => true,
                'rules_hash' => $composed->rulesHash,
                'run_fingerprint' => $fingerprint,
            ],
            'ci_status' => 'running',
            'started_at' => now(),
            'finished_at' => null,
        ]);

        return ['finalized' => null, 'run' => $created, 'tracked_to_link' => null];
    }

    /**
     * @param  array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>}  $gate
     */
    public function linkTrackedRunToCanonical(EvalRun $tracked, EvalRun $canonical, array $gate, string $fingerprint): EvalRun
    {
        $canonicalRun = $this->gate->resolveCanonicalRun($canonical);
        $canonicalMetrics = $canonicalRun->metrics?->all() ?? [];
        unset($canonicalMetrics['run_fingerprint']);

        $linkedMetrics = array_merge($canonicalMetrics, [
            'is_canonical' => false,
            'canonical_eval_run_id' => $canonicalRun->id,
            'deduplicated_from_run_id' => $canonicalRun->id,
            'matched_run_fingerprint' => $fingerprint,
            'gate' => [
                'verdict' => $gate['verdict'],
                'passed' => $gate['passed'],
                'reasons' => $gate['reasons'],
                'baseline_run_id' => $gate['baseline_run_id'],
                'deltas' => $gate['deltas'],
            ],
        ]);

        $this->evalRuns->finish($tracked, [
            'document_type' => $canonicalRun->document_type,
            'task' => $canonicalRun->task,
            'dataset_version' => $canonicalRun->dataset_version,
            'provider' => $canonicalRun->provider,
            'model' => $canonicalRun->model,
            'prompt_version_set' => $canonicalRun->prompt_version_set?->all(),
            'metrics' => $linkedMetrics,
            'ci_status' => $gate['passed'] ? 'pass' : 'fail',
            'finished_at' => now(),
        ]);

        return $this->evalRunReads->refresh($tracked);
    }

    public function isFinalizedRun(EvalRun $run): bool
    {
        return $run->finished_at !== null
            || ! in_array($run->ci_status, ['queued', 'running'], true);
    }

    /**
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}  $splitMeta
     * @return array{
     *     run: EvalRun,
     *     gate: array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>},
     *     deduplicated: bool,
     *     completed: bool,
     * }
     */
    public function finishWithoutPredictions(
        string $task,
        string $documentType,
        string $resolvedDatasetVersion,
        string $split,
        array $splitMeta,
        bool $dryRun,
        ?int $runId,
    ): array {
        $nonPassingStatus = $dryRun ? 'dry_run' : 'insufficient_data';
        $providerLabel = $dryRun ? 'dry-run' : 'none';
        $modelLabel = $dryRun ? 'dry-run' : 'none';
        $baseMetrics = [
            'is_dry_run' => $dryRun,
            'insufficient_data' => ! $dryRun,
            'split' => $split,
            'split_snapshot' => $splitMeta,
            'examples_total' => 0,
            'examples_evaluated' => 0,
            'examples_unsupported' => 0,
            'examples_failed' => 0,
        ];

        $runOutcome = DB::transaction(function () use ($runId, $documentType, $task, $resolvedDatasetVersion, $providerLabel, $modelLabel, $baseMetrics, $nonPassingStatus): array {
            if ($runId !== null) {
                $existing = $this->evalRunReads->lockRun($runId)
                    ?? throw new RuntimeException("EvalRun #{$runId} не найден.");

                if ($this->isFinalizedRun($existing)) {
                    return ['run' => $existing, 'already_finalized' => true];
                }

                $this->evalRuns->finish($existing, [
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $resolvedDatasetVersion,
                    'provider' => $providerLabel,
                    'model' => $modelLabel,
                    'prompt_version_set' => null,
                    'metrics' => $baseMetrics,
                    'ci_status' => $nonPassingStatus,
                    'finished_at' => now(),
                ]);

                return ['run' => $this->evalRunReads->refresh($existing), 'already_finalized' => false];
            }

            $created = $this->evalRuns->start([
                'document_type' => $documentType,
                'task' => $task,
                'dataset_version' => $resolvedDatasetVersion,
                'provider' => $providerLabel,
                'model' => $modelLabel,
                'prompt_version_set' => null,
                'metrics' => $baseMetrics,
                'ci_status' => $nonPassingStatus,
                'started_at' => now(),
                'finished_at' => now(),
            ]);

            return ['run' => $created, 'already_finalized' => false];
        });

        /** @var EvalRun $run */
        $run = $runOutcome['run'];
        if ($runOutcome['already_finalized']) {
            return [
                'run' => $run,
                'gate' => $this->gate->evaluateFinalizedHit($run),
                'deduplicated' => true,
                'completed' => true,
            ];
        }

        $gate = $this->gate->evaluateRun($run, null, $splitMeta);
        $this->evalRuns->finish($run, [
            'metrics' => array_merge($baseMetrics, $gate['metrics'], [
                'gate' => [
                    'verdict' => $gate['verdict'],
                    'passed' => false,
                    'reasons' => $gate['reasons'],
                    'baseline_run_id' => $gate['baseline_run_id'],
                    'deltas' => $gate['deltas'],
                ],
            ]),
            'ci_status' => $nonPassingStatus,
        ]);

        return [
            'run' => $this->evalRunReads->refresh($run),
            'gate' => $gate,
            'deduplicated' => false,
            'completed' => true,
        ];
    }
}
