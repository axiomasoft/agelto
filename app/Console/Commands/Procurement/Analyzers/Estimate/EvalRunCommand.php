<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Evaluation\EvalCiStatus;
use App\Enums\Procurement\Ai\Evaluation\EvalSplit;
use App\Exceptions\Procurement\OperationFailed;
use App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob;
use App\Models\Procurement\Ai\EvalRun;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalSplitPlanner;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Errors\OperationDenied;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;
use UnexpectedValueException;

/**
 * Прогон golden-датасета (`estimate:eval:run`) через GoldenEvalGateService + SmartTargetResolver.
 * В CI без настроенных LLM-маршрутов используется `--dry-run` (фиксирует заглушку без вызовов,
 * которая никогда не проходит Golden Eval Gate).
 */
#[Description('Прогон пайплайна по golden-датасету через SmartTargetResolver и GoldenEvalGateService')]
#[AsCommand(name: 'estimate:eval:run')]
#[Signature('estimate:eval:run
        {--task=extraction : task датасета для прогона}
        {--dataset-version= : метка версии датасета для EvalRun (default — config(ai.eval.dataset_version))}
        {--limit= : ограничить число эталонов}
        {--dry-run : не делать реальных LLM-вызовов — только зафиксировать пустой прогон}
        {--split=all : подвыборка датасета tune|holdout|all — членство в holdout авторитетно}
        {--queue : поставить EvalRunJob в очередь вместо синхронного выполнения}
        {--gate : требовать завершённого pass-вердикта (выход 0 только после pass)}
        {--force : игнорировать идемпотентную дедупликацию по отпечатку прогона}
        {--prompt-id= : ID кандидата Prompt для проверки до активации}
        {--dictionary-id= : ID кандидата ParsingDictionary для проверки}
        {--routing-policy-id= : ID кандидата LlmRoutingPolicy для проверки до активации}
        {--run-id= : предсозданный ID записи EvalRun для отслеживания запуска}
        {--write-splits : пересобрать resources/corpus/estimates/eval-splits.json по правилу отбора и выйти, без прогона}')]
final class EvalRunCommand extends Command
{
    public const int EXIT_PENDING = 2;

    public function __construct(
        private readonly DatasetExampleReadRepository $datasetExamples,
        private readonly EvalSplitPlanner $splitPlanner,
        private readonly EvalRunReadRepository $evalRunReads,
        private readonly EvalRunStoreRepository $evalRuns,
    ) {
        parent::__construct();
    }

    public function handle(GoldenEvalGateService $gate): int
    {
        if ($this->option('write-splits')) {
            try {
                $result = $this->splitPlanner->plan();
            } catch (OperationFailed $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info('resources/corpus/estimates/eval-splits.json переписан: holdout=['.implode(', ', $result['holdout']).'] tune=['.implode(', ', $result['tune']).']');

            return self::SUCCESS;
        }

        $task = $this->optionString('task');

        if (! in_array($task, [AnalysisStep::Extraction->value, AnalysisStep::Screening->value], true)) {
            $this->error("Неизвестный --task={$task} (ожидается extraction|screening).");

            return self::FAILURE;
        }

        $split = $this->optionString('split');

        if (! in_array($split, [EvalSplit::Tune->value, EvalSplit::Holdout->value, EvalSplit::All->value], true)) {
            $this->error("Неизвестный --split={$split} (ожидается tune|holdout|all).");

            return self::FAILURE;
        }

        $datasetVersion = $this->option('dataset-version');
        $datasetVersion = $datasetVersion === null || $datasetVersion === ''
            ? config('ai.eval.dataset_version', 'v1')
            : $datasetVersion;

        if (! is_string($datasetVersion)) {
            throw new UnexpectedValueException('Значение --dataset-version и config(ai.eval.dataset_version) должно быть строкой.');
        }

        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $promptId = $this->nullableIntOption('prompt-id');
        $dictionaryId = $this->nullableIntOption('dictionary-id');
        $routingPolicyId = $this->nullableIntOption('routing-policy-id');
        $runId = $this->nullableIntOption('run-id');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        if ((bool) $this->option('queue') && ! $dryRun) {
            $documentType = $task === AnalysisStep::Screening->value ? DocumentTypeScope::Any->value : AiDocumentType::Estimate->value;
            $trackedRunId = $runId;
            $createdTrackedRun = false;
            if ($trackedRunId === null) {
                $trackedRun = $this->evalRuns->start([
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $datasetVersion,
                    'provider' => 'pending',
                    'model' => 'pending',
                    'prompt_version_set' => null,
                    'metrics' => [
                        'queued' => true,
                        'split' => $split,
                        'limit' => $limit,
                        'prompt_id' => $promptId,
                        'dictionary_id' => $dictionaryId,
                        'routing_policy_id' => $routingPolicyId,
                    ],
                    'ci_status' => EvalCiStatus::Queued->value,
                    'started_at' => now(),
                    'finished_at' => null,
                ]);
                $trackedRunId = $trackedRun->id;
                $createdTrackedRun = true;
            } else {
                $existingRun = $this->evalRunReads->find($trackedRunId);
                if ($existingRun === null) {
                    $this->error("EvalRun #{$trackedRunId} не найден.");

                    return self::FAILURE;
                }

                $conflict = $this->trackedRunConflict(
                    run: $existingRun,
                    task: $task,
                    datasetVersion: $datasetVersion,
                    split: $split,
                    limit: $limit,
                    promptId: $promptId,
                    dictionaryId: $dictionaryId,
                    routingPolicyId: $routingPolicyId,
                );
                if ($conflict !== null) {
                    $this->error($conflict);

                    return self::FAILURE;
                }

                if ($existingRun->finished_at !== null || ! in_array($existingRun->ci_status, [EvalCiStatus::Queued->value, EvalCiStatus::Running->value], true)) {
                    $this->error("EvalRun #{$trackedRunId} уже завершён (ci_status={$existingRun->ci_status}) — повторная постановка в очередь с --run-id запрещена.");

                    return self::FAILURE;
                }
            }

            try {
                EvalRunJob::dispatch(
                    task: $task,
                    split: $split,
                    datasetVersion: $datasetVersion,
                    limit: $limit,
                    promptId: $promptId,
                    dictionaryId: $dictionaryId,
                    routingPolicyId: $routingPolicyId,
                    force: $force,
                    runId: $trackedRunId,
                );
            } catch (Throwable $e) {
                if ($createdTrackedRun) {
                    $this->evalRuns->markDispatchFailedIfQueued($trackedRunId, $e->getMessage());
                }
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $observed = $this->evalRunReads->find($trackedRunId);
            if ($observed !== null
                && $observed->finished_at !== null
                && ! in_array($observed->ci_status, [EvalCiStatus::Queued->value, EvalCiStatus::Running->value], true)) {
                $gateData = $observed->metrics?->get('gate');
                $passed = $observed->ci_status === EvalCiStatus::Pass->value
                    && is_array($gateData)
                    && ($gateData['passed'] ?? false) === true;

                if ($passed) {
                    $this->info("EvalRun #{$observed->id}: прогон завершён со статусом pass.");

                    return self::SUCCESS;
                }

                $this->error("EvalRun #{$observed->id}: шлюз не пройден (ci_status={$observed->ci_status}).");

                return self::FAILURE;
            }

            if ((bool) $this->option('gate')) {
                $this->error("EvalRun #{$trackedRunId} в очереди (pending) — режим --gate требует завершённого pass-вердикта.");

                return self::FAILURE;
            }

            $this->info("EvalRun #{$trackedRunId}: EvalRunJob поставлен в очередь (pending).");

            return self::EXIT_PENDING;
        }

        if ($dryRun) {
            $result = $gate->run(
                task: $task,
                split: $split,
                datasetVersion: $datasetVersion,
                limit: $limit,
                dryRun: true,
                allowDryRunStub: false,
                promptId: $promptId,
                dictionaryId: $dictionaryId,
                routingPolicyId: $routingPolicyId,
                force: $force,
                runId: $runId,
            );

            $this->error("EvalRun #{$result['run']->id} записан (dry_run) — шлюз не пройден без реальной оценки.");

            return self::FAILURE;
        }

        try {
            $holdoutCodes = $split !== EvalSplit::All->value ? $this->splitPlanner->loadHoldoutCodes() : [];
        } catch (OperationFailed|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $examples = $this->datasetExamples->forTask($task, $split, $holdoutCodes, $limit);

        if ($examples->isEmpty()) {
            $result = $gate->run(
                task: $task,
                split: $split,
                datasetVersion: $datasetVersion,
                limit: $limit,
                dryRun: false,
                allowDryRunStub: false,
                promptId: $promptId,
                dictionaryId: $dictionaryId,
                routingPolicyId: $routingPolicyId,
                force: $force,
                runId: $runId,
            );

            $this->error("EvalRun #{$result['run']->id}: датасет пуст (insufficient_data) — шлюз не пройден.");

            return self::FAILURE;
        }

        try {
            $result = $gate->run(
                task: $task,
                split: $split,
                datasetVersion: $datasetVersion,
                limit: $limit,
                dryRun: false,
                allowDryRunStub: false,
                promptId: $promptId,
                dictionaryId: $dictionaryId,
                routingPolicyId: $routingPolicyId,
                force: $force,
                runId: $runId,
            );
        } catch (OperationDenied|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $run = $result['run'];
        $summary = $gate->formatGateSummary($result['gate']);
        $prefix = $result['deduplicated'] ? 'EvalRun #'.$run->id.' (deduplicated)' : 'EvalRun #'.$run->id;

        if ($result['gate']['passed']) {
            $this->info("{$prefix}: {$summary}");

            return self::SUCCESS;
        }

        $this->error("{$prefix}: {$summary}");

        return self::FAILURE;
    }

    private function optionString(string $name): string
    {
        $value = $this->option($name);

        if (! is_string($value)) {
            throw new UnexpectedValueException("Опция --{$name} должна быть строкой.");
        }

        return $value;
    }

    private function nullableIntOption(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function trackedRunConflict(
        EvalRun $run,
        string $task,
        string $datasetVersion,
        string $split,
        ?int $limit,
        ?int $promptId,
        ?int $dictionaryId,
        ?int $routingPolicyId,
    ): ?string {
        if ($run->task !== $task) {
            return "EvalRun #{$run->id} привязан к task={$run->task}, запрошен task={$task}.";
        }
        if ($run->dataset_version !== $datasetVersion) {
            return "EvalRun #{$run->id} привязан к dataset_version={$run->dataset_version}, запрошен dataset_version={$datasetVersion}.";
        }

        $metrics = $run->metrics?->all() ?? [];
        if ($this->nullableMetricInt($metrics['prompt_id'] ?? null) !== $promptId) {
            return "EvalRun #{$run->id}: несовпадение prompt_id с параметрами прогона.";
        }
        if ($this->nullableMetricInt($metrics['dictionary_id'] ?? null) !== $dictionaryId) {
            return "EvalRun #{$run->id}: несовпадение dictionary_id с параметрами прогона.";
        }
        if ($this->nullableMetricInt($metrics['routing_policy_id'] ?? null) !== $routingPolicyId) {
            return "EvalRun #{$run->id}: несовпадение routing_policy_id с параметрами прогона.";
        }
        if ((array_key_exists('split', $metrics) && $metrics['split'] !== $split)
            || (! array_key_exists('split', $metrics) && $split !== EvalSplit::All->value)) {
            return "EvalRun #{$run->id}: несовпадение split с параметрами прогона.";
        }
        if ((array_key_exists('limit', $metrics) && $this->nullableMetricInt($metrics['limit']) !== $limit)
            || (! array_key_exists('limit', $metrics) && $limit !== null)) {
            return "EvalRun #{$run->id}: несовпадение limit с параметрами прогона.";
        }

        return null;
    }

    private function nullableMetricInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return -1;
    }
}
