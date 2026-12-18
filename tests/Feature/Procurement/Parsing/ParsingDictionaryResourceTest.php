<?php

declare(strict_types=1);

use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\CreateParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\EditParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ListParsingDictionaries;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ViewParsingDictionary;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\ParsingDictionaryResource;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\RelationManagers\EntriesRelationManager;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\User;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\ControLlm\Prompts\PromptContextGenerator;
use Database\Seeders\ParsingDictionarySeeder;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

test('ParsingDictionaryResource авторизуется через AzGuard для оператора и суперадмина, аналитику закрыт', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);

    $dictionary = ParsingDictionary::factory()->create();

    actingAs($analyst);
    expect(ParsingDictionaryResource::canViewAny())->toBeFalse()
        ->and(ParsingDictionaryResource::canView($dictionary))->toBeFalse();
    get(ParsingDictionaryResource::getUrl('index'))->assertForbidden();

    actingAs($operator);
    expect(ParsingDictionaryResource::canViewAny())->toBeTrue()
        ->and(ParsingDictionaryResource::canView($dictionary))->toBeTrue()
        ->and(ParsingDictionaryResource::canCreate())->toBeTrue()
        ->and(ParsingDictionaryResource::canEdit($dictionary))->toBeTrue()
        ->and(ParsingDictionaryResource::canDelete($dictionary))->toBeTrue()
        ->and(ParsingDictionaryResource::canDeleteAny())->toBeFalse();
    get(ParsingDictionaryResource::getUrl('index'))->assertOk();

    actingAs($admin);
    get(ParsingDictionaryResource::getUrl('index'))->assertOk();
});

test('ParsingDictionaryResource: список, создание, просмотр, редактирование и предпросмотр блока работают корректно', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $headers = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $generator = app(PromptContextGenerator::class);
    $expectedBlock = $generator->previewDictionary($headers);
    $expectedHash = $generator->rulesHash($expectedBlock);

    Livewire::test(ListParsingDictionaries::class)
        ->assertCanSeeTableRecords([$headers])
        ->filterTable('kind', 'prompt_aliases')
        ->assertCanSeeTableRecords([$headers])
        ->mountTableAction('previewPromptBlock', $headers)
        ->assertSchemaComponentStateSet('rules_hash', $expectedHash)
        ->assertSchemaComponentExists('prompt_block', checkComponentUsing: static function (TextEntry $entry) use ($expectedBlock): bool {
            expect($entry->getState())->toBe($expectedBlock)
                ->toContain('estimate_column_headers:')
                ->toContain('- position_no: «№ п/п»');

            return true;
        });

    Livewire::test(ListParsingDictionaries::class)
        ->callAction('runGoldenEvalGate', data: [
            'split' => 'all',
            'dry_run' => true,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Пробный прогон / симуляция без метрик — шлюз не оценён')
        ->assertNotNotified('Golden Eval Gate завершён успешно')
        ->assertNotNotified('Golden Eval Gate пройден');

    Livewire::test(CreateParsingDictionary::class)
        ->fillForm([
            'code' => 'custom_test_dictionary',
            'title' => 'Пользовательский словарь',
            'kind' => 'prompt_aliases',
            'document_type' => 'estimate',
            'applies_to_steps' => ['extraction:rows'],
            'sort_order' => 90,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = ParsingDictionary::query()->where('code', 'custom_test_dictionary')->firstOrFail();

    Livewire::test(ViewParsingDictionary::class, ['record' => $created->getKey()])
        ->assertSee('custom_test_dictionary')
        ->assertSee('Пользовательский словарь');

    Livewire::test(EditParsingDictionary::class, ['record' => $created->getKey()])
        ->fillForm([
            'title' => 'Обновлённый пользовательский словарь',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($created->refresh()->title)->toBe('Обновлённый пользовательский словарь');
});

test('EntriesRelationManager проверяет SafeRegex для match_mode=regex и правки алиасов сразу доезжают до PromptContextGenerator', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $rowPatterns = ParsingDictionary::query()->where('code', 'spreadsheet_row_patterns')->firstOrFail();

    // ReDoS-паттерн отклоняется на уровне формы Filament.
    Livewire::test(EntriesRelationManager::class, [
        'ownerRecord' => $rowPatterns,
        'pageClass' => EditParsingDictionary::class,
    ])
        ->callTableAction('create', data: [
            'canonical_key' => 'bad_regex_entry',
            'match_mode' => 'regex',
            'aliases' => ['(?:a|b)+'],
            'sort_order' => 99,
            'is_active' => true,
        ])
        ->assertHasTableActionErrors(['aliases']);

    expect(ParsingDictionaryEntry::query()->where('canonical_key', 'bad_regex_entry')->exists())->toBeFalse();

    // Валидный regex с optional (?:...)? принимается.
    Livewire::test(EntriesRelationManager::class, [
        'ownerRecord' => $rowPatterns,
        'pageClass' => EditParsingDictionary::class,
    ])
        ->callTableAction('create', data: [
            'canonical_key' => 'custom_optional_regex',
            'match_mode' => 'regex',
            'aliases' => ['^\s*(?:в\s+т\.?\s*ч\.?\s*)?ндс\b'],
            'sort_order' => 99,
            'is_active' => true,
        ])
        ->assertHasNoTableActionErrors();

    expect(ParsingDictionaryEntry::query()->where('canonical_key', 'custom_optional_regex')->exists())->toBeTrue();

    // Редактирование алиаса в EntriesRelationManager мгновенно обновляет PromptContextGenerator.
    $columnHeaders = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $positionEntry = ParsingDictionaryEntry::query()
        ->where('dictionary_id', $columnHeaders->id)
        ->where('canonical_key', 'position_no')
        ->firstOrFail();

    $generator = app(PromptContextGenerator::class);
    // Прогреваем кэш до правки.
    $step = EstimatePromptStep::ExtractionRows;
    $before = $generator->renderForStep($step->documentTypeScope(), $step);
    expect($before)->not->toContain('АлиасЧерезFilament_P42');

    Livewire::test(EntriesRelationManager::class, [
        'ownerRecord' => $columnHeaders,
        'pageClass' => EditParsingDictionary::class,
    ])
        ->callTableAction('edit', $positionEntry, data: [
            'canonical_key' => 'position_no',
            'match_mode' => 'semantic',
            'aliases' => [...$positionEntry->aliases, 'АлиасЧерезFilament_P42'],
            'sort_order' => $positionEntry->sort_order,
            'is_active' => true,
        ])
        ->assertHasNoTableActionErrors();

    $after = $generator->renderForStep($step->documentTypeScope(), $step);
    expect($after)->toContain('АлиасЧерезFilament_P42')
        ->and($generator->rulesHash($after))->not->toBe($generator->rulesHash($before));
});

test('Golden Eval Gate сообщает о непройденном шлюзе при пустом датасете и подтверждает проход только при реальных метриках', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    // Пустой датасет при dry_run=false фиксирует insufficient_data (не dry-run stub и не pass!).
    Livewire::test(ListParsingDictionaries::class)
        ->callAction('runGoldenEvalGate', data: [
            'split' => 'tune',
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Golden Eval Gate не пройден (insufficient_data)')
        ->assertNotNotified('Golden Eval Gate пройден');

    // Только реальный прогон с непустыми метриками и ci_status=pass по точному --run-id даёт вердикт пройденного шлюза.
    app(ConsoleKernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'estimate:eval:run {--split=all} {--dry-run} {--run-id=}';

        public function handle(): int
        {
            $runId = (int) $this->option('run-id');
            $run = EvalRun::query()->findOrFail($runId);
            $run->update([
                'provider' => 'gemini',
                'model' => 'gemini-2.5-pro',
                'metrics' => ['overall' => ['f1' => 0.94, 'row_coverage' => 0.99]],
                'ci_status' => 'pass',
                'finished_at' => now(),
            ]);
            $this->info("Live eval completed for #{$run->id}.");

            return 0;
        }
    });

    Livewire::test(ListParsingDictionaries::class)
        ->callAction('runGoldenEvalGate', data: [
            'split' => 'tune',
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Golden Eval Gate пройден');

    // Команда без --run-id отклоняется без фолбэка на MAX(id).
    $decoyPassed = EvalRun::factory()->create([
        'provider' => 'gemini',
        'model' => 'gemini-2.5-pro',
        'metrics' => ['overall' => ['f1' => 0.99, 'row_coverage' => 0.99]],
        'ci_status' => 'pass',
    ]);
    app(ConsoleKernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'estimate:eval:run {--split=all} {--dry-run}';

        public function handle(): int
        {
            return 0;
        }
    });

    Livewire::test(ListParsingDictionaries::class)
        ->callAction('runGoldenEvalGate', data: [
            'split' => 'tune',
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Ошибка Golden Eval Gate')
        ->assertNotNotified('Golden Eval Gate пройден');
    expect($decoyPassed->exists())->toBeTrue();
});
