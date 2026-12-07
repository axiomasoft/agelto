<?php

declare(strict_types=1);

use App\Enums\Llm\CoreLlmPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimateLlmPurpose;
use App\Services\Llm\LlmProviderFactory;
use App\Services\Llm\LlmRouteResolver;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;

function insertPolicyModel(string $modelKey, int $maxOutputTokens = 65536): int
{
    return (int) DB::table('llm_models')->insertGetId([
        'model_key' => $modelKey,
        'vendor' => 'gemini',
        'display_name' => $modelKey,
        'complexity_tier' => 'medium',
        'context_window_tokens' => 1048576,
        'max_output_tokens' => $maxOutputTokens,
        'pricing' => json_encode(['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1000000, 'output_per_1m' => 5000000], JSON_THROW_ON_ERROR),
    ]);
}

test('llm_routing_policies сортируются по priority ASC для эскалации', function (): void {
    $modelLow = insertPolicyModel('gemini-4-primary');
    $modelHigh = insertPolicyModel('gemini-4-fallback');

    DB::table('llm_routing_policies')->insert([
        [
            'document_type' => 'estimate',
            'purpose' => EstimateLlmPurpose::ExtractRows->value,
            'complexity_tier' => 'any',
            'priority' => 5,
            'model_id' => $modelHigh,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ],
        [
            'document_type' => 'estimate',
            'purpose' => EstimateLlmPurpose::ExtractRows->value,
            'complexity_tier' => 'any',
            'priority' => 0,
            'model_id' => $modelLow,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ],
    ]);

    $priorities = DB::table('llm_routing_policies')
        ->where('document_type', 'estimate')
        ->where('purpose', EstimateLlmPurpose::ExtractRows->value)
        ->where('is_active', true)
        ->orderBy('priority')
        ->pluck('priority')
        ->all();

    expect($priorities)->toBe([0, 5]);
});

test('неактивные политики не попадают в выборку активных кандидатов, точный document_type приоритетнее any', function (): void {
    $anyModel = insertPolicyModel('gemini-4-any');
    $exactModel = insertPolicyModel('gemini-4-exact');
    $inactiveModel = insertPolicyModel('gemini-4-inactive');

    DB::table('llm_routing_policies')->insert([
        [
            'document_type' => 'any',
            'purpose' => CoreLlmPurpose::Screening->value,
            'complexity_tier' => 'any',
            'priority' => 0,
            'model_id' => $anyModel,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ],
        [
            'document_type' => 'estimate',
            'purpose' => CoreLlmPurpose::Screening->value,
            'complexity_tier' => 'any',
            'priority' => 0,
            'model_id' => $exactModel,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ],
        [
            'document_type' => 'estimate',
            'purpose' => CoreLlmPurpose::Screening->value,
            'complexity_tier' => 'any',
            'priority' => 1,
            'model_id' => $inactiveModel,
            'input_mode' => 'windowed_structured',
            'is_active' => false,
        ],
    ]);

    $selected = DB::table('llm_routing_policies as p')
        ->join('llm_models as m', 'm.id', '=', 'p.model_id')
        ->where('p.purpose', CoreLlmPurpose::Screening->value)
        ->where('p.is_active', true)
        ->whereIn('p.document_type', ['estimate', 'any'])
        ->orderByRaw("CASE WHEN p.document_type = 'estimate' THEN 0 ELSE 1 END")
        ->orderBy('p.priority')
        ->pluck('m.model_key')
        ->all();

    expect($selected)->toBe(['gemini-4-exact', 'gemini-4-any']);
});

test('неизвестный driver провайдера бросает исключение и LlmRouteResolver требует типизированный DocumentScope', function (): void {
    expect(fn () => app(LlmProviderFactory::class)->forDriver('unknown-driver'))
        ->toThrow(RuntimeException::class);

    /** @phpstan-ignore-next-line намеренно нарушаем типизацию — негативный тест на семантику отказа */
    expect(fn () => app(LlmRouteResolver::class)->resolve('not-a-real-type', CoreLlmPurpose::Screening))
        ->toThrow(TypeError::class);
});

test('llm_routing_policies отвергает невалидные границы страниц и max_output_tokens <= 0', function (): void {
    $modelId = insertPolicyModel('gemini-4-bounds');

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'document_type' => 'estimate',
        'purpose' => EstimateLlmPurpose::ExtractRows->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
        'min_pages' => 10,
        'max_pages' => 5,
    ])))->toBe('23514');

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'document_type' => 'estimate',
        'purpose' => EstimateLlmPurpose::ExtractRows->value,
        'complexity_tier' => 'any',
        'priority' => 1,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
        'max_output_tokens' => 0,
    ])))->toBe('23514');
});
