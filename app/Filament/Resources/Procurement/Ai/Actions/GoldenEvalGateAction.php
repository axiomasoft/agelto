<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Actions;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\User;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Repositories\Procurement\Ai\EvalRunStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use App\Support\SecretRedactor;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Единое Filament-действие «Прогнать на эталонах (prc_ai_fixtures)» с AzGuard-авторизацией
 * для ресурсов Prompt, ParsingDictionary и LlmRoutingPolicy.
 */
final class GoldenEvalGateAction
{
    public static function make(bool $defaultBackground = true, string $name = 'runGoldenEvalGate'): Action
    {
        return Action::make($name)
            ->label('Прогнать на эталонах')
            ->icon('heroicon-o-play')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Прогнать на эталонах (prc_ai_fixtures)')
            ->modalDescription('Запуск Golden Eval Gate (EvalRunJob + SmartTargetResolver) для проверки точности строк, сходимости итогов, налогового режима, стоимости и латентности до активации.')
            ->modalSubmitActionLabel('Запустить')
            ->modalCancelActionLabel('Отмена')
            ->authorize(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
            ->visible(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
            ->schema([
                Select::make('task')
                    ->label('Задача')
                    ->placeholder('Выберите значение')
                    ->options([
                        'extraction' => 'extraction (извлечение строк и итогов)',
                        'screening' => 'screening (классификация документов)',
                    ])
                    ->default('extraction')
                    ->required(),
                Select::make('split')
                    ->label('Подвыборка')
                    ->placeholder('Выберите значение')
                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'tune — рабочая выборка для настройки промптов, holdout — контрольная выборка для финальной проверки, all — обе подвыборки.')
                    ->options([
                        'all' => 'all (tune + holdout, полная проверка гейта)',
                        'tune' => 'tune (рабочая подвыборка)',
                        'holdout' => 'holdout (контрольная подвыборка)',
                    ])
                    ->default('all')
                    ->required(),
                Toggle::make('run_in_background')
                    ->label('Поставить в фон (EvalRunJob)')
                    ->default($defaultBackground),
                Toggle::make('dry_run')
                    ->label('Dry-run (симуляция без вызовов LLM — гейт не проходит)')
                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Проверяет сборку промптов и выбор целей без реальных обращений к LLM; не считается успешным прохождением гейта.')
                    ->default(false),
            ])
            ->action(function (array $data, ?Model $record = null) use ($defaultBackground): void {
                $actor = Auth::user();
                abort_unless($actor instanceof User && $actor->hasPermission(AnalysisPermission::Create), 403);

                $rawTask = is_string($data['task'] ?? null) ? $data['task'] : 'extraction';
                $task = in_array($rawTask, ['extraction', 'screening'], true) ? $rawTask : 'extraction';
                $rawSplit = is_string($data['split'] ?? null) ? $data['split'] : 'all';
                $split = in_array($rawSplit, ['all', 'tune', 'holdout'], true) ? $rawSplit : 'all';
                $dryRun = (bool) ($data['dry_run'] ?? false);
                $runInBackground = (bool) ($data['run_in_background'] ?? $defaultBackground);

                $promptId = $record instanceof Prompt ? $record->id : null;
                $dictionaryId = $record instanceof ParsingDictionary ? $record->id : null;
                $routingPolicyId = $record instanceof LlmRoutingPolicy ? $record->id : null;

                $datasetVersion = config('ai.eval.dataset_version', 'v1');
                $resolvedDatasetVersion = is_string($datasetVersion) && $datasetVersion !== '' ? $datasetVersion : 'v1';
                $documentType = $task === 'screening' ? DocumentTypeScope::Any->value : AiDocumentType::Estimate->value;
                $evalRuns = app(EvalRunStoreRepository::class);

                if (! $dryRun && $runInBackground) {
                    $trackedRun = $evalRuns->start([
                        'document_type' => $documentType,
                        'task' => $task,
                        'dataset_version' => $resolvedDatasetVersion,
                        'provider' => 'pending',
                        'model' => 'pending',
                        'prompt_version_set' => null,
                        'metrics' => [
                            'queued' => true,
                            'triggered_by' => $actor->id,
                            'prompt_id' => $promptId,
                            'dictionary_id' => $dictionaryId,
                            'routing_policy_id' => $routingPolicyId,
                        ],
                        'ci_status' => 'queued',
                        'started_at' => now(),
                        'finished_at' => null,
                    ]);

                    try {
                        EvalRunJob::dispatch(
                            task: $task,
                            split: $split,
                            datasetVersion: $resolvedDatasetVersion,
                            promptId: $promptId,
                            dictionaryId: $dictionaryId,
                            routingPolicyId: $routingPolicyId,
                            triggeredBy: $actor->id,
                            runId: $trackedRun->id,
                        );
                    } catch (Throwable $exception) {
                        $safeMessage = SecretRedactor::text($exception->getMessage());
                        $evalRuns->finish($trackedRun, [
                            'ci_status' => 'fail',
                            'finished_at' => now(),
                            'metrics' => ['error' => $safeMessage],
                        ]);

                        Notification::make()
                            ->title('Ошибка запуска EvalRunJob')
                            ->body($safeMessage)
                            ->danger()
                            ->send();

                        return;
                    }

                    $exactRun = app(EvalRunReadRepository::class)->find($trackedRun->id);

                    if ($exactRun === null || $exactRun->finished_at === null || $exactRun->ci_status === 'queued') {
                        Notification::make()
                            ->title('Прогон на эталонах поставлен в очередь (EvalRunJob)')
                            ->body("Запуск #{$trackedRun->id}: задача {$task}, подвыборка {$split}.")
                            ->info()
                            ->send();

                        return;
                    }

                    self::notifyEvalRun($exactRun, '');

                    return;
                }

                $command = Artisan::all()['estimate:eval:run'] ?? null;
                if ($command === null || ! $command->getDefinition()->hasOption('run-id')) {
                    Notification::make()
                        ->title('Ошибка Golden Eval Gate')
                        ->body('Команда estimate:eval:run обязана поддерживать --run-id.')
                        ->danger()
                        ->send();

                    return;
                }

                $trackedRun = $evalRuns->start([
                    'document_type' => $documentType,
                    'task' => $task,
                    'dataset_version' => $resolvedDatasetVersion,
                    'provider' => 'pending',
                    'model' => 'pending',
                    'prompt_version_set' => null,
                    'metrics' => [
                        'triggered_by' => $actor->id,
                        'prompt_id' => $promptId,
                        'dictionary_id' => $dictionaryId,
                        'routing_policy_id' => $routingPolicyId,
                    ],
                    'ci_status' => 'running',
                    'started_at' => now(),
                    'finished_at' => null,
                ]);

                try {
                    $params = [
                        '--split' => $split,
                        '--dry-run' => $dryRun,
                        '--run-id' => (string) $trackedRun->id,
                    ];
                    if ($task !== 'extraction') {
                        $params['--task'] = $task;
                    }
                    if ($promptId !== null) {
                        $params['--prompt-id'] = (string) $promptId;
                    }
                    if ($dictionaryId !== null) {
                        $params['--dictionary-id'] = (string) $dictionaryId;
                    }
                    if ($routingPolicyId !== null) {
                        $params['--routing-policy-id'] = (string) $routingPolicyId;
                    }

                    $exitCode = Artisan::call('estimate:eval:run', $params);
                    $output = trim(Artisan::output());
                } catch (Throwable $exception) {
                    $safeMessage = SecretRedactor::text($exception->getMessage());
                    $evalRuns->finish($trackedRun, [
                        'ci_status' => 'fail',
                        'finished_at' => now(),
                        'metrics' => ['error' => $safeMessage],
                    ]);

                    Notification::make()
                        ->title('Ошибка Golden Eval Gate')
                        ->body($safeMessage)
                        ->danger()
                        ->send();

                    return;
                }

                $body = $output !== '' ? mb_substr(SecretRedactor::text($output), 0, 500) : '';
                $exactRun = app(EvalRunReadRepository::class)->find($trackedRun->id);

                if ($exitCode !== 0 && ($exactRun === null || $exactRun->finished_at === null)) {
                    if ($exactRun !== null) {
                        $evalRuns->finish($exactRun, [
                            'ci_status' => 'fail',
                            'finished_at' => now(),
                            'metrics' => ['exit_code' => $exitCode, 'output' => $body],
                        ]);
                    }

                    Notification::make()
                        ->title("Golden Eval Gate завершился с кодом {$exitCode}")
                        ->body($body !== '' ? $body : null)
                        ->warning()
                        ->send();

                    return;
                }

                if ($exactRun === null) {
                    Notification::make()
                        ->title('Пробный прогон / симуляция без метрик — шлюз не оценён')
                        ->body($body !== '' ? $body : null)
                        ->info()
                        ->send();

                    return;
                }

                self::notifyEvalRun($exactRun, $body);
            });
    }

    private static function notifyEvalRun(EvalRun $run, string $fallbackBody): void
    {
        $isSimulation = $run->ci_status === 'dry_run'
            || $run->provider === 'dry-run'
            || $run->model === 'dry-run'
            || $run->metrics === null
            || $run->metrics->isEmpty()
            || ($run->metrics->get('is_dry_run') ?? false) === true;

        if ($isSimulation) {
            Notification::make()
                ->title('Пробный прогон / симуляция без метрик — шлюз не оценён')
                ->body($fallbackBody !== '' ? $fallbackBody : null)
                ->info()
                ->send();

            return;
        }

        $gateData = $run->metrics->get('gate');
        $summary = null;
        if (is_array($gateData)) {
            $reasons = [];
            if (is_array($gateData['reasons'] ?? null)) {
                foreach ($gateData['reasons'] as $reason) {
                    if (is_string($reason)) {
                        $reasons[] = $reason;
                    }
                }
            }
            $deltas = [];
            if (is_array($gateData['deltas'] ?? null)) {
                foreach ($gateData['deltas'] as $k => $v) {
                    if (is_string($k)) {
                        $deltas[$k] = $v;
                    }
                }
            }
            $rawBaselineId = $gateData['baseline_run_id'] ?? null;
            $baselineRunId = is_int($rawBaselineId) || (is_string($rawBaselineId) && ctype_digit($rawBaselineId))
                ? (int) $rawBaselineId
                : null;

            $summary = app(GoldenEvalGateService::class)->formatGateSummary([
                'verdict' => ($gateData['verdict'] ?? 'reject') === 'accept' ? 'accept' : 'reject',
                'passed' => (bool) ($gateData['passed'] ?? false),
                'reasons' => $reasons,
                'baseline_run_id' => $baselineRunId,
                'deltas' => $deltas,
                'metrics' => $run->metrics->all(),
            ]);
        }

        $body = $summary ?? ($fallbackBody !== '' ? $fallbackBody : null);

        if ($run->ci_status === 'pass') {
            Notification::make()
                ->title('Golden Eval Gate пройден')
                ->body($body)
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title("Golden Eval Gate не пройден ({$run->ci_status})")
            ->body($body)
            ->warning()
            ->send();
    }
}
