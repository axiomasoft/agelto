<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Network\ResponseKind;
use App\Exceptions\Procurement\Ai\PrimarySelectionConflict;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\Pages\CompareEstimateRunsPage;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\CandidateRunsRelationManager;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;

pest()->group('analysis-execution', 'structured-extraction-contract');

/** @return array{AnalysisRunSnapshot, AnalysisProviderConnection} */
function publishedEstimateBasis(): array
{
    [, $lease, $input, $window] = PublicationRuntimeFixtures::ready();
    app(WorkFinalizer::class)->finish($lease, app(PublicationHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $period = DB::table('llm_budget_periods')->soleValue('id');
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connection = new AnalysisProviderConnection($window->run->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret');
    app(AnalysisProviderConnections::class)->register($connection, name: 'local');

    return [$window->run, $connection];
}

function candidateCommand(AnalysisRunSnapshot $basis): CandidateLaunchCommand
{
    return new CandidateLaunchCommand(ProcessUuid::random()->value, $basis->documentVersionId, $basis->id->value, AnalysisInputMode::WindowedStructured, 'local');
}

function launchEstimateCandidate(AnalysisRunSnapshot $basis): string
{
    return app(LaunchCandidateAnalysisAction::class)->launch(candidateCommand($basis));
}

function captureEstimateCandidate(string $id, string $period, ?string $raw = null): array
{
    $windowId = DB::table('prc_analysis_windows')->where('run_id', $id)->soleValue('id');
    assert(is_string($windowId));
    $analyses = app(AnalysisRepository::class);
    $window = $analyses->windowsForRun($analyses->getRun(new ProcessUuid($id)))[$windowId];
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_window_id', $windowId)->soleValue('id')));
    $lease = FinalizeFixtures::running($work);
    ExtractionRuntimeFixtures::capture($lease, $window, $period, $raw ?? AiFixtures::raw());

    return [$lease, $window];
}

function finishEstimateCandidate(string $id, string $period, ?string $raw = null): void
{
    [$lease,$window] = captureEstimateCandidate($id, $period, $raw);
    $input = new ExtractionWindowInput($window->run->id, $window->windowKey, $window->run->recipe->hash);
    $apply = static fn ($lease) => app(WorkFinalizer::class)->finish($lease,
        app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $apply($lease);
    $apply(FinalizeFixtures::running($lease->workId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_run_id', $id)->where('stage', 'publication')->soleValue('id')));
    $publication = new PublicationInput($window->run->id, $window->run->recipe->hash, 1);
    $lease = FinalizeFixtures::running($work);
    app(WorkFinalizer::class)->finish($lease, app(PublicationHandler::class)->execute($publication, app(ExecutionContextFactory::class)->open($lease)));
}

function primaryEstimateCommand(AnalysisRunSnapshot $basis, string $target, int $revision): SelectPrimaryCommand
{
    return new SelectPrimaryCommand(ProcessUuid::random()->value, $basis->documentVersionId, $target, $revision);
}

test('параллельные разборы завершаются в обратном порядке и сохраняют проверенную основную смету', function (): void {
    [$basis,$connection] = publishedEstimateBasis();
    DB::table('prc_ai_analyses')->where('analysis_run_id', $basis->id->value)->update(['review_status' => 'approved']);
    $review = DB::table('prc_ai_analyses')->where('analysis_run_id', $basis->id->value)->sole();
    $workers = [];
    $connectionParams = [
        $connection->context,
        $connection->origin,
        $connection->pricing,
        $connection->periodId,
        $connection->profile,
    ];
    foreach (['first', 'second'] as $worker) {
        $payload = var_export(base64_encode(serialize([candidateCommand($basis), $connectionParams])), true);
        $workers[$worker] = '[$command,$connectionParams]=unserialize(base64_decode('.$payload.'));'
            .'$connection=new \App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection(...[...$connectionParams,"fixture-secret"]);'
            .'app(\App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections::class)->register($connection,name:"local");'
            .'return ["run"=>app(\App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction::class)->launch($command),
                "pid"=>\Illuminate\Support\Facades\DB::selectOne("SELECT pg_backend_pid() AS pid")->pid];';
    }
    $results = ConcurrentTransactions::concurrently($workers);
    expect($results['first']['pid'])->not->toBe($results['second']['pid']);
    $ids = DB::table('prc_process_work')->whereIn('origin_run_id', array_column($results, 'run'))->orderByDesc('created_at')->pluck('origin_run_id');
    expect($ids)->toHaveCount(2)->and(app(AnalysisRunReadRepository::class)->activeCandidates($basis->documentVersionId)->count())->toBe(2);
    foreach ($ids as $id) {
        finishEstimateCandidate($id, $connection->periodId);
        expect(Estimate::where('analysis_run_id', $id)->count())->toBe(1)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $basis->documentVersionId)->sole())->toEqual($review);
    }
    $version = DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->sole();
    expect($version->published_analysis_run_id)->toBe($basis->id->value)->and($version->current_analysis_run_id)->toBe($basis->id->value)
        ->and((int) $version->analysis_generation)->toBe($basis->expectedAnalysisGeneration)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(1);
});

test('возврат к исходной смете сохраняет верификацию и строит цепочку активаций без копий', function (): void {
    [$basis,$connection] = publishedEstimateBasis();
    $a = $basis->id->value;
    $b = launchEstimateCandidate($basis);
    $c = launchEstimateCandidate($basis);
    foreach ([$c, $b] as $id) {
        finishEstimateCandidate($id, $connection->periodId);
    }
    $verifier = User::factory()->create();
    DB::table('prc_estimates')->where('analysis_run_id', $a)->update(['verified_at' => now(), 'verified_by' => $verifier->id]);
    $originals = DB::table('prc_estimates')->orderBy('id')->get();
    $parent = DB::table('prc_ai_analyses')->whereNull('superseded_at')->soleValue('id');
    foreach ([$b, $c, $a] as $index => $target) {
        $result = app(SelectPrimaryEstimateAction::class)->selectPrimary(primaryEstimateCommand($basis, $target, $index + 1));
        $active = DB::table('prc_ai_analyses')->where('step', 'extraction')->whereNull('superseded_at')->sole();
        expect($active->analysis_run_id)->toBe($target)->and($active->parent_analysis_id)->toBe($parent)
            ->and($result->selectionRevision)->toBe($index + 2)->and(Estimate::query()->primary()->sole()->analysis_run_id)->toBe($target);
        $parent = $active->id;
    }
    expect(DB::table('prc_estimates')->orderBy('id')->get())->toEqual($originals)
        ->and(DB::table('prc_analysis_promotions')->orderBy('selection_revision')->pluck('to_run_id')->all())->toBe([$a, $b, $c, $a]);
});

test('конкурирующие команды выбирают один вариант и устаревшая ревизия отклоняется даже после возврата', function (): void {
    [$basis,$connection] = publishedEstimateBasis();
    $b = launchEstimateCandidate($basis);
    finishEstimateCandidate($b, $connection->periodId);
    $commands = [primaryEstimateCommand($basis, $b, 1), primaryEstimateCommand($basis, $b, 1)];
    $workers = [];
    foreach ($commands as $i => $command) {
        $workers['worker'.$i] = 'try { $result=app(\App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction::class)->selectPrimary(unserialize(base64_decode('
            .var_export(base64_encode(serialize($command)), true).')));return ["won"=>true];} catch (\App\Exceptions\Procurement\Ai\PrimarySelectionConflict $e) {return ["won"=>false,"revision"=>$e->currentRevision];}';
    }
    $result = ConcurrentTransactions::concurrently($workers);
    expect(array_sum(array_column($result, 'won')))->toBe(1);
    $winner = $result['worker0']['won'] ? 0 : 1;
    $selector = app(SelectPrimaryEstimateAction::class);
    expect($selector->selectPrimary($commands[$winner])->alreadyApplied)->toBeTrue();
    $selector->selectPrimary(primaryEstimateCommand($basis, $basis->id->value, 2));
    expect(fn () => $selector->selectPrimary($commands[1 - $winner]))->toThrow(PrimarySelectionConflict::class)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(3);
});

test('смена версии отклоняет подготовленный результат кандидата и сохраняет оплаченный ответ', function (): void {
    [$basis,$connection] = publishedEstimateBasis();
    $id = launchEstimateCandidate($basis);
    [$lease,$window] = captureEstimateCandidate($id, $connection->periodId);
    $input = new ExtractionWindowInput($window->run->id, $window->windowKey, $window->run->recipe->hash);
    $outcome = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    $physical = app(AnalysisRequestRepository::class)->active($lease->workId)->physicalCallId;
    $document = DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->soleValue('document_id');
    DocumentStorageFixtures::observe(new DocumentHead($document, $basis->expectedDocumentHeadGeneration, $basis->documentVersionId),
        DocumentStorageFixtures::upload('новая версия', DocumentStorageFixtures::domain()));
    app(WorkFinalizer::class)->finish($lease, $outcome);
    expect(app(AnalysisRequestRepository::class)->current($physical))->toBeFalse()
        ->and(DB::table('llm_provider_calls')->where('physical_call_id', $physical)->soleValue('receipt_state'))->toBe('verified')
        ->and(DB::table('llm_provider_calls')->where('physical_call_id', $physical)->soleValue('cost_actual'))->toBe('0.00200001')
        ->and(DB::table('prc_process_work')->where('id', $lease->workId->value->value)->soleValue('state'))->toBe('superseded')
        ->and(DB::table('prc_analysis_chunks')->where('run_id', $id)->count())->toBe(0)
        ->and(Estimate::where('analysis_run_id', $id)->exists())->toBeFalse();
});

test('две активные квитанции привязаны к своим окнам и повторная привязка к соседнему разбору отклоняется', function (): void {
    [$basis,$connection] = publishedEstimateBasis();
    $b = launchEstimateCandidate($basis);
    $c = launchEstimateCandidate($basis);
    $repo = app(AnalysisRequestRepository::class);
    foreach ([$b, $c] as $id) {
        [$lease,$window] = captureEstimateCandidate($id, $connection->periodId);
        $link = $repo->active($lease->workId);
        expect($link->analysisRunId->value)->toBe($id)->and($repo->current($link->physicalCallId))->toBeTrue();
        $calls[$id] = [$lease, $link];
    }
    [$lease,$link] = $calls[$b];
    $operation = app(RequestRepository::class)->get($link->physicalCallId)->authorization;
    expect(fn () => DB::transaction(fn () => $repo->linkLocked($lease, new ProcessUuid($c), $operation, ProcessUuid::random())))->toThrow(LogicException::class)
        ->and($repo->active($calls[$c][0]->workId)->physicalCallId)->not->toBe($link->physicalCallId);
    DB::transaction(fn () => $repo->consumeLocked($lease->workId, $link->physicalCallId));
    expect($repo->current($link->physicalCallId))->toBeFalse()->and($repo->current($calls[$c][1]->physicalCallId))->toBeTrue();
});

function candidateSelectionOperator(): User
{
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);

    return $operator;
}

test('витрина основных смет показывает прежний анализ пока версия не получила опубликованный разбор', function (): void {
    $this->actingAs(candidateSelectionOperator());
    $legacy = Estimate::factory()->create();
    Livewire::test(ListEstimates::class)->assertCanSeeTableRecords([$legacy]);
    Livewire::test(ViewEstimate::class, ['record' => $legacy->id])
        ->assertActionHidden('launchCandidate')->assertActionHidden('selectPrimary');
    expect($legacy->analysis_run_id)->toBeNull()->and($legacy->analysis_id)->not->toBeNull()->and($legacy->is_primary)->toBeTrue()
        ->and(EstimateResource::getEloquentQuery()->primary()->whereKey($legacy->id)->exists())->toBeTrue();
});

test('повтор запуска возвращает тот же разбор даже при достигнутом лимите', function (): void {
    [$basis] = publishedEstimateBasis();
    config(['llm.max_concurrent_candidates_per_document' => 1]);
    $command = candidateCommand($basis);
    $launch = app(LaunchCandidateAnalysisAction::class);
    $id = $launch->launch($command);
    expect($launch->launch($command))->toBe($id)
        ->and(fn () => $launch->launch(candidateCommand($basis)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $launch->launch(new CandidateLaunchCommand($command->commandId, $basis->documentVersionId, $basis->id->value,
            AnalysisInputMode::WindowedStructured, 'другой профиль')))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('prc_process_work')->where('origin_run_id', $id)->count())->toBe(1);
});

test('заблокированный кандидат не занимает слот лимита параллельных разборов', function (): void {
    [$basis] = publishedEstimateBasis();
    config(['llm.max_concurrent_candidates_per_document' => 1]);
    $launch = app(LaunchCandidateAnalysisAction::class);
    $blockedId = $launch->launch(candidateCommand($basis));

    DB::table('prc_process_work')
        ->where('origin_run_id', $blockedId)
        ->update(['state' => 'blocked', 'reason_code' => 'invalid_recipe_configuration']);

    expect(app(AnalysisRunReadRepository::class)->activeCandidates($basis->documentVersionId)->count())->toBe(0);

    $nextId = $launch->launch(candidateCommand($basis));
    expect($nextId)->not->toBe($blockedId)
        ->and(app(AnalysisRunReadRepository::class)->activeCandidates($basis->documentVersionId)->count())->toBe(1);
});

test('запуск кандидата отклоняет некорректный UUID исходного разбора', function (): void {
    [$basis] = publishedEstimateBasis();
    $command = new CandidateLaunchCommand(ProcessUuid::random()->value, $basis->documentVersionId, 'invalid',
        AnalysisInputMode::WindowedStructured, 'local');

    expect(fn () => app(LaunchCandidateAnalysisAction::class)->launch($command))->toThrow(InvalidArgumentException::class);
});

test('в режиме attached_document_dialogue кандидат допускает fallback на неопубликованный current_analysis_run_id, а оконный режим требует published', function (): void {
    [, , $basis] = PageRuntimeFixtures::work();
    $version = DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->sole();
    expect($version->published_analysis_run_id)->toBeNull()
        ->and($version->current_analysis_run_id)->toBe($basis->id->value)
        ->and(DB::table('prc_analysis_runs')->where('id', $basis->id->value)->value('publication_status'))->toBe('unpublished');

    $launch = app(LaunchCandidateAnalysisAction::class);

    // Оконный режим по-прежнему строго требует опубликованный исходный разбор.
    expect(fn () => $launch->launch(new CandidateLaunchCommand(
        ProcessUuid::random()->value,
        $basis->documentVersionId,
        null,
        AnalysisInputMode::WindowedStructured,
        'local',
    )))->toThrow(InvalidArgumentException::class, 'Требуется опубликованный исходный разбор этой версии.');

    // Attached-режим без опубликованного разбора берёт current_analysis_run_id как basis_run_id.
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'https://agenthub.test',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.budget_account' => 'agenthub-fixture',
        'llm.agenthub.connections.default.request_timeout_seconds' => 30,
        'llm.agenthub.connections.default.poll_interval_seconds' => 1,
        'llm.credentials.agenthub_default' => 'fixture-only-token',
    ]);
    $provider = Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        ['driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []],
    );
    $model = LlmModel::query()->updateOrCreate(
        ['model_key' => 'grok-4.7'],
        [
            'vendor' => 'xai',
            'display_name' => 'Grok 4.7',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 256_000,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium'],
            'default_effort' => 'medium',
            'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 0, 'output_per_1m' => 0],
            'is_active' => true,
            'sort_order' => 100,
        ],
    );
    $accountId = ProcessUuid::random()->value;
    LlmAccount::query()->create([
        'id' => $accountId,
        'provider_id' => $provider->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => 'default',
        'remote_account_id' => ProcessUuid::random()->value,
        'remote_provider' => 'grok',
        'label' => 'grok-fixture',
        'budget_account_id' => 'agenthub-fixture',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'max_concurrency' => 4,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $targetId = ProcessUuid::random()->value;
    ExecutionTarget::query()->create([
        'id' => $targetId,
        'account_id' => $accountId,
        'model_id' => $model->id,
        'remote_model_id' => 'grok-4.7',
        'quota_group' => 'grok',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities_override' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
        'availability' => 'ready',
        'priority' => 100,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $candidateId = $launch->launch(new CandidateLaunchCommand(
        ProcessUuid::random()->value,
        $basis->documentVersionId,
        null,
        AnalysisInputMode::AttachedDocumentDialogue,
        $targetId,
        'medium',
    ));

    $candidateRun = app(AnalysisRepository::class)->getRun(new ProcessUuid($candidateId));
    expect($candidateRun->basisRunId?->value)->toBe($basis->id->value)
        ->and($candidateRun->representationId)->toBe($basis->representationId)
        ->and($candidateRun->runRole->value)->toBe('candidate')
        ->and($candidateRun->inputMode)->toBe(AnalysisInputMode::AttachedDocumentDialogue)
        ->and($candidateRun->usesPositionPlan())->toBeTrue()
        ->and(DB::table('prc_process_work')->where('origin_run_id', $candidateId)->whereNotNull('analysis_window_id')->count())->toBe(4);
});

test('кандидат и его работа используют текущее поколение документа при той же версии', function (): void {
    [$basis] = publishedEstimateBasis();
    $generation = $basis->expectedDocumentHeadGeneration + 1;
    DB::table('prc_documents')->where('current_version_id', $basis->documentVersionId)->update(['head_generation' => $generation]);

    $id = launchEstimateCandidate($basis);

    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($id));
    expect($run->expectedDocumentHeadGeneration)->toBe($generation)
        ->and(DB::table('prc_process_work')->where('origin_run_id', $id)->soleValue('input_revision'))->toBe($run->expectedAnalysisGeneration);
});

test('оператор запускает кандидата из карточки и выбирает опубликованную смету, аналитику доступен просмотр', function (): void {
    [$basis, $connection] = publishedEstimateBasis();
    $operator = candidateSelectionOperator();
    $this->actingAs($operator);
    $primary = Estimate::where('analysis_run_id', $basis->id->value)->sole();

    Livewire::test(ViewEstimate::class, ['record' => $primary->id])
        ->assertActionHidden('selectPrimary')
        ->assertActionVisible('launchCandidate')
        ->callAction('launchCandidate', ['profile' => 'local'])
        ->assertHasNoActionErrors()
        ->assertNotified('Разбор поставлен в очередь');

    $candidate = app(AnalysisRunReadRepository::class)->activeCandidates($basis->documentVersionId)->sole();
    Livewire::test(CandidateRunsRelationManager::class, ['ownerRecord' => $primary, 'pageClass' => ViewEstimate::class])
        ->assertCanSeeTableRecords([$basis->id->value, $candidate])
        ->assertTableActionHidden('compare', $candidate->id)
        ->assertTableActionHidden('selectPrimary', $candidate->id);
    finishEstimateCandidate($candidate->id, $connection->periodId);
    $estimate = Estimate::where('analysis_run_id', $candidate->id)->sole();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $this->actingAs($analyst);
    Livewire::test(ViewEstimate::class, ['record' => $estimate->id])
        ->assertSuccessful()->assertActionHidden('launchCandidate')->assertActionHidden('selectPrimary');

    $this->actingAs($operator);
    Livewire::test(ViewEstimate::class, ['record' => $estimate->id])
        ->assertActionVisible('selectPrimary')->callAction('selectPrimary')->assertNotified('Основная смета выбрана');
    expect($estimate->documentVersion->published_analysis_run_id)->toBe($candidate->id);
});

test('сравнение показывает суммы обоих разборов и отличает повтор подтверждения от выбора в устаревшей вкладке', function (): void {
    [$basis, $connection] = publishedEstimateBasis();
    $a = $basis->id->value;
    $b = launchEstimateCandidate($basis);
    finishEstimateCandidate($b, $connection->periodId, str_replace('9007199254740993.01', '112.34', AiFixtures::raw()));
    $estimate = Estimate::where('analysis_run_id', $a)->sole();
    $this->actingAs(candidateSelectionOperator());

    $relation = fn () => Livewire::test(CandidateRunsRelationManager::class, ['ownerRecord' => $estimate, 'pageClass' => ViewEstimate::class]);
    $relation()->assertCanSeeTableRecords([$a, $b])
        ->assertTableActionHidden('compare', $a)->assertTableActionHidden('selectPrimary', $a)
        ->assertTableActionVisible('compare', $b)->assertTableActionVisible('selectPrimary', $b)
        ->assertTableActionHasUrl('compare', EstimateResource::getUrl('compare', ['record' => $estimate, 'right_run_id' => $b]), $b);

    $compare = fn () => Livewire::withQueryParams(['right_run_id' => $b])->test(CompareEstimateRunsPage::class, ['record' => $estimate->id]);
    $tab = $compare()->assertSuccessful()->assertSeeHtmlInOrder([$a, $b])
        ->assertSeeHtmlInOrder(['Сопоставление позиций', 'Точная цена', '9007199254740993.01', '112.34'])
        ->mountAction('selectPrimary');
    $staleTab = $compare()->mountAction('selectPrimary');
    // Повторная отправка того же подтверждения использует тот же Livewire-снимок.
    $retry = clone $tab;
    $tab->callMountedAction()->assertNotified('Основная смета выбрана');
    expect($estimate->documentVersion()->sole()->published_analysis_run_id)->toBe($b);

    $relation()->callTableAction('selectPrimary', $a)->assertNotified('Основная смета выбрана');
    $retry->callMountedAction()->assertNotified('Основная смета выбрана');
    $staleTab->callMountedAction()->assertNotified(Notification::make()->warning()->title((new PrimarySelectionConflict(3))->getMessage()));

    expect($estimate->documentVersion()->sole()->published_analysis_run_id)->toBe($a)
        ->and(DB::table('prc_analysis_promotions')->where('document_version_id', $basis->documentVersionId)
            ->orderBy('selection_revision')->pluck('to_run_id')->all())->toBe([$a, $b, $a]);
});
