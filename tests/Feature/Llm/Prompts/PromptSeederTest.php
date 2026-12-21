<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Database\Factories\Llm\PromptFactory;
use Database\Seeders\PromptSeeder;

test('сидер создаёт по одной активной protected-записи на каждое значение PromptStep', function (): void {
    app(PromptSeeder::class)->run();

    expect(Prompt::query()->count())->toBe(count([...CorePromptStep::cases(), ...EstimatePromptStep::cases(), ...TechSpecPromptStep::cases(), ...ContractDraftPromptStep::cases()]));

    foreach ([...CorePromptStep::cases(), ...EstimatePromptStep::cases(), ...TechSpecPromptStep::cases(), ...ContractDraftPromptStep::cases()] as $step) {
        $prompt = Prompt::query()->where('step', $step->value)->where('is_active', true)->sole();

        expect($prompt->is_protected)->toBeTrue()
            ->and($prompt->version)->toBeGreaterThanOrEqual(1)
            ->and($prompt->content)->not->toBe('');
    }
});

test('сидер идемпотентен — повторный запуск не плодит записей', function (): void {
    app(PromptSeeder::class)->run();
    app(PromptSeeder::class)->run();

    expect(Prompt::query()->count())->toBe(count([...CorePromptStep::cases(), ...EstimatePromptStep::cases(), ...TechSpecPromptStep::cases(), ...ContractDraftPromptStep::cases()]));
});

test('деактивация исчезнувшего файла — is_active=false, не delete', function (): void {
    $ghost = PromptFactory::new()->create([
        'key' => 'ghost:vanished',
        'step' => CorePromptStep::Global->value,
        'content' => 'этого файла больше нет в resources/ai/prompts',
        'version' => 1,
        'priority' => 0,
        'is_active' => true,
        'is_protected' => true,
    ]);

    app(PromptSeeder::class)->run();

    $ghost->refresh();
    expect(Prompt::query()->whereKey($ghost->id)->exists())->toBeTrue()
        ->and($ghost->is_active)->toBeFalse();
});

test('поднятая версия деактивирует старую версию того же key, не удаляя её', function (): void {
    $old = PromptFactory::new()->create([
        'key' => 'extraction:global',
        'step' => EstimatePromptStep::ExtractionGlobal->value,
        'content' => 'устаревший текст версии 0',
        'version' => 0,
        'priority' => 0,
        'is_active' => true,
        'is_protected' => true,
    ]);

    app(PromptSeeder::class)->run();

    $old->refresh();
    expect(Prompt::query()->whereKey($old->id)->exists())->toBeTrue()
        ->and($old->is_active)->toBeFalse();

    $current = Prompt::query()->where('key', 'extraction:global')->where('is_active', true)->sole();
    expect($current->version)->toBeGreaterThan($old->version);
});

test('сидер не трогает операторские (не-protected) записи', function (): void {
    $operator = PromptFactory::new()->create([
        'key' => 'operator:extra-hint',
        'step' => CorePromptStep::ScreeningClassify->value,
        'content' => 'корректирующий промт оператора',
        'version' => 1,
        'priority' => 5,
        'is_active' => true,
        'is_protected' => false,
    ]);

    app(PromptSeeder::class)->run();

    $operator->refresh();
    expect($operator->is_active)->toBeTrue()
        ->and($operator->is_protected)->toBeFalse()
        ->and($operator->content)->toBe('корректирующий промт оператора');
});

test('сидер сохраняет операторскую (не-protected) запись с тем же document_type/key/version и все 11 промптов 2026 имеют ожидаемые версии', function (): void {
    $customSameTriple = PromptFactory::new()->create([
        'scope_key' => 'estimate',
        'key' => 'extraction:column_mapper',
        'step' => EstimatePromptStep::ExtractionColumnMapper->value,
        'content' => 'кастомный операторский column_mapper v1',
        'version' => 1,
        'priority' => 0,
        'is_active' => true,
        'is_protected' => false,
    ]);

    app(PromptSeeder::class)->run();
    app(PromptSeeder::class)->run();

    $customSameTriple->refresh();
    expect($customSameTriple->is_protected)->toBeFalse()
        ->and($customSameTriple->is_active)->toBeTrue()
        ->and($customSameTriple->content)->toBe('кастомный операторский column_mapper v1');

    $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);

    $expectedVersions = [
        'global' => 3,
        'screening:global' => 4,
        'screening:classify' => 4,
        'prompt:critic' => 1,
        'extraction:column_mapper' => 1,
        'extraction:global' => 3,
        'extraction:discovery' => 3,
        'extraction:rows' => 4,
        'extraction:attached_full' => 2,
        'extraction:tech_spec_summary' => 1,
        'extraction:repair' => 2,
    ];

    foreach ($expectedVersions as $key => $version) {
        $row = Prompt::query()->where('key', $key)->where('is_active', true)->sole();
        expect($row->version)->toBe($version);
    }
});
