<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Ai\Analyses\RelationManagers\CorrectionsRelationManager;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Process\WorkItem;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

function analysisResourceOperator(): User
{
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);

    return $operator;
}

/**
 * @param  list<string>  $tags
 * @return array<string, mixed>
 */
function screeningEnvelope(
    string $summary = 'Смета на строительные работы',
    array $tags = ['строительство'],
    AiDocumentType $documentType = AiDocumentType::Estimate,
    EstimateCardinality $cardinality = EstimateCardinality::Single,
    ScreeningDisposition $disposition = ScreeningDisposition::Extract,
    ScreeningDecisionReason $reason = ScreeningDecisionReason::AnalyzerAvailable,
): array {
    return [
        'schema_version' => 2,
        'screening' => [
            'confidence' => 0.91,
            'summary' => $summary,
            'estimate_cardinality' => $cardinality->value,
            'tags' => $tags,
            'classification_note' => $documentType === AiDocumentType::Unknown ? 'Не удалось определить тип' : null,
            'page_count_estimate' => 4,
        ],
        'decision' => [
            'disposition' => $disposition->value,
            'reason' => $reason->value,
            'extraction_dispatched' => $disposition === ScreeningDisposition::Extract,
        ],
    ];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function screeningAnalysis(array $attributes = []): Analysis
{
    return Analysis::factory()->create([
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => screeningEnvelope(),
        ...$attributes,
    ]);
}

test('оператор видит v2 классификацию и backend-решение на списке и карточке', function (): void {
    actingAs(analysisResourceOperator());

    $analysis = screeningAnalysis();

    Livewire::test(ListAnalyses::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$analysis])
        ->assertTableColumnStateSet('screening_cardinality', EstimateCardinality::Single->value, record: $analysis)
        ->assertTableColumnStateSet('screening_disposition', ScreeningDisposition::Extract->value, record: $analysis)
        ->assertTableColumnStateSet('screening_summary', 'Смета на строительные работы', record: $analysis);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->getKey()])
        ->assertSuccessful()
        ->assertActionHidden('finalPrompt')
        ->assertSee('Полный результат')
        ->assertSee('Что найдено в документе')
        ->assertSee('Смета на строительные работы')
        ->assertSee('Оценка количества страниц')
        ->assertSee('Дальнейшая обработка')
        ->assertSee('Доступен разбор документа')
        ->assertSee('строительство')
        ->assertDontSee('"schema_version"')
        ->assertDontSee('"analyzer_available"');
});

test('карточка показывает данные публикации смет с подписями', function (): void {
    actingAs(analysisResourceOperator());
    $runId = '20c1325a-6191-46cf-9ebe-6a9cabb1793c';
    $checksum = hash('sha256', 'analysis publication');
    $analysis = Analysis::factory()->create([
        'step' => AnalysisStep::Extraction,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => ['schema_version' => 3, 'analysis_run_id' => $runId, 'publication_digest' => $checksum],
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Публикация смет')
        ->assertSee('Идентификатор прогона')
        ->assertSee($runId)
        ->assertSee('Контрольная сумма публикации')
        ->assertSee($checksum)
        ->assertDontSee('"publication_digest"');
});

test('точный тег-якорь и поиск summary/tag не захватывают неактивные прогоны', function (): void {
    actingAs(analysisResourceOperator());

    $target = screeningAnalysis([
        'result' => screeningEnvelope(summary: 'Уникальная смета для поиска', tags: ['якорь', 'стройка']),
    ]);
    $other = screeningAnalysis([
        'result' => screeningEnvelope(summary: 'Другой документ', tags: ['другое']),
    ]);
    $superseded = screeningAnalysis([
        'result' => screeningEnvelope(summary: 'Уникальная смета для поиска', tags: ['якорь']),
        'superseded_at' => now(),
    ]);

    Livewire::test(ListAnalyses::class)
        ->filterTable('screening_tag', ['value' => 'якорь'])
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other, $superseded])
        ->removeTableFilter('screening_tag')
        ->searchTable('Уникальная')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other, $superseded])
        ->searchTable('якорь')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other, $superseded]);

    $detail = get(AnalysisResource::getUrl('view', ['record' => $target]))->assertOk();
    $links = new Crawler($detail->getContent());
    expect($links->selectLink('стройка')->count())->toBe(1);
    $tagLink = $links->selectLink('якорь')->link()->getUri();
    get($tagLink)->assertOk()
        ->assertSee('.table.records.'.$target->id.'"', escape: false)
        ->assertDontSee('.table.records.'.$other->id.'"', escape: false)
        ->assertDontSee('.table.records.'.$superseded->id.'"', escape: false);
});

test('ссылка результатов в карточке документа открывает список анализов только этого документа', function (): void {
    actingAs(analysisResourceOperator());
    $target = screeningAnalysis();
    $other = screeningAnalysis();
    $document = $target->documentVersion->document;

    $detail = get(DocumentResource::getUrl('view', ['record' => $document]))->assertOk();
    $resultsLink = (new Crawler($detail->getContent()))->selectLink('Результаты анализа')->link()->getUri();
    get($resultsLink)->assertOk()
        ->assertSee('.table.records.'.$target->id.'"', escape: false)
        ->assertDontSee('.table.records.'.$other->id.'"', escape: false);
});

test('enum-фильтры screening используют точные активные indexed поля', function (string $filter, string $value): void {
    actingAs(analysisResourceOperator());

    $target = screeningAnalysis([
        'document_type' => AiDocumentType::Estimate->value,
        'result' => screeningEnvelope(
            cardinality: EstimateCardinality::Multiple,
            disposition: ScreeningDisposition::Extract,
            reason: ScreeningDecisionReason::AnalyzerAvailable,
        ),
    ]);
    $other = screeningAnalysis([
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => screeningEnvelope(
            summary: 'Техническое задание',
            tags: ['тз'],
            documentType: AiDocumentType::TechSpec,
            cardinality: EstimateCardinality::None,
            disposition: ScreeningDisposition::Retain,
            reason: ScreeningDecisionReason::KnownTypeNoAnalyzer,
        ),
    ]);

    Livewire::test(ListAnalyses::class)
        ->filterTable($filter, $value)
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other]);
})->with([
    'type' => ['screening_document_type', AiDocumentType::Estimate->value],
    'cardinality' => ['screening_cardinality', EstimateCardinality::Multiple->value],
    'disposition' => ['screening_disposition', ScreeningDisposition::Extract->value],
    'reason' => ['screening_reason', ScreeningDecisionReason::AnalyzerAvailable->value],
]);

test('legacy или повреждённый envelope показывает placeholder и raw JSON остаётся аудитом', function (): void {
    actingAs(analysisResourceOperator());

    $analysis = screeningAnalysis([
        'result' => ['description' => '<script>alert(1)</script>', 'tags' => ['устаревший']],
        'superseded_at' => now(),
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->getKey()])
        ->assertSuccessful()
        ->assertSee('Результат сохранён в неподдерживаемом или повреждённом формате.')
        ->assertDontSee('устаревший')
        ->callAction(TestAction::make('downloadOriginalResult')->schemaComponent('result_unreadable'))
        ->assertFileDownloaded("analysis-{$analysis->id}-result.json");
});

test('summary с HTML-подобным текстом экранируется при показе', function (): void {
    actingAs(analysisResourceOperator());

    $analysis = screeningAnalysis([
        'result' => screeningEnvelope(summary: '<script>alert(1)</script>'),
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->getKey()])
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSee('<script>alert(1)</script>', escape: false);
});

test('список analyses не получает N+1 при росте числа v2 строк', function (): void {
    actingAs(analysisResourceOperator());

    screeningAnalysis();
    Livewire::test(ListAnalyses::class)->assertSuccessful();

    DB::enableQueryLog();
    Livewire::test(ListAnalyses::class)->assertSuccessful();
    $fewRowsQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    Analysis::factory()->count(30)->create([
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => screeningEnvelope(),
    ]);
    DB::flushQueryLog();

    Livewire::test(ListAnalyses::class)->assertSuccessful();
    $manyRowsQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($manyRowsQueryCount)->toBe($fewRowsQueryCount);
});

test('пользователь без analysis.view_any не открывает список или карточку', function (): void {
    $guest = User::factory()->create();
    $analysis = screeningAnalysis();
    actingAs($guest);

    expect(AnalysisResource::canViewAny())->toBeFalse()
        ->and(AnalysisResource::canView($analysis))->toBeFalse();

    get(AnalysisResource::getUrl('index'))->assertForbidden();
    get(AnalysisResource::getUrl('view', ['record' => $analysis]))->assertForbidden();
});

test('оператор атомарно проверяет и отклоняет screening без gold, аналитик не может отправить эти действия', function (): void {
    $operator = analysisResourceOperator();
    actingAs($operator);
    $analysis = screeningAnalysis();
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->callAction('approve')
        ->assertNotified('Анализ отмечен проверенным');
    expect($analysis->refresh()->review_status->value)->toBe('approved')
        ->and($analysis->reviewed_by)->toBe($operator->id)
        ->and(DatasetExample::query()->where('analysis_id', $analysis->id)->count())->toBe(0);
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->callAction('rejectWithCorrection', [
            'field_path' => '', 'reason' => CorrectionReason::Other->value,
            'content' => 'Проверить классификацию', 'is_reusable' => false,
        ])
        ->assertNotified('Коррекция сохранена');
    expect($analysis->refresh()->review_status->value)->toBe('rejected')
        ->and(Correction::query()->where('analysis_id', $analysis->id)->count())->toBe(1);
    Livewire::test(CorrectionsRelationManager::class, ['ownerRecord' => $analysis, 'pageClass' => ViewAnalysis::class])
        ->assertSee('Исправления анализа')
        ->assertSee('Причина исправления')
        ->assertSee('Другая причина')
        ->assertSee('Описание ошибки')
        ->assertSee('Проверить классификацию')
        ->assertSee('Только этот документ')
        ->assertSee('Не применено')
        ->assertSee('Добавлено');

    $reader = User::factory()->create();
    $reader->assignRole(AnalystRole::class);
    actingAs($reader);
    $page = Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertActionHidden('approve')->assertActionHidden('rejectWithCorrection');
    // Bypass the testing helper's visibility assertion, not Filament's server authorization.
    $page->call('mountAction', 'approve')->call('callMountedAction')
        ->call('mountAction', 'rejectWithCorrection')->call('callMountedAction');
    expect($analysis->refresh()->review_status->value)->toBe('rejected')
        ->and($analysis->reviewed_by)->toBe($operator->id)
        ->and(Correction::query()->where('analysis_id', $analysis->id)->count())->toBe(1)
        ->and(DatasetExample::query()->where('analysis_id', $analysis->id)->count())->toBe(0);
});

test('карточка анализа показывает кнопку скачивания файла с площадки и скрывает пустые служебные поля', function (): void {
    actingAs(analysisResourceOperator());

    $url = 'https://procurement.example.test/filestore/public/estimate.xlsx';
    $analysis = screeningAnalysis();
    $analysis->documentVersion->document->update([
        'source_url' => $url,
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertActionVisible('downloadDocument')
        ->assertSee('Скачать с площадки')
        ->assertSeeHtml('href="'.$url.'"')
        ->assertDontSee('Версия формата результата')
        ->assertDontSee('Комментарий оператора')
        ->assertDontSee('Последняя ошибка');
});

function createAnalysisWithBlockedWork(string $blockedReason, ?string $lastErrorCode = null, ?string $attemptErrorCode = null): array
{
    $recipe = AiFixtures::recipe();
    $representation = DocumentRepresentation::factory()->create([
        'preparation_recipe_hash' => $recipe->preparationHash->hex,
        'kind' => RepresentationKind::Text,
        'mime' => 'text/plain',
        'coverage_manifest' => '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"complete":true}',
    ]);
    $version = $representation->version;
    $document = $version->document;
    Storage::disk($version->disk)->put($version->storage_path, 'fixture-content');

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $representation->id,
        representationHash: new ContentHash($representation->content_hash),
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $document->head_generation,
        expectedAnalysisGeneration: $version->analysis_generation + 1,
        requestedReason: 'fixture',
    );
    app(AnalysisRepository::class)->startPreparedRunLocked(documentId: $document->id, run: $run);

    $screeningWork = new WorkId(LedgerFixtures::uuid());
    $blockedWork = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($run, $screeningWork, $blockedWork): void {
        $works = app(WorkStoreRepository::class);
        $works->storeWork(new StoreWorkData(
            id: $screeningWork,
            input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
        $works->storeWork(new StoreWorkData(
            id: $blockedWork,
            input: new DocumentExtractionInput($run->id, $run->recipe->hash),
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    WorkItem::query()->whereKey($screeningWork->value->value)->update([
        'state' => WorkState::Succeeded->value,
    ]);
    WorkItem::query()->whereKey($blockedWork->value->value)->update([
        'analysis_run_id' => $run->id->value,
        'state' => WorkState::Blocked->value,
        'reason_code' => $blockedReason,
        'last_error_code' => $lastErrorCode ?? $blockedReason,
    ]);

    if ($attemptErrorCode !== null) {
        DB::table('prc_process_attempts')->insert([
            'id' => (string) Str::uuid(),
            'work_id' => $blockedWork->value->value,
            'generation' => 1,
            'owner_token_fingerprint' => DB::raw("decode('".hash('sha256', 'fixture-owner')."', 'hex')"),
            'handler_version' => ExtractionRuntimeFixtures::VERSION,
            'started_at' => now(),
            'finished_at' => now(),
            'terminal_kind' => 'blocked',
            'error_code' => $attemptErrorCode,
            'worker_host' => 'fixture-host',
            'worker_pid' => 1234,
        ]);
    }

    $analysis = Analysis::factory()->create([
        'document_version_id' => $run->documentVersionId,
        'analysis_run_id' => $run->id->value,
        'step' => AnalysisStep::Screening,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => screeningEnvelope(),
    ]);

    return [$analysis, $blockedWork->value->value, $run];
}

test('список анализов показывает заблокированные разборы с причиной, фильтром проблемных и ручным перезапуском', function (): void {
    $operator = analysisResourceOperator();
    actingAs($operator);

    $healthy = screeningAnalysis();
    ScreeningRuntimeFixtures::bind();
    $sync = app(ProcessAuthoritySync::class);
    $sync->ensureBaseline();
    ExecutionFixtures::ensureWorkScopes(StageCode::Extraction, 'manual');
    $sync->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    $sync->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    $sync->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    [$policyBlocked, $policyWorkId, $run] = createAnalysisWithBlockedWork(BlockedReason::PolicyReview->value, attemptErrorCode: 'timeout');
    [$ingestBlocked] = createAnalysisWithBlockedWork(BlockedReason::DocumentQuality->value, lastErrorCode: 'ingest_invalid_input', attemptErrorCode: 'ingest_invalid_input');
    [$invalidResp] = createAnalysisWithBlockedWork(BlockedReason::AiResponseInvalid->value);

    $profile = AnalysisProviderConnection::requestProfile();
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        context: $run->recipe->llm,
        origin: 'https://fixture.test',
        pricing: FinancialFixtures::pricing(),
        periodId: LedgerFixtures::uuid()->value,
        profile: $profile,
        apiKey: 'fixture-only',
    ), preferred: true);

    // Фильтр «Проблемные / Нераспарсенные» отображает только проблемные записи.
    Livewire::test(ListAnalyses::class)
        ->filterTable('problematic', ['isActive' => true])
        ->assertCanSeeTableRecords([$policyBlocked, $ingestBlocked, $invalidResp])
        ->assertCanNotSeeTableRecords([$healthy])
        ->filterTable('blocked_reason', 'ingest_invalid_input')
        ->assertCanSeeTableRecords([$ingestBlocked])
        ->assertTableColumnStateSet('failure_reason', 'Невалидный вход (ingest_invalid_input)', record: $ingestBlocked)
        ->assertCanNotSeeTableRecords([$policyBlocked, $invalidResp, $healthy])
        ->removeTableFilter('blocked_reason')
        ->filterTable('blocked_reason', BlockedReason::PolicyReview->value)
        ->assertCanSeeTableRecords([$policyBlocked])
        ->assertCanNotSeeTableRecords([$ingestBlocked, $invalidResp, $healthy]);

    // Карточка проблемного анализа показывает секцию «Ошибка выполнения» и код ошибки.
    Livewire::test(ViewAnalysis::class, ['record' => $ingestBlocked->id])
        ->assertSuccessful()
        ->assertSee('Ошибка выполнения')
        ->assertSee('ingest_invalid_input');

    // Ручной перезапуск на строке таблицы доступен оператору, отменяет blocked-работу и ставит повтор в очередь.
    $this->app->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);
    Livewire::test(ListAnalyses::class)
        ->assertTableActionVisible('rerun', $policyBlocked)
        ->assertTableActionHidden('rerun', $healthy)
        ->callTableAction('rerun', $policyBlocked)
        ->assertNotified('Повторный разбор поставлен в очередь');

    expect(DB::table('prc_process_work')->where('id', $policyWorkId)->soleValue('state'))->toBe(WorkState::Cancelled->value)
        ->and(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1);

    // Аналитик без права update не видит действие rerun.
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    Livewire::test(ListAnalyses::class)
        ->assertTableActionHidden('rerun', $ingestBlocked);
});
