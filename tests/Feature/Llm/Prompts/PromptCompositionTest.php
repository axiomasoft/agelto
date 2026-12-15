<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Analyzers\Estimate\RowsChunkResponse;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use Database\Seeders\ParsingDictionarySeeder;
use Database\Seeders\PromptSeeder;

beforeEach(function (): void {
    app(PromptSeeder::class)->run();
    app(ParsingDictionarySeeder::class)->run();
});

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

test('композиция каждого шага непуста, а шаги, читающие документ, несут блок безопасности', function (): void {
    $composer = app(PromptComposer::class);

    $readsDocument = [
        CorePromptStep::ScreeningClassify,
        EstimatePromptStep::ExtractionColumnMapper,
        EstimatePromptStep::ExtractionDiscovery,
        EstimatePromptStep::ExtractionRows,
        EstimatePromptStep::ExtractionAttachedFull,
        EstimatePromptStep::ExtractionRepair,
    ];

    foreach ([...CorePromptStep::cases(), ...EstimatePromptStep::cases()] as $step) {
        $composed = $composer->compose(step: $step);

        expect($composed->systemPart)->not->toBe('');

        if (in_array($step, $readsDocument, strict: true)) {
            expect($composed->systemPart)->toContain('недоверенный вход');
        }
    }
});

test('часть правил каждого шага не превышает бюджет 12000 символов', function (): void {
    $composer = app(PromptComposer::class);

    foreach ([...CorePromptStep::cases(), ...EstimatePromptStep::cases()] as $step) {
        $rulesPart = $composer->compose(step: $step, includeContextProviders: false)->systemPart;

        expect(mb_strlen($rulesPart))->toBeLessThanOrEqual(12000);
    }
});

test('синонимы словарей доезжают до боевой системной части шага строк', function (): void {
    $step = EstimatePromptStep::ExtractionRows;

    $systemPart = app(PromptComposer::class)
        ->compose($step)
        ->systemPart;

    foreach (['Номер п/п', '№№ п/п', 'Шифр расценки и коды ресурсов', 'Единица измерения', 'Кол-во единиц', 'всего в текущем уровне цен'] as $headerSynonym) {
        expect($systemPart)->toContain($headerSynonym);
    }

    foreach (['ОТ(ЗТ)', 'ОТм(ЗТм)', 'ФССЦ'] as $resourceSynonym) {
        expect($systemPart)->toContain($resourceSynonym);
    }

    expect($systemPart)->toContain('- position_no: «№ п/п»')
        ->and($systemPart)->toContain('- index_code: «Индексы», «Индекс», «Ин»')
        ->and($systemPart)->toContain('- index_value: «Индексы», «Индекс», «Ин»')
        ->and($systemPart)->toContain('- labor: «ЗП»');
});

test('системная часть ни одного шага не несёт исходника контракта ответа (шаг 3)', function (): void {
    $composer = app(PromptComposer::class);

    $steps = [
        [CorePromptStep::ScreeningClassify, ScreeningResult::class],
        [EstimatePromptStep::ExtractionDiscovery, PageDiscoveryOutput::class],
        [EstimatePromptStep::ExtractionRows, RowsChunkResponse::class],
    ];

    foreach ($steps as [$step, $root]) {
        $systemPart = $composer->compose($step)->systemPart;

        // Структуру контракта несёт ИСХОДЯЩАЯ СХЕМА (`response_schema` + `#[Description]`,
        // /). Маркер печати исходника v1 и его синтаксические следы в системной части
        // означали бы возврат второго носителя той же структуры.
        foreach (['// --- Source:', 'final class', 'extends Data', 'public function __construct'] as $marker) {
            expect([$step->value, $marker, str_contains($systemPart, $marker)])->toBe([$step->value, $marker, false]);
        }
    }
});

test('каждое свойство схемы шага строк несёт description — семантика уехала схемой, не промтом', function (): void {
    $schemas = app(JsonSchemaGenerator::class);

    $schema = $schemas->generate(RowsChunkResponse::class);

    // Пара к тесту выше: печать исходника снята, и единственный носитель семантики поля —
    // `description` исходящей схемы. Пустое покрытие здесь означало бы, что модель получила имена
    // полей без единого пояснения.
    $rowRef = $schema['properties']['rows']['items']['$ref'];
    $rowDef = substr($rowRef, strlen('#/$defs/'));

    foreach ($schema['$defs'][$rowDef]['properties'] as $property => $node) {
        expect([$property, isset($node['description']) || isset($node['$ref']) || isset($node['anyOf'])])->toBe([$property, true]);
    }
});

test('ai:prompts:sync --check не находит дрейфа сразу после ai:prompts:sync', function (): void {
    $this->artisan('ai:prompts:sync')->assertExitCode(0);
    $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);
});

test('композиция каждого пошагового шага несёт своё правило многосметности или якорения', function (): void {
    $composer = app(PromptComposer::class);

    $multiEstimateRules = [
        [CorePromptStep::ScreeningClassify, 'Несколько смет подряд в одном файле'],
        [EstimatePromptStep::ExtractionRows, 'сохраняй **точный переданный `row_index`**'],
        [EstimatePromptStep::ExtractionDiscovery, 'два маркера'],
    ];

    foreach ($multiEstimateRules as [$step, $rule]) {
        expect($composer->compose(step: $step)->systemPart)->toContain($rule);
    }
});

test('якорная фраза extraction:rows дословно совпадает с постоянной фикстурой инварианта', function (): void {
    $anchor = trim((string) file_get_contents(base_path('tests/Fixtures/estimate-row-anchoring.md')));

    $prompt = (string) file_get_contents(resource_path('estimates/ai/prompts/extraction-rows/0-extraction-rows.md'));

    expect($anchor)->toBe('сохраняй **точный переданный `row_index`**')
        ->and($prompt)->toContain($anchor)
        ->and($prompt)->not->toContain('у каждой сметы документа отсчёт начинается с 1');
});

test('И1/И4 — правило полноты шага строк живёт дословным императивом', function (): void {
    // §8.14 регрессия 3: редакция M4 заменила команду «Включай ВСЕ строки таблицы» на описание
    // «Во фрагмент входят ВСЕ строки таблицы» — из утверждения о свойствах фрагмента обязанность
    // вернуть строки не следует, и покрытие holdout упало на 0.4796. Якорь дословный: если
    // формулировку снова превратят в описание, красным станет тест, а не платный прогон.
    $systemPart = app(PromptComposer::class)->compose(step: EstimatePromptStep::ExtractionRows)->systemPart;

    expect($systemPart)->toContain('Включай ВСЕ строки таблицы')
        ->and($systemPart)->toContain('заголовки разделов/подразделов и промежуточные итоги наравне с позициями расценок');
});

test('И2 — право на пустоту в global адресует значение поля, а не коллекцию ответа', function (): void {
    // §8.14 регрессия 1: сквозное правило global расширило право на пустоту с ПОЛЯ на СПИСОК
    // («а для списка — пустой список», «пустой ответ … всегда лучше»). Ответ шага строк и есть
    // список — расширение легализовало пустой ответ как штатный. Проверка негативная: этих
    // конструкций в global быть не должно ни в какой переформулировке.
    $globalPart = app(PromptComposer::class)->compose(step: CorePromptStep::Global)->systemPart;

    foreach (['пустой список', 'всегда лучше', 'пустой ответ'] as $forbidden) {
        expect([$forbidden, str_contains($globalPart, $forbidden)])->toBe([$forbidden, false]);
    }
});

test('И3 — триггер пропуска в global остаётся закрытым списком v2', function (): void {
    // §8.14 регрессия 2: «неразборчивое» (свойство печати — не видно) заменили на «неоднозначное»
    // (свойство трактовки — видно, но читается двояко), и триггер накрыл несравнимо больше строк
    // сметы. Позитивная проверка держит закрытый список, негативная — не даёт его расширить.
    $globalPart = app(PromptComposer::class)->compose(step: CorePromptStep::Global)->systemPart;

    expect($globalPart)->toContain('Нечитаемое, отсутствующее или неразборчивое значение поля')
        ->and(str_contains($globalPart, 'неоднозначн'))->toBeFalse();
});

test('печатный «№ п/п» не живёт в текстах промтов — словари живут в БД (llm_parsing_dictionaries)', function (): void {
    $files = [
        ...glob(resource_path('ai/prompts/*/0-*.md')) ?: [],
        ...glob(resource_path('*/ai/prompts/*/0-*.md')) ?: [],
    ];

    expect($files)->not->toBe([]);

    $offenders = array_values(array_filter(
        $files,
        fn (string $file): bool => str_contains((string) file_get_contents($file), '№ п/п'),
    ));

    expect($offenders)->toBe([]);
});

test('все 11 промптов 2026 года содержат обязательные правила (НДС 22%/425-ФЗ, РИМ, ВОР П11.1, 12-гр. БИМ/РИМ, column_mapper, attached_full, repair)', function (): void {
    $composer = app(PromptComposer::class);

    $classify = $composer->compose(CorePromptStep::ScreeningClassify)->systemPart;
    expect($classify)->toContain('QuantityTakeoff-3_01')
        ->toContain("estimate_subtype = 'vor'")
        ->toContain('complexity_tier')
        ->toContain('low | medium | high')
        ->toContain('triage` запрещено')
        ->toContain('complexity_signals')
        ->toContain('has_two_level_pricing')
        ->toContain('has_multi_row_headers')
        ->toContain('has_multiple_estimates')
        ->toContain('ocr_degraded')
        ->toContain('requires_raw_pdf_vision')
        ->toContain('estimated_positions_bucket');

    $mapper = $composer->compose(EstimatePromptStep::ExtractionColumnMapper)->systemPart;
    expect($mapper)->toContain('bim_421_12col')
        ->toContain('rim_421_12col')
        ->toContain('total_price_base')
        ->toContain('unit_price_curr')
        ->toContain('mds_81_35_11col');

    $rows = $composer->compose(EstimatePromptStep::ExtractionRows)->systemPart;
    expect($rows)->not->toContain('incomplete_items')
        ->not->toContain('split_by_page_end')
        ->toContain('start - 1')
        ->toContain('summary_row')
        ->toContain('vor_formula')
        ->toContain('equipment');

    $attached = $composer->compose(EstimatePromptStep::ExtractionAttachedFull)->systemPart;
    expect($attached)->toContain('agelto_attached_estimate_result.v2.schema.json')
        ->toContain('resource_index')
        ->toContain('source_location');

    $repair = $composer->compose(EstimatePromptStep::ExtractionRepair)->systemPart;
    expect($repair)->toContain('ReaskPolicy')
        ->toContain('EstimateArithmeticVerifier')
        ->toContain('source_author_discrepancy');
});

test('PromptComposer при пустых синонимах словарей не добавляет лишний разделитель', function (): void {
    $step = EstimatePromptStep::ExtractionGlobal;
    $dictionary = ParsingDictionary::factory()->create([
        'code' => 'empty_synonyms_dict',
        'document_type' => 'estimate',
        'applies_to_steps' => [$step->value],
        'is_active' => true,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $dictionary->id,
        'canonical_key' => 'empty_field',
        'aliases' => [],
        'is_active' => true,
    ]);
    app(ParsingDictionaryRepository::class)->invalidateAll();

    $composer = app(PromptComposer::class);
    $withContext = $composer->compose(step: $step);
    $rulesOnly = $composer->compose(step: $step, includeContextProviders: false);

    expect($withContext->systemPart)->toBe($rulesOnly->systemPart)
        ->and($withContext->systemPart)->not->toContain('Словари синонимов.')
        ->and(str_ends_with($withContext->systemPart, "\n\n---\n\n"))->toBeFalse();
});
