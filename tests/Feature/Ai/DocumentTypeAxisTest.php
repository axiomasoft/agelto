<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\CoreLlmPurpose;
use ControLlm\Domain\Enums\DocumentTypeScope;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Models\Procurement\Ai\Correction;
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

test('llm_routing_policies проверяет длину осей и уникальность (document_type, purpose, complexity_tier, priority)', function (): void {
    $modelId = DB::table('llm_models')->insertGetId([
        'model_key' => 'gemini-4-axis-test',
        'vendor' => 'gemini',
        'display_name' => 'Gemini 4 Axis Test',
        'complexity_tier' => 'triage',
        'context_window_tokens' => 1048576,
        'max_output_tokens' => 65536,
        'pricing' => json_encode(['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1000000, 'output_per_1m' => 5000000], JSON_THROW_ON_ERROR),
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'document_type' => '',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ])))->toBe('23514');

    DB::table('llm_routing_policies')->insert([
        'document_type' => 'any',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ]);

    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'document_type' => 'any',
        'purpose' => CoreLlmPurpose::Screening->value,
        'complexity_tier' => 'any',
        'priority' => 0,
        'model_id' => $modelId,
        'input_mode' => 'windowed_structured',
    ])))->toBe('23505');
});
