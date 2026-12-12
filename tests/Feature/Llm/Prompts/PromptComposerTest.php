<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Models\Procurement\Ai\Correction;
use App\Repositories\Llm\ParsingDictionaryRepository;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Database\Factories\Llm\PromptFactory;

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

function promptComposer(): PromptComposer
{
    return app(PromptComposer::class);
}

test('compose() склеивает global → step-global → step в порядке priority ASC', function (): void {
    PromptFactory::new()->create(['key' => 'step-rule', 'step' => CorePromptStep::ScreeningClassify->value, 'content' => 'C: правило шага', 'priority' => 0, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'global-rule', 'step' => CorePromptStep::Global->value, 'content' => 'A: общее правило', 'priority' => 0, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'screening-global-rule', 'step' => CorePromptStep::ScreeningGlobal->value, 'content' => 'B: правило скрининга', 'priority' => 0, 'version' => 1]);

    $composed = promptComposer()->compose(CorePromptStep::ScreeningClassify);

    expect($composed->systemPart)->toBe("A: общее правило\n\n---\n\nB: правило скрининга\n\n---\n\nC: правило шага");
});

test('compose() внутри одного шага сортирует по priority ASC', function (): void {
    PromptFactory::new()->create(['key' => 'second', 'step' => CorePromptStep::Global->value, 'content' => 'второе', 'priority' => 5, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'first', 'step' => CorePromptStep::Global->value, 'content' => 'первое', 'priority' => 1, 'version' => 1]);

    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($composed->systemPart)->toBe("первое\n\n---\n\nвторое");
});

test('деактивированное правило выпадает из композиции и из prompt_version_set', function (): void {
    PromptFactory::new()->create(['key' => 'active-rule', 'step' => CorePromptStep::Global->value, 'content' => 'активное', 'priority' => 0, 'version' => 1, 'is_active' => true]);
    PromptFactory::new()->create(['key' => 'inactive-rule', 'step' => CorePromptStep::Global->value, 'content' => 'неактивное', 'priority' => 1, 'version' => 1, 'is_active' => false]);

    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($composed->systemPart)->toBe('активное')
        ->and($composed->promptVersionSet)->toBe(['active-rule' => 1])
        ->and($composed->promptVersionSet)->not->toHaveKey('inactive-rule');
});

test('у ключа берётся максимальная version среди активных', function (): void {
    PromptFactory::new()->create(['key' => 'rule', 'step' => CorePromptStep::Global->value, 'content' => 'версия 1', 'priority' => 0, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'rule', 'step' => CorePromptStep::Global->value, 'content' => 'версия 2', 'priority' => 0, 'version' => 2]);

    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($composed->systemPart)->toBe('версия 2')
        ->and($composed->promptVersionSet)->toBe(['rule' => 2]);
});

test('compose() добавляет блок словарей синонимов после правил', function (): void {
    PromptFactory::new()->create(['key' => 'rule', 'step' => CorePromptStep::Global->value, 'content' => 'правило', 'priority' => 0, 'version' => 1]);

    $dictionary = ParsingDictionary::factory()->create([
        'code' => 'estimate_column_headers',
        'document_type' => 'estimate',
        'applies_to_steps' => [EstimatePromptStep::ExtractionRows->value],
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $dictionary->id,
        'canonical_key' => 'position_no',
        'aliases' => ['№ п/п'],
    ]);

    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    expect($composed->systemPart)
        ->toStartWith('правило'.PHP_EOL.PHP_EOL.'---'.PHP_EOL.PHP_EOL.'Словари синонимов.')
        ->and($composed->systemPart)->toContain('estimate_column_headers:')
        ->and($composed->systemPart)->toContain('- position_no: «№ п/п»');
});

test('шаг без словарей не добавляет пустого разделителя к правилам', function (): void {
    PromptFactory::new()->create(['key' => 'rule', 'step' => CorePromptStep::Global->value, 'content' => 'правило', 'priority' => 0, 'version' => 1]);

    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($composed->systemPart)->toBe('правило');
});

test('compose() без правил и без схем возвращает пустую системную часть с детерминированным rules_hash', function (): void {
    $composed = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    expect($composed->systemPart)->toBe('')
        ->and($composed->rulesHash)->toBe(hash('sha256', ''))
        ->and($composed->promptVersionSet)->toBe([]);
});

test('compose() детерминирован между вызовами (база rules_hash/implicit-cache)', function (): void {
    PromptFactory::new()->create(['key' => 'rule', 'step' => CorePromptStep::Global->value, 'content' => 'правило', 'priority' => 0, 'version' => 1]);

    $first = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);
    $second = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($first->systemPart)->toBe($second->systemPart)
        ->and($first->rulesHash)->toBe($second->rulesHash);
});

test('PromptReadRepository отдает приоритет точному document_type перед any даже при меньшей version', function (): void {
    PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'domain-override-rule',
        'step' => CorePromptStep::Global->value,
        'content' => 'wildcard any v10',
        'priority' => 0,
        'version' => 10,
        'is_active' => true,
    ]);
    PromptFactory::new()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'key' => 'domain-override-rule',
        'step' => CorePromptStep::Global->value,
        'content' => 'exact estimate v1',
        'priority' => 0,
        'version' => 1,
        'is_active' => true,
    ]);

    $repository = app(PromptReadRepository::class);
    $forEstimate = $repository->activeForSteps([CorePromptStep::Global], AiDocumentType::Estimate);
    $forAny = $repository->activeForSteps([CorePromptStep::Global], DocumentTypeScope::Any);

    expect($forEstimate)->toHaveCount(1)
        ->and($forEstimate->first()->content)->toBe('exact estimate v1')
        ->and($forEstimate->first()->version)->toBe(1)
        ->and($forAny)->toHaveCount(1)
        ->and($forAny->first()->content)->toBe('wildcard any v10')
        ->and(promptComposer()->compose(EstimatePromptStep::ExtractionGlobal)->systemPart)->toBe('exact estimate v1')
        ->and(promptComposer()->compose(CorePromptStep::ScreeningClassify)->systemPart)->toBe('wildcard any v10');
});

test('правила с одинаковым step и priority детерминированно сортируются по key независимо от порядка вставки', function (): void {
    PromptFactory::new()->create(['key' => 'alpha', 'step' => CorePromptStep::Global->value, 'content' => 'правило alpha', 'priority' => 0, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'beta', 'step' => CorePromptStep::Global->value, 'content' => 'правило beta', 'priority' => 0, 'version' => 1]);

    $firstOrder = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    Prompt::query()->delete();

    PromptFactory::new()->create(['key' => 'beta', 'step' => CorePromptStep::Global->value, 'content' => 'правило beta', 'priority' => 0, 'version' => 1]);
    PromptFactory::new()->create(['key' => 'alpha', 'step' => CorePromptStep::Global->value, 'content' => 'правило alpha', 'priority' => 0, 'version' => 1]);

    $secondOrder = promptComposer()->compose(EstimatePromptStep::ExtractionGlobal);

    expect($firstOrder->systemPart)->toBe("правило alpha\n\n---\n\nправило beta")
        ->and($secondOrder->systemPart)->toBe($firstOrder->systemPart)
        ->and($secondOrder->rulesHash)->toBe($firstOrder->rulesHash)
        ->and(mb_strlen($secondOrder->rulesHash))->toBe(64);
});

test('compose() с candidatePrompt отклоняет несовместимый step/document_type и соблюдает prod-приоритет (байт-в-байт с активацией)', function (): void {
    PromptFactory::new()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'key' => 'shared-rule',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'exact estimate v1',
        'priority' => 0,
        'version' => 1,
        'is_active' => true,
    ]);

    // Кандидат any v10 при наличии активного exact estimate v1 после активации проигрывает exact-scope.
    $anyCandidate = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'shared-rule',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'wildcard any v10',
        'priority' => 0,
        'version' => 10,
        'is_active' => false,
    ]);

    $previewAny = promptComposer()->compose(EstimatePromptStep::ExtractionRows, candidatePrompt: $anyCandidate);
    $anyCandidate->update(['is_active' => true]);
    $afterActivationAny = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    expect($previewAny->systemPart)->toBe($afterActivationAny->systemPart)
        ->and($previewAny->rulesHash)->toBe($afterActivationAny->rulesHash)
        ->and($previewAny->systemPart)->toBe('exact estimate v1');

    // Кандидат exact estimate v2 выигрывает у exact estimate v1 и при preview, и после активации.
    $exactCandidate = PromptFactory::new()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'key' => 'shared-rule',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'exact estimate v2',
        'priority' => 0,
        'version' => 2,
        'is_active' => false,
    ]);
    $previewExact = promptComposer()->compose(EstimatePromptStep::ExtractionRows, candidatePrompt: $exactCandidate);
    $exactCandidate->update(['is_active' => true]);
    $afterActivationExact = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    expect($previewExact->systemPart)->toBe($afterActivationExact->systemPart)
        ->and($previewExact->rulesHash)->toBe($afterActivationExact->rulesHash)
        ->and($previewExact->systemPart)->toBe('exact estimate v2');

    // Несовместимый step и document_type отвергаются.
    $wrongStep = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'wrong-step-rule',
        'step' => CorePromptStep::ScreeningClassify->value,
        'content' => 'screening',
        'is_active' => false,
    ]);
    $wrongScope = PromptFactory::new()->create([
        'scope_key' => 'tech_spec',
        'key' => 'wrong-scope-rule',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'tech spec',
        'is_active' => false,
    ]);

    expect(fn () => promptComposer()->compose(EstimatePromptStep::ExtractionRows, candidatePrompt: $wrongStep))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => promptComposer()->compose(EstimatePromptStep::ExtractionRows, candidatePrompt: $wrongScope))
        ->toThrow(InvalidArgumentException::class);
});

test('compose() включает переиспользуемые коррекции оператора для типа документа и меняет rules_hash', function (): void {
    PromptFactory::new()->create([
        'key' => 'base-rule',
        'step' => CorePromptStep::Global->value,
        'content' => 'Базовое правило',
        'priority' => 0,
        'version' => 1,
    ]);

    $withoutCorrections = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    Correction::factory()->create([
        'document_type' => AiDocumentType::Estimate->value,
        'field_path' => 'estimates[0].total_amount',
        'content' => 'Неверная сумма без НДС',
        'hint' => null,
        'is_reusable' => true,
    ]);
    Correction::factory()->create([
        'document_type' => AiDocumentType::Estimate->value,
        'field_path' => null,
        'content' => 'Исходное замечание',
        'hint' => 'Всегда различай базисные и текущие цены',
        'is_reusable' => true,
    ]);
    Correction::factory()->create([
        'document_type' => AiDocumentType::Estimate->value,
        'field_path' => 'estimates[0].number',
        'content' => 'Разовая коррекция не должна попадать в промт',
        'hint' => null,
        'is_reusable' => false,
    ]);
    Correction::factory()->create([
        'document_type' => AiDocumentType::TechSpec->value,
        'field_path' => null,
        'content' => 'Чужой тип документа',
        'hint' => null,
        'is_reusable' => true,
    ]);

    $withCorrections = promptComposer()->compose(EstimatePromptStep::ExtractionRows);

    expect($withCorrections->systemPart)
        ->toContain("Базовое правило\n\n---\n\nReusable operator corrections:")
        ->toContain('- [estimates[0].total_amount] Неверная сумма без НДС')
        ->toContain('- Всегда различай базисные и текущие цены')
        ->not->toContain('Разовая коррекция не должна попадать в промт')
        ->not->toContain('Чужой тип документа')
        ->and($withCorrections->rulesHash)->not->toBe($withoutCorrections->rulesHash);

    $excluded = promptComposer()->compose(EstimatePromptStep::ExtractionRows, includeCorrections: false);
    expect($excluded->systemPart)->toBe($withoutCorrections->systemPart)
        ->and($excluded->rulesHash)->toBe($withoutCorrections->rulesHash);

    $screening = promptComposer()->compose(CorePromptStep::ScreeningClassify);
    expect($screening->systemPart)
        ->not->toContain('Reusable operator corrections:')
        ->not->toContain('Неверная сумма без НДС')
        ->not->toContain('Всегда различай базисные и текущие цены');
});

test('область вне реестра Agelto не попадает в промпт и отклоняется при предпросмотре', function (): void {
    $foreign = PromptFactory::new()->create([
        'scope_key' => 'not-a-real-type',
        'key' => 'foreign-rule',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'Не применять в сметах',
    ]);

    $step = EstimatePromptStep::ExtractionRows;
    $composed = promptComposer()->compose($step);
    expect($composed->systemPart)->not->toContain($foreign->content)
        ->and($composed->promptVersionSet)->not->toHaveKey($foreign->key)
        ->and(fn () => promptComposer()->compose($step, candidatePrompt: $foreign))
        ->toThrow(InvalidArgumentException::class, "scope_key 'not-a-real-type'");
});
