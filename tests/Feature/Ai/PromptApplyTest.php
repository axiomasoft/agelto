<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\User;
use ControLlm\Application\Prompts\PromptCanonReader;
use ControLlm\Application\Prompts\PromptCanonSynchronizer;
use Tests\Support\IsolatedPromptCanon;

beforeEach(function (): void {
    IsolatedPromptCanon::install();
});

function promptApplyTargetPath(): string
{
    return IsolatedPromptCanon::root().'/estimates/ai/prompts/extraction-discovery/0-extraction-discovery.md';
}

/**
 * Ключ `global` живёт в корне ЯДРА (не доменном) — сценарий доказывает, что `PromptPatchApplier`
 * находит файл по `key` в ОБОИХ корнях объединённого пространства, а не только в доменном,
 * где живёт `extraction-discovery` выше (Validation 6 ).
 */
function promptApplyCoreTargetPath(): string
{
    return IsolatedPromptCanon::root().'/ai/prompts/global/0-global.md';
}

test('apply на pending отказывается и не трогает файл', function (): void {
    $original = file_get_contents(promptApplyTargetPath());

    $suggestion = PromptSuggestion::factory()->create([
        'prompt_key' => 'extraction:discovery',
        'prompt_step' => 'extraction:discovery',
        'base_version' => 2,
        'proposed_content' => 'Текст, который не должен попасть в файл.',
    ]);

    $this->artisan('ai:prompts:apply', ['id' => $suggestion->id])->assertExitCode(1);

    expect(file_get_contents(promptApplyTargetPath()))->toBe($original)
        ->and($suggestion->refresh()->status->value)->toBe('pending');
});

test('apply на approved (prompt_patch) поднимает версию, сохраняет поля, ai:prompts:sync --check зелёный', function (): void {
    $original = file_get_contents(promptApplyTargetPath());

    try {
        $suggestion = PromptSuggestion::factory()->approved()->create([
            'prompt_key' => 'extraction:discovery',
            'prompt_step' => 'extraction:discovery',
            'base_version' => 3,
            'proposed_content' => 'Обновлённый (тестовый) текст правил итогов сметы.',
        ]);

        // Interleave seeding and drift detection with a writer, as in a parallel run.
        $reader = app(PromptCanonReader::class);
        $this->app->forgetInstance(PromptCanonReader::class);
        $observer = app(PromptCanonSynchronizer::class);
        $this->instance(PromptCanonReader::class, $reader);
        $observer->sync();

        $this->artisan('ai:prompts:apply', ['id' => $suggestion->id])->assertExitCode(0);

        expect($observer->drift())->toBe([])
            ->and(app(PromptCanonSynchronizer::class)->drift())->not->toBeEmpty();
        expect(file_get_contents(resource_path('estimates/ai/prompts/extraction-discovery/0-extraction-discovery.md')))->toBe($original);
        $rewritten = file_get_contents(promptApplyTargetPath());
        expect($rewritten)->toContain('key: extraction:discovery')
            ->toContain('step: extraction:discovery')
            ->toContain('version: 4')
            ->toContain('priority: 0')
            ->toContain('is_active: true')
            ->toContain('Обновлённый (тестовый) текст правил итогов сметы.');

        expect($suggestion->refresh()->status->value)->toBe('applied')
            ->and($suggestion->applied_version)->toBe(4);

        $this->artisan('ai:prompts:sync')->assertExitCode(0);
        $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);
    } finally {
        file_put_contents(promptApplyTargetPath(), $original);
    }
});

test('apply на approved (prompt_patch) находит файл кросс-документного ключа в корне ядра, не только в доменном', function (): void {
    $original = file_get_contents(promptApplyCoreTargetPath());

    try {
        $suggestion = PromptSuggestion::factory()->approved()->create([
            'prompt_key' => 'global',
            'prompt_step' => 'global',
            'base_version' => 3,
            'proposed_content' => 'Обновлённый (тестовый) текст глобального правила.',
        ]);

        $this->artisan('ai:prompts:apply', ['id' => $suggestion->id])->assertExitCode(0);

        expect(file_get_contents(resource_path('ai/prompts/global/0-global.md')))->toBe($original);
        $rewritten = file_get_contents(promptApplyCoreTargetPath());
        expect($rewritten)->toContain('key: global')
            ->toContain('version: 4')
            ->toContain('Обновлённый (тестовый) текст глобального правила.');

        expect($suggestion->refresh()->status->value)->toBe('applied')
            ->and($suggestion->applied_version)->toBe(4);

        $this->artisan('ai:prompts:sync')->assertExitCode(0);
        $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);
    } finally {
        file_put_contents(promptApplyCoreTargetPath(), $original);
    }
});

test('apply для correction_hint создаёт prc_ai_corrections(is_reusable=true) и не трогает файлы', function (): void {
    $original = file_get_contents(promptApplyTargetPath());
    $analysis = Analysis::factory()->create();
    $user = User::factory()->create();

    $suggestion = PromptSuggestion::factory()->approved()->correctionHint()->create([
        'analysis_id' => $analysis->id,
        'decided_by' => $user->id,
        'hint' => 'Коды ресурсов ОТ(ЗТ) и ОТм(ЗТм) — трудозатраты, не материалы.',
        'document_type' => 'estimate',
    ]);

    $correctionsBefore = Correction::query()->count();

    $this->artisan('ai:prompts:apply', ['id' => $suggestion->id])->assertExitCode(0);

    expect(Correction::query()->count())->toBe($correctionsBefore + 1);

    $correction = Correction::query()->latest('id')->first();
    expect($correction->is_reusable)->toBeTrue()
        ->and($correction->hint)->toBe('Коды ресурсов ОТ(ЗТ) и ОТм(ЗТм) — трудозатраты, не материалы.')
        ->and($correction->analysis_id)->toBe($analysis->id)
        ->and($correction->created_by)->toBe($user->id);

    expect($suggestion->refresh()->status->value)->toBe('applied')
        ->and($suggestion->applied_version)->toBeNull()
        ->and(file_get_contents(promptApplyTargetPath()))->toBe($original);
});

test('apply --dry-run на approved показывает план и не меняет ни файл, ни статус', function (): void {
    $original = file_get_contents(promptApplyTargetPath());

    $suggestion = PromptSuggestion::factory()->approved()->create([
        'prompt_key' => 'extraction:discovery',
        'prompt_step' => 'extraction:discovery',
        'base_version' => 2,
        'proposed_content' => 'Текст, который НЕ должен попасть в файл при dry-run.',
    ]);

    $this->artisan('ai:prompts:apply', ['id' => $suggestion->id, '--dry-run' => true])
        ->expectsOutputToContain('dry-run')
        ->assertExitCode(0);

    expect(file_get_contents(promptApplyTargetPath()))->toBe($original)
        ->and($suggestion->refresh()->status->value)->toBe('approved');
});
