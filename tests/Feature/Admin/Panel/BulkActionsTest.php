<?php

declare(strict_types=1);

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Actions\Procurement\Document\BulkLaunchDocumentAnalysisAction;
use App\Actions\Procurement\Document\BulkReprepareDocumentsAction;
use App\Actions\Procurement\Estimate\BulkMarkEstimatesReviewedAction;
use App\Actions\Procurement\Estimate\BulkReanalyzeEstimatesAction;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\FixtureProviderRecoveryResolver;
use Tests\Support\ProcessCore\LedgerFixtures;

use function Pest\Laravel\actingAs;

test('Bulk Actions в DocumentsTable и EstimatesTable скрыты и отклоняются для аналитика и неавторизованных (AzGuard fail-closed)', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $version = DocumentVersion::factory()->for($document)->create();
    $estimate = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $version->id,
    ]);

    Livewire::test(ListDocuments::class)
        ->assertTableBulkActionHidden('bulkLaunchAnalysis')
        ->assertTableBulkActionHidden('bulkReanalyzeTier')
        ->assertTableBulkActionHidden('bulkReprepare');

    Livewire::test(ListEstimates::class)
        ->assertTableBulkActionHidden('bulkReanalyze')
        ->assertTableBulkActionHidden('bulkMarkReviewed');

    $context = new PinnedLlmContext('gemini', 'acc', 'v1beta', 'gemini-4-neon', 'route/1', [], []);
    $cmd = ProcessUuid::random();

    expect(fn () => app(BulkLaunchDocumentAnalysisAction::class)->execute($analyst, [$document], $cmd, $context))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(BulkReprepareDocumentsAction::class)->execute($analyst, [$document], $cmd, 'reason'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(BulkReanalyzeEstimatesAction::class)->execute($analyst, [$estimate], $cmd, $context))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(BulkMarkEstimatesReviewedAction::class)->execute($analyst, [$estimate], $cmd))
        ->toThrow(AuthorizationException::class);
});

test('Оператор запускает bulk-парсинг и bulk-переподготовку документов через Livewire с идемпотентным command UUID', function (): void {
    FinalizeFixtures::authority([StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $context = new PinnedLlmContext('gemini', 'default-account', 'v1beta', 'gemini-4-neon', 'route/1', [], []);
    $profile = new RequestProfile('fixture.bulk', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'bulk-profile',
    );

    $procurement = Procurement::factory()->create();
    $docA = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verA = DocumentVersion::factory()->for($docA)->create();

    $docB = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $verB = DocumentVersion::factory()->for($docB)->create();

    // Seed a failed_item prepare work for $verB so BulkReprepare routes through ProcessOperatorCommands::retryFailedItem.
    $failedPrepareWork = ExecutionFixtures::store(
        input: new PrepareInput($verB->id, app(PreparePolicy::class)->hash),
        cohort: 'manual',
        priority: 100,
    );
    $failureOutcome = new StageFailedItem(
        ItemFailureReason::ContractRejected,
        new ArtifactRef('fixture', 'results/failed-bulk', LedgerFixtures::hash('result:failed-bulk')),
    );
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($failedPrepareWork), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedPrepareWork), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedPrepareWork), $failureOutcome);

    // 1. Bulk Launch Analysis via Livewire DocumentsTable
    $launchCommand = ProcessUuid::random()->value;
    Livewire::test(ListDocuments::class)
        ->callTableBulkAction('bulkLaunchAnalysis', [$docA], [
            'command' => $launchCommand,
            'model' => 'profile:bulk-profile',
            'force_fresh' => true,
        ])
        ->assertHasNoTableBulkActionErrors();

    expect(DB::table('prc_process_runs')->where('trigger_key', 'like', "document-analysis:{$docA->id}:%")->count())->toBe(1);

    // 2. Bulk Reprepare via Livewire DocumentsTable (both missing prepare work and failed_item prepare work)
    $reprepareCommand = ProcessUuid::random()->value;
    Livewire::test(ListDocuments::class)
        ->callTableBulkAction('bulkReprepare', [$docA, $docB], [
            'command' => $reprepareCommand,
            'reason' => 'Массовая переподготовка в тесте',
        ])
        ->assertHasNoTableBulkActionErrors();

    expect(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verA->id)->count())->toBe(1)
        ->and(ExecutionFixtures::work($failedPrepareWork)->state)->toBe(WorkState::FailedItem->value)
        ->and(
            DB::table('prc_process_work')
                ->where('stage', 'prepare')
                ->where('document_version_id', $verB->id)
                ->where('state', WorkState::Ready->value)
                ->whereRaw("work_identity->'manual_retry'->>'retry_of_work_id' = ?", [(string) $failedPrepareWork->value->value])
                ->count()
        )->toBe(1);

    // Replaying exact same command UUID must be idempotent (0 additional rows created).
    $replayResult = app(BulkReprepareDocumentsAction::class)->execute(
        $operator,
        [$docA, $docB],
        new ProcessUuid($reprepareCommand),
        'Повтор команды',
    );
    expect($replayResult['queued'])->toBe(0);
});

test('Оператор перепарсивает сметы и подтверждает ручную проверку через bulk-действия EstimatesTable', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $context = new PinnedLlmContext('gemini', 'default-account', 'v1beta', 'gemini-4-neon', 'route/1', [], []);
    $profile = new RequestProfile('fixture.est_bulk', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, 'https://fixture.test', FinancialFixtures::pricing(), '', $profile, 'fixture-secret'),
        name: 'est-bulk-profile',
    );

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $analysis = Analysis::factory()->create([
        'document_version_id' => $ver->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'review_status' => ReviewStatus::Unreviewed,
    ]);

    $est1 = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 1,
        'verified_at' => null,
        'verified_by' => null,
    ]);
    $est2 = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 2,
        'verified_at' => null,
        'verified_by' => null,
    ]);

    // 1. Bulk Mark Reviewed
    Livewire::test(ListEstimates::class)
        ->callTableBulkAction('bulkMarkReviewed', [$est1, $est2], [
            'command' => ProcessUuid::random()->value,
        ])
        ->assertHasNoTableBulkActionErrors();

    expect($est1->fresh()->verified_by)->toBe($operator->id)
        ->and($est1->fresh()->verified_at)->not->toBeNull()
        ->and($est2->fresh()->verified_by)->toBe($operator->id)
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Approved);

    // Idempotent second call preserves original counts & timestamps.
    $secondReview = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$est1, $est2], ProcessUuid::random());
    expect($secondReview['reviewed'])->toBe(0)
        ->and($secondReview['skipped'])->toBe(2);

    // 2. Bulk Reanalyze (deduplicates multiple estimates sharing one document)
    Livewire::test(ListEstimates::class)
        ->callTableBulkAction('bulkReanalyze', [$est1, $est2], [
            'command' => ProcessUuid::random()->value,
            'target_mode' => 'model',
            'model' => 'profile:est-bulk-profile',
            'force_fresh' => true,
        ])
        ->assertHasNoTableBulkActionErrors();

    expect(DB::table('prc_process_runs')->where('trigger_key', 'like', "document-analysis:{$doc->id}:%")->count())->toBe(1);
});

test('BulkReprepare запрещает обход failed_item/blocked для launch-only оператора, маршрутизирует blocked(handler_fault_limit) через RetryHandlerFault и сохраняет command UUID первой подготовки после завершения', function (): void {
    FinalizeFixtures::authority([StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    // 1. Launch-only actor (LaunchRun ONLY, without RetryFailedItem or RetryHandlerFault)
    $launchOnly = User::factory()->create();
    $this->actingAsWithPermissions($launchOnly, [ProcessControlPermission::LaunchRun]);

    $procurement = Procurement::factory()->create();

    $docFailed = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Prepared]);
    $verFailed = DocumentVersion::factory()->for($docFailed)->create();
    $failedWork = ExecutionFixtures::store(new PrepareInput($verFailed->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100);
    $failureOutcome = new StageFailedItem(ItemFailureReason::ContractRejected, new ArtifactRef('fixture', 'results/fail-1', LedgerFixtures::hash('result:fail-1')));
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($failedWork), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedWork), $failureOutcome);
    app(WorkFinalizer::class)->finish(FinalizeFixtures::rerun($failedWork), $failureOutcome);

    // Launch-only operator MUST NOT retry failed_item via BulkReprepare or direct reprepare()
    $launchResult = app(BulkReprepareDocumentsAction::class)->execute($launchOnly, [$docFailed], ProcessUuid::random(), 'Попытка без права retry');
    expect($launchResult)->toBe(['queued' => 0, 'skipped' => 1])
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verFailed->id)->count())->toBe(1)
        ->and(app(DocumentWorkRepository::class)->reprepare($docFailed->id, ProcessUuid::random(), $launchOnly->id))->toBeFalse()
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verFailed->id)->count())->toBe(1);

    // 2. Blocked(handler_fault_limit): Operator cannot retry, SuperAdmin routes through retryHandlerFaultedWork
    $docBlocked = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Downloaded]);
    $verBlocked = DocumentVersion::factory()->for($docBlocked)->create();
    $blockedWork = ExecutionFixtures::store(new PrepareInput($verBlocked->id, app(PreparePolicy::class)->hash), cohort: 'manual', priority: 100);
    DB::table('prc_process_work')->where('id', $blockedWork->value->value)->update([
        'state' => WorkState::Blocked->value,
        'reason_code' => BlockedReason::HandlerFaultLimit->value,
    ]);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $opBlocked = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docBlocked], ProcessUuid::random(), 'Оператор на blocked');
    expect($opBlocked)->toBe(['queued' => 0, 'skipped' => 1])
        ->and(app(DocumentWorkRepository::class)->reprepare($docBlocked->id, ProcessUuid::random(), $operator->id))->toBeFalse();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(SuperAdminRole::class);
    $saBlocked = app(BulkReprepareDocumentsAction::class)->execute($superAdmin, [$docBlocked], ProcessUuid::random(), 'Суперадмин на blocked');
    expect($saBlocked)->toBe(['queued' => 1, 'skipped' => 0])
        ->and(ExecutionFixtures::work($blockedWork)->state)->toBe(WorkState::Superseded->value)
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verBlocked->id)->where('state', WorkState::Ready->value)->count())->toBe(1);

    // 3. First preparation command UUID persisted so replay AFTER completion does NOT create a second job
    $docFirst = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Downloaded]);
    $verFirst = DocumentVersion::factory()->for($docFirst)->create();
    $firstCmd = ProcessUuid::random();

    $firstRes = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docFirst], $firstCmd, 'Первая подготовка');
    expect($firstRes)->toBe(['queued' => 1, 'skipped' => 0])
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verFirst->id)->count())->toBe(1);

    // Mark first prepare work completed (succeeded)
    $firstWorkId = DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verFirst->id)->value('id');
    DB::table('prc_process_work')->where('id', $firstWorkId)->update(['state' => WorkState::Succeeded->value]);

    // Replay EXACT SAME command UUID after completion: MUST return queued=0 and NOT create a second job!
    $replayAfterCompletion = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docFirst], $firstCmd, 'Повтор после завершения');
    expect($replayAfterCompletion)->toBe(['queued' => 0, 'skipped' => 1])
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $verFirst->id)->count())->toBe(1);
});

test('BulkMarkEstimatesReviewed хранит idempotency command UUID (не откатывает rejection при повторе) и не сертифицирует невыбранных сиблингов', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Prepared]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $analysis = Analysis::factory()->create([
        'document_version_id' => $ver->id,
        'step' => AnalysisStep::Extraction,
        'document_type' => AiDocumentType::Estimate,
        'status' => AnalysisStatus::Succeeded,
        'review_status' => ReviewStatus::Unreviewed,
    ]);
    $est1 = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 1,
        'verified_at' => null,
        'verified_by' => null,
    ]);
    $est2 = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 2,
        'verified_at' => null,
        'verified_by' => null,
    ]);

    // 1. Verify ONLY est1 -> est2 remains unverified and parent Analysis MUST stay Unreviewed!
    $cmd1 = ProcessUuid::random();
    $res1 = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$est1], $cmd1);
    expect($res1)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($est1->fresh()->verified_at)->not->toBeNull()
        ->and($est2->fresh()->verified_at)->toBeNull()
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Unreviewed);

    // 2. Verify est2 -> now ALL estimates of analysis are verified, so parent Analysis becomes Approved!
    $cmd2 = ProcessUuid::random();
    $res2 = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$est2], $cmd2);
    expect($res2)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($est2->fresh()->verified_at)->not->toBeNull()
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Approved);

    // 3. Reject parent analysis later
    app(ReviewAnalysisAction::class)->rejectWithCorrection($analysis->id, $operator->id, [
        'field_path' => 'total_amount',
        'reason' => 'wrong_value',
        'content' => 'Найдена ошибка в сумме',
    ]);
    expect($analysis->fresh()->review_status)->toBe(ReviewStatus::Rejected);

    // 4. Replay $cmd2 -> MUST return recorded outcome without reversing Rejected back to Approved!
    $replay = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$est2], $cmd2);
    expect($replay)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Rejected);
});

test('BulkMarkEstimatesReviewed подтверждает только выбранную публикацию после проверки всех её смет', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);
    $procurement = Procurement::factory()->create();
    $owner = ['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id];
    $document = Document::factory()->create($owner + ['status' => DocumentStatus::Prepared]);
    $version = DocumentVersion::factory()->for($document)->create();
    $representation = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
    $previous = AiFixtures::pinScreening($representation->id)->id->value;
    $current = AiFixtures::pinScreening($representation->id)->id->value;
    DB::table('prc_analysis_runs')->whereIn('id', [$previous, $current])->update([
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode(repeat('ab', 32), 'hex')"),
    ]);
    $screening = Analysis::factory()->create([
        'document_version_id' => $version->id, 'analysis_run_id' => $current, 'step' => AnalysisStep::Screening,
    ]);
    $estimate = static fn (string $run, int $ordinal): Estimate => Estimate::factory()->create($owner + [
        'document_version_id' => $version->id, 'analysis_id' => null, 'analysis_run_id' => $run,
        'ordinal' => $ordinal, 'estimate_number' => $run.'-'.$ordinal,
    ]);
    $oldFirst = $estimate($previous, 1);
    $oldSecond = $estimate($previous, 2);
    $first = $estimate($current, 1);
    $second = $estimate($current, 2);
    $select = static fn (string $run, int $revision) => app(SelectPrimaryEstimateAction::class)->selectPrimary(
        new SelectPrimaryCommand(ProcessUuid::random()->value, $version->id, $run, $revision, $operator->id),
    );
    $review = app(BulkMarkEstimatesReviewedAction::class);

    // Более свежий запуск уже есть, но основным пока выбран предыдущий.
    $select($previous, 0);
    $oldAnalysis = Analysis::query()->where('analysis_run_id', $previous)->sole();
    expect($review->execute($operator, [$oldFirst], ProcessUuid::random()))->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($oldAnalysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed);

    // Пользователь успел выбрать строку до переключения основной публикации.
    $select($current, 1);
    $analysis = Analysis::query()->where('analysis_run_id', $current)->where('step', AnalysisStep::Extraction)->sole();
    expect($review->execute($operator, [$oldSecond, $first], ProcessUuid::random()))->toBe(['reviewed' => 1, 'skipped' => 1])
        ->and($oldSecond->refresh()->verified_at)->toBeNull()
        ->and($first->refresh()->verified_by)->toBe($operator->id)
        ->and($analysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and(DatasetExample::query()->where('document_version_id', $version->id)->exists())->toBeFalse();

    $command = ProcessUuid::random();
    $result = $review->execute($operator, [$second], $command);
    expect($result)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($review->execute($operator, [$second], $command))->toBe($result)
        ->and($analysis->refresh()->review_status)->toBe(ReviewStatus::Approved)
        ->and($oldAnalysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and($screening->refresh()->review_status)->toBe(ReviewStatus::Unreviewed);
    $gold = DatasetExample::query()->where('document_version_id', $version->id)->sole();
    expect($gold->analysis_id)->toBe($analysis->id)
        ->and(array_column($gold->gold['estimates'], 'estimate_number'))->toBe([$current.'-1', $current.'-2']);
});

test('BulkMarkEstimatesReviewed пропускает выборку после смены версии документа', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);
    $document = Document::factory()->create();
    $version = DocumentVersion::factory()->for($document)->create();
    $analysis = Analysis::factory()->create(['document_version_id' => $version->id, 'step' => AnalysisStep::Extraction]);
    $estimate = Estimate::factory()->create([
        'document_version_id' => $version->id, 'analysis_id' => $analysis->id,
        'procurement_id' => $document->procurement_id, 'platform_id' => $document->platform_id,
    ]);

    DocumentVersion::factory()->for($document)->create();
    $result = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$estimate], ProcessUuid::random());
    expect($result)->toBe(['reviewed' => 0, 'skipped' => 1])
        ->and($estimate->refresh()->verified_at)->toBeNull()
        ->and($analysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and(DatasetExample::query()->where('analysis_id', $analysis->id)->exists())->toBeFalse();
});

test('BulkReprepare сериализует command UUID до проверки готовности, фиксирует skip при отсутствии версии и не запускается на повторе после появления версии', function (): void {
    FinalizeFixtures::authority([StageCode::Prepare]);
    FixtureProviderRecoveryResolver::install();
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $procurement = Procurement::factory()->create();
    $docNoVer = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Discovered,
        'current_version_id' => null,
    ]);

    $cmd = ProcessUuid::random();
    $perDocCmd = ProcessUuid::derived("bulk-reprepare:{$cmd->value}:{$docNoVer->id}");
    $triggerKey = 'document-reprepare:'.$perDocCmd->value;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $first = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docNoVer], $cmd, 'Нет версии');
    $queries = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), DB::getQueryLog());
    DB::disableQueryLog();

    expect($first)->toBe(['queued' => 0, 'skipped' => 1]);

    // Verify advisory lock + prc_process_runs lock happen BEFORE prc_documents FOR UPDATE inspection.
    $advisoryIdx = null;
    $runsIdx = null;
    $docsForUpdateIdx = null;
    foreach ($queries as $idx => $sql) {
        if ($advisoryIdx === null && str_contains($sql, 'pg_advisory_xact_lock')) {
            $advisoryIdx = $idx;
        }
        if ($runsIdx === null && str_contains($sql, 'from prc_process_runs') && str_contains($sql, 'for update')) {
            $runsIdx = $idx;
        }
        if ($docsForUpdateIdx === null && str_contains($sql, 'from prc_documents') && str_contains($sql, 'for update')) {
            $docsForUpdateIdx = $idx;
        }
    }
    expect($advisoryIdx)->not->toBeNull()
        ->and($runsIdx)->not->toBeNull()
        ->and($docsForUpdateIdx)->not->toBeNull()
        ->and($advisoryIdx)->toBeLessThan($runsIdx)
        ->and($runsIdx)->toBeLessThan($docsForUpdateIdx)
        ->and(DB::table('prc_process_runs')->where('trigger_key', $triggerKey)->exists())->toBeTrue();

    // Now a version arrives on $docNoVer.
    $version = DocumentVersion::factory()->for($docNoVer)->create();
    expect($docNoVer->fresh()->current_version_id)->toBe($version->id);

    // Replaying the SAME command UUID MUST keep the persisted missing-version skip!
    $replayAfterVersion = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docNoVer], $cmd, 'Повтор после появления версии');
    expect($replayAfterVersion)->toBe(['queued' => 0, 'skipped' => 1])
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $version->id)->count())->toBe(0);

    // A NEW command UUID DOES queue preparation now that version exists.
    $freshCmd = ProcessUuid::random();
    $freshRes = app(BulkReprepareDocumentsAction::class)->execute($operator, [$docNoVer], $freshCmd, 'Новый запуск после версии');
    expect($freshRes)->toBe(['queued' => 1, 'skipped' => 0])
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $version->id)->count())->toBe(1);
});

test('BulkMarkEstimatesReviewed захватывает блокировки DocumentVersion -> Analysis до проверки сиблингов и одобрения gold при непересекающихся выборках', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'status' => DocumentStatus::Prepared]);
    $ver = DocumentVersion::factory()->for($doc)->create();
    $analysis = Analysis::factory()->create([
        'document_version_id' => $ver->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'review_status' => ReviewStatus::Unreviewed,
    ]);
    $estA = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 1,
        'verified_at' => null,
        'verified_by' => null,
    ]);
    $estB = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $ver->id,
        'analysis_id' => $analysis->id,
        'ordinal' => 2,
        'verified_at' => null,
        'verified_by' => null,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $resA = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$estA], ProcessUuid::random());
    $queries = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), DB::getQueryLog());
    DB::disableQueryLog();

    $verLockIdx = null;
    $analysisLockIdx = null;
    $estLockIdx = null;
    $siblingCheckIdx = null;
    foreach ($queries as $idx => $sql) {
        if ($verLockIdx === null && str_contains($sql, 'prc_document_versions') && str_contains($sql, 'for update')) {
            $verLockIdx = $idx;
        }
        if ($analysisLockIdx === null && str_contains($sql, 'prc_ai_analyses') && str_contains($sql, 'for update')) {
            $analysisLockIdx = $idx;
        }
        if ($estLockIdx === null && str_contains($sql, 'prc_estimates') && str_contains($sql, 'for update')) {
            $estLockIdx = $idx;
        }
        if ($siblingCheckIdx === null && str_contains($sql, 'prc_estimates') && str_contains($sql, 'verified_at') && str_contains($sql, 'is null')) {
            $siblingCheckIdx = $idx;
        }
    }

    expect($resA)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($verLockIdx)->not->toBeNull()
        ->and($analysisLockIdx)->not->toBeNull()
        ->and($estLockIdx)->not->toBeNull()
        ->and($siblingCheckIdx)->not->toBeNull()
        ->and($verLockIdx)->toBeLessThan($analysisLockIdx)
        ->and($analysisLockIdx)->toBeLessThan($estLockIdx)
        ->and($estLockIdx)->toBeLessThan($siblingCheckIdx)
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Unreviewed);

    // Disjoint second selection verifies estB and promotes parent analysis to Approved under the same lock order.
    $resB = app(BulkMarkEstimatesReviewedAction::class)->execute($operator, [$estB], ProcessUuid::random());
    expect($resB)->toBe(['reviewed' => 1, 'skipped' => 0])
        ->and($analysis->fresh()->review_status)->toBe(ReviewStatus::Approved);
});
