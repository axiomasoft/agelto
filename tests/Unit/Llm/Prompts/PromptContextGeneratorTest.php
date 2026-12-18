<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\ControLlm\Prompts\PromptContextGenerator;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

test('блок не несёт PHP-синтаксиса контрактов — словари приходят из БД', function (): void {
    app(ParsingDictionarySeeder::class)->run();
    $generator = app(PromptContextGenerator::class);

    $block = $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows);

    foreach (['// --- Source:', 'final class', 'public function __construct', 'extends Data', '#[Description', '#[Alias'] as $marker) {
        expect($block)->not->toContain($marker);
    }
});

test('синонимы БД-словарей шага строк доезжают до блока в каноническом формате', function (): void {
    app(ParsingDictionarySeeder::class)->run();
    $generator = app(PromptContextGenerator::class);

    $block = $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows);

    expect($block)->toContain('estimate_column_headers:')
        ->and($block)->toContain('- position_no: «№ п/п», «N п/п», «№ пп», «No п/п», «№», «п/п», «№№ п/п»')
        ->and($block)->toContain('estimate_resource_types:')
        ->and($block)->toContain('- labor: «ЗП», «ОТ», «ОЗП», «ЗПМ»');
});

test('шаг без активных словарей или без алиасов даёт пустой блок, а не заголовок без содержимого', function (): void {
    $emptyDict = ParsingDictionary::factory()->create([
        'code' => 'empty_dict',
        'document_type' => 'estimate',
        'applies_to_steps' => [EstimatePromptStep::ExtractionDiscovery->value],
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $emptyDict->id,
        'canonical_key' => 'empty_entry',
        'aliases' => [],
    ]);

    $generator = app(PromptContextGenerator::class);

    expect($generator->renderForStep(CorePromptStep::ScreeningClassify->documentTypeScope(), CorePromptStep::ScreeningClassify))->toBe('')
        ->and($generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows))->toBe('')
        ->and($generator->renderForStep(EstimatePromptStep::ExtractionDiscovery->documentTypeScope(), EstimatePromptStep::ExtractionDiscovery))->toBe('');
});

test('словари и записи идут в строгом детерминированном порядке (sort_order, code/canonical_key)', function (): void {
    $second = ParsingDictionary::factory()->create([
        'code' => 'dict_b',
        'document_type' => 'estimate',
        'applies_to_steps' => [EstimatePromptStep::ExtractionRows->value],
        'sort_order' => 20,
    ]);
    $first = ParsingDictionary::factory()->create([
        'code' => 'dict_a',
        'document_type' => 'estimate',
        'applies_to_steps' => [EstimatePromptStep::ExtractionRows->value],
        'sort_order' => 10,
    ]);

    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $first->id,
        'canonical_key' => 'zeta',
        'aliases' => ['Z1'],
        'sort_order' => 20,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $first->id,
        'canonical_key' => 'alpha',
        'aliases' => ['A1'],
        'sort_order' => 10,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $second->id,
        'canonical_key' => 'beta',
        'aliases' => ['B1'],
        'sort_order' => 10,
    ]);

    $block = app(PromptContextGenerator::class)->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows);

    preg_match_all('/^(\S+):$/m', $block, $dictMatches);
    expect($dictMatches[1])->toBe(['dict_a', 'dict_b']);

    preg_match_all('/^- (\w+):/m', mb_substr($block, (int) mb_strpos($block, 'dict_a:'), (int) mb_strpos($block, 'dict_b:') - (int) mb_strpos($block, 'dict_a:')), $entryMatches);
    expect($entryMatches[1])->toBe(['alpha', 'zeta']);
});

test('вывод детерминирован между запусками (база rules_hash и implicit-cache префикса)', function (): void {
    app(ParsingDictionarySeeder::class)->run();
    $generator = app(PromptContextGenerator::class);

    expect($generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows))
        ->toBe($generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows));
});

test('rulesHash — стабильный sha256 системной части, чувствительный к содержимому', function (): void {
    $generator = app(PromptContextGenerator::class);

    $hash = $generator->rulesHash('система: правило A');

    expect($hash)->toBe(hash('sha256', 'система: правило A'))
        ->and(mb_strlen($hash))->toBe(64)
        ->and($generator->rulesHash('система: правило A'))->toBe($hash)
        ->and($generator->rulesHash('система: правило B'))->not->toBe($hash);
});

test('previewDictionary работает через репозиторий даже для неактивного словаря и сохраняет index_code/index_value', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    $headers = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $headers->update(['is_active' => false]);

    $generator = app(PromptContextGenerator::class);
    $preview = $generator->previewDictionary($headers);

    $step = EstimatePromptStep::ExtractionRows;
    expect($generator->renderForStep($step->documentTypeScope(), $step))->not->toContain('estimate_column_headers:')
        ->and($preview)->toContain('estimate_column_headers:')
        ->and($preview)->toContain('- index_code: «Индексы», «Индекс», «Ин»')
        ->and($preview)->toContain('- index_value: «Индексы», «Индекс», «Ин»');
});

test('generateForStep с candidateDictionary отклоняет несовместимый step/scope и совпадает с активацией байт-в-байт', function (): void {
    $generator = app(PromptContextGenerator::class);

    $matchingCandidate = ParsingDictionary::factory()->create([
        'code' => 'candidate_rows_dict',
        'document_type' => 'estimate',
        'applies_to_steps' => [EstimatePromptStep::ExtractionRows->value],
        'is_active' => false,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $matchingCandidate->id,
        'canonical_key' => 'active_key',
        'aliases' => ['Активный синоним'],
        'is_active' => true,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $matchingCandidate->id,
        'canonical_key' => 'inactive_key',
        'aliases' => ['Скрытый синоним'],
        'is_active' => false,
    ]);

    $preview = $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows, $matchingCandidate);
    $matchingCandidate->update(['is_active' => true]);
    $afterActivation = $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows);

    expect($preview)->toBe($afterActivation)
        ->and($preview)->toContain('Активный синоним')
        ->and($preview)->not->toContain('Скрытый синоним');

    $wrongStepDict = ParsingDictionary::factory()->create([
        'code' => 'wrong_step_dict',
        'document_type' => 'estimate',
        'applies_to_steps' => [CorePromptStep::ScreeningClassify->value],
        'is_active' => false,
    ]);
    $wrongScopeDict = ParsingDictionary::factory()->create([
        'code' => 'wrong_scope_dict',
        'document_type' => 'tech_spec',
        'applies_to_steps' => [EstimatePromptStep::ExtractionRows->value],
        'is_active' => false,
    ]);

    expect(fn () => $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows, $wrongStepDict))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $generator->renderForStep(EstimatePromptStep::ExtractionRows->documentTypeScope(), EstimatePromptStep::ExtractionRows, $wrongScopeDict))
        ->toThrow(InvalidArgumentException::class);
});
