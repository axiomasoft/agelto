<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CoreLlmPurpose;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;

/** Проверяет ограничения оси document_type/step на уровне PHP BackedEnum и таблиц БД (без PG ENUM). */
test('битый document_type и step отвергаются PHP BackedEnum', function (): void {
    expect(fn () => AiDocumentType::from('not-a-real-type'))->toThrow(ValueError::class)
        ->and(fn () => DocumentTypeScope::from('not-a-real-type'))->toThrow(ValueError::class)
        ->and(fn () => AnalysisStep::from('not-a-real-step'))->toThrow(ValueError::class);
});

test('коррекция без document_type не создаётся — БД отклоняет NULL', function (): void {
    expect(fn () => Correction::factory()->create(['document_type' => null]))
        ->toThrow(QueryException::class);
});

function documentAxisModelId(): int
{
    return DB::table('llm_models')->insertGetId([
        'model_key' => 'gemini-4-axis-test',
        'vendor' => 'gemini',
        'display_name' => 'Gemini 4 Axis Test',
        'complexity_tier' => 'triage',
        'context_window_tokens' => 1048576,
        'max_output_tokens' => 65536,
        'pricing' => json_encode(['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1000000, 'output_per_1m' => 5000000], JSON_THROW_ON_ERROR),
    ]);
}

test('llm_routing_policies проверяет длину осей и уникальность (document_type, purpose, complexity_tier, priority)', function (): void {
    $modelId = documentAxisModelId();

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'scope_key' => '',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ])))->toBe('23514');

    DB::table('llm_routing_policies')->insert([
        'scope_key' => 'any',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'scope_key' => 'any',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ])))->toBe('23505');

    $purpose = CoreLlmPurpose::Screening->value;
    $foreign = DB::table('llm_routing_policies')->insertGetId([
        'scope_key' => 'not-a-real-type',
        'purpose' => $purpose,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ]);
    $policies = app(LlmRoutingPolicyRepository::class);
    expect($policies->candidatesFor('not-a-real-type', $purpose, 'medium')->modelKeys())->toContain($foreign)
        ->and($policies->candidatesFor('estimate', $purpose, 'medium')->modelKeys())->not->toContain($foreign);
});

test('реестр промптов разрешает any и конкретный тип, отвергает неизвестную область', function (): void {
    $registry = app(DocumentAnalyzerRegistry::class);
    expect($registry->documentType('any'))->toBe(DocumentTypeScope::Any)
        ->and($registry->documentType('estimate'))->toBe(AiDocumentType::Estimate)
        ->and(fn () => $registry->documentType('not-a-real-type'))->toThrow(RuntimeException::class, 'Unknown document_type');
});

test('тип эталона и тип владельца проверяются раздельно до записи', function (): void {
    $fixture = Fixture::factory()->make();
    foreach (['document_type', 'owner_document_type'] as $field) {
        expect(fn () => $fixture->setAttribute($field, 'not-a-real-type'))->toThrow(ValueError::class);
    }
    expect($fixture->document_type)->toBe(AiDocumentType::Estimate)
        ->and($fixture->owner_document_type)->toBe(AiDocumentType::Estimate)
        ->and(Fixture::query()->where('code', $fixture->code)->exists())->toBeFalse();
});

test('оценка отклоняет неизвестную задачу до выборки датасета и создания прогона', function (): void {
    $before = DB::table('prc_ai_eval_runs')->count();
    $this->artisan('estimate:eval:run', ['--task' => 'not-a-real-step', '--dry-run' => true])
        ->expectsOutputToContain('Неизвестный --task=not-a-real-step')
        ->assertExitCode(1);
    expect(fn () => app(GoldenEvalGateService::class)->run(task: 'not-a-real-step', dryRun: true))
        ->toThrow(UnexpectedValueException::class, 'Неизвестный --task')
        ->and(DB::table('prc_ai_eval_runs')->count())->toBe($before);
});

test('оценка выводит область из задачи для скрининга и извлечения', function (): void {
    $gate = app(GoldenEvalGateService::class);
    foreach (['screening' => 'any', 'extraction' => 'estimate'] as $task => $type) {
        $result = $gate->run(task: $task, dryRun: true, force: true);
        $run = $result['run']->refresh();
        expect($run->task)->toBe($task)->and($run->document_type)->toBe($type);
    }
});

test('битый document_type отвергается БД на prc_ai_analyses', function (): void {
    expect(fn () => DB::transaction(fn () => Analysis::factory()->create(['document_type' => 'not-a-real-type'])))
        ->toThrow(QueryException::class, 'prc_ai_analyses_document_type_check');
});

test('битый document_type отвергается БД на prc_ai_corrections', function (): void {
    expect(fn () => DB::transaction(fn () => Correction::factory()->create(['document_type' => 'not-a-real-type'])))
        ->toThrow(QueryException::class, 'prc_ai_corrections_document_type_check');
});

test('битый document_type отвергается БД на prc_ai_dataset_examples', function (): void {
    expect(fn () => DB::transaction(fn () => DatasetExample::factory()->create(['document_type' => 'not-a-real-type'])))
        ->toThrow(QueryException::class, 'prc_ai_dataset_examples_document_type_check');
});

test('битый document_type отвергается БД на prc_ai_eval_runs', function (): void {
    expect(fn () => DB::transaction(fn () => EvalRun::factory()->create(['document_type' => 'not-a-real-type'])))
        ->toThrow(QueryException::class, 'prc_ai_eval_runs_document_type_check');
});

test('битый document_type отвергается БД на prc_ai_fixtures', function (): void {
    expect(fn () => DB::transaction(fn () => DB::table('prc_ai_fixtures')->insert([
        ...Fixture::factory()->make()->getAttributes(),
        'document_type' => 'not-a-real-type',
    ])))
        ->toThrow(QueryException::class, 'prc_ai_fixtures_document_type_check');
});

test('битый owner_document_type отвергается БД на prc_ai_fixtures', function (): void {
    expect(fn () => DB::transaction(fn () => DB::table('prc_ai_fixtures')->insert([
        ...Fixture::factory()->make()->getAttributes(),
        'owner_document_type' => 'not-a-real-type',
    ])))
        ->toThrow(QueryException::class, 'prc_ai_fixtures_owner_document_type_check');
});

test('битый task отвергается БД на prc_ai_dataset_examples', function (): void {
    expect(fn () => DB::transaction(fn () => DatasetExample::factory()->create(['task' => 'not-a-real-step'])))
        ->toThrow(QueryException::class, 'prc_ai_dataset_examples_task_check');
});

test('битый task отвергается БД на prc_ai_eval_runs', function (): void {
    expect(fn () => DB::transaction(fn () => EvalRun::factory()->create(['task' => 'not-a-real-step'])))
        ->toThrow(QueryException::class, 'prc_ai_eval_runs_task_check');
});

test('ColumnMapper выбирает активную политику своего scope_key или any после переноса схемы', function (): void {
    $catalog = app(AnalysisCatalogRepository::class);
    $policy = [
        'model_id' => documentAxisModelId(),
        'input_mode' => 'windowed_structured',
        'purpose' => TaskPurpose::ColumnMapper->value,
        'scope_key' => 'estimate',
    ];
    $routes = DB::table('llm_routing_policies');
    $routes->insert([...$policy, 'purpose' => CoreLlmPurpose::Screening->value]);
    $routes->insert([...$policy, 'is_active' => false]);
    $routes->insert([...$policy, 'scope_key' => 'tech_spec']);

    expect($catalog->hasColumnMapperPolicy('estimate'))->toBeFalse()
        ->and($catalog->hasColumnMapperPolicy('tech_spec'))->toBeTrue();

    $routes->insert([...$policy, 'scope_key' => 'any']);
    expect($catalog->hasColumnMapperPolicy('estimate'))->toBeTrue();
});
