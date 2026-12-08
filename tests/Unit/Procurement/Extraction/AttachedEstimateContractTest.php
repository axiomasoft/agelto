<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderOperationIds;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Dto\Llm\Schema\CanonicalSchema;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Models\Llm\Prompt;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\PromptComposer;
use App\Services\Llm\Providers\AgentHubWireCodec;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use Database\Seeders\ParsingDictionarySeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PromptSeeder::class)->run();
    app(ParsingDictionarySeeder::class)->run();
});

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

/**
 * @param  array<string, mixed>  $estimateOverrides
 * @param  array<string, mixed>  $passportOverrides
 * @param  array<string, mixed>  $rowOverrides
 * @param  array<string, mixed>  $totalOverrides
 * @return array<string, mixed>
 */
function validV2AttachedPayload(
    array $estimateOverrides = [],
    array $passportOverrides = [],
    array $rowOverrides = [],
    array $totalOverrides = [],
): array {
    return [
        'estimates' => [[
            'ordinal' => 1,
            'estimate_number' => 'ЛСР-02-01-01',
            'currency' => 'RUB',
            'source_sheet_name' => 'ЛСР',
            'source_row_start' => 1,
            'source_row_end' => 45,
            'source_page_start' => 1,
            'source_page_end' => 3,
            'total_amount' => '1562.82',
            'passport' => [
                'estimate_type' => 'local_estimate',
                'reference' => 'Проект 123-ОВ',
                'target' => 'engineering',
                'form_variant' => 'rim_421_12col',
                'calc_method' => 'resource_index',
                'tax_regime' => 'usn_vat_5',
                'vat_rate' => '5',
                'input_vat_compensation_amount' => '268.40',
                'base_year' => 2022,
                'price_level' => 'I кв. 2026 г.',
                'regulatory_base' => 'ФСНБ-2022',
                'regulatory_amendments' => 'Приказ № 55/пр',
                'frsn_date' => '2026-01-10',
                'index_letter' => 'Письмо Минстроя № 100',
                'estimate_guid' => 'a1b2c3d4-0000-4000-8000-000000000001',
                'object_name' => 'Школа № 1',
                'address' => 'г. Москва',
                'software' => 'Гранд-Смета',
                'document_number' => 'КС-2-1',
                'document_date' => '2026-02-01',
                'period_start' => '2026-01-01',
                'period_end' => '2026-01-31',
                'contract_number' => '17-СМ-0042',
                'contract_date' => '2026-01-15',
                'labor_hours_workers' => '120.5',
                'labor_hours_machinists' => '15.0',
                'unit_scale_rub' => 1000,
                'rows_expected' => 1,
                ...$passportOverrides,
            ],
            'rows' => [[
                'row_index' => 1,
                'row_type' => 'item',
                'source_position_number' => '1',
                'code' => 'ГЭСН01-01-001-01',
                'name' => 'Монтаж оборудования',
                'unit' => 'шт',
                'quantity' => '1.000',
                'is_deductible' => true,
                'unit_price_base' => null,
                'unit_price_curr' => '1000.00',
                'index_code' => 'ИПР-1',
                'index_value' => '1.150000',
                'total_price_base' => null,
                'total_price_curr' => '1220.00',
                'work_type_name' => 'Монтаж',
                'vor_formula' => '1',
                'vor_project_link' => 'Лист ЭМ-3',
                'equipment_costs' => ['transport_cost' => '50.00', 'zsr_cost' => '20.00'],
                'modifiers' => [['code' => 'К=1.15', 'value' => '1.15', 'kind' => 'winter']],
                'ks3_amounts' => null,
                'quality' => ['reason' => 'unreadable', 'fields' => ['code']],
                'source_location' => 'ЛСР!A12',
                'resources' => [[
                    'resource_type' => 'equipment',
                    'code' => 'ФССЦ-01',
                    'name' => 'Насос',
                    'unit' => 'шт',
                    'quantity' => '1.000',
                    'is_deductible' => true,
                    'price_base' => null,
                    'price_curr' => '1000.00',
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => '50.00',
                    'zsr_cost' => '20.00',
                ]],
                ...$rowOverrides,
            ]],
            'totals' => [
                [
                    'node_id' => 't1',
                    'parent_id' => null,
                    'label' => 'Компенсация входного НДС 22%',
                    'kind' => 'input_vat_compensation',
                    'rate' => '22.00',
                    'value' => '268.40',
                    'chapter_number' => 2,
                    'source_location' => 'ЛСР!F38',
                    ...$totalOverrides,
                ],
                [
                    'node_id' => 't2',
                    'parent_id' => null,
                    'label' => 'Итого без НДС',
                    'kind' => 'subtotal_no_vat',
                    'rate' => null,
                    'value' => '1220.00',
                    'chapter_number' => 2,
                    'source_location' => 'ЛСР!F39',
                ],
                [
                    'node_id' => 't3',
                    'parent_id' => null,
                    'label' => 'НДС 5%',
                    'kind' => 'vat',
                    'rate' => '5.00',
                    'value' => '74.42',
                    'chapter_number' => 2,
                    'source_location' => 'ЛСР!F40',
                ],
                [
                    'node_id' => 't4',
                    'parent_id' => null,
                    'label' => 'Всего с НДС',
                    'kind' => 'grand_total',
                    'rate' => null,
                    'value' => '1562.82',
                    'chapter_number' => 2,
                    'source_location' => 'ЛСР!F41',
                ],
            ],
            ...$estimateOverrides,
        ]],
    ];
}

test('AttachedEstimateContract::snapshot закрепляет v2-схему и принимает валидный 2026 payload', function (): void {
    $snapshot = AttachedEstimateContract::snapshot();
    $schema = new CanonicalSchema(CanonicalJson::decodeObject($snapshot['attached_schema']));
    $schemaArr = CanonicalJson::decodeAssocObject($snapshot['attached_schema']);

    expect($schemaArr['title'])->toBe('Agelto Attached Estimate Extraction Output v2')
        ->and($schemaArr['properties']['estimates']['items']['required'])->toContain('passport')
        ->and($schemaArr['properties']['estimates']['items']['properties']['rows']['items']['required'])->toContain('is_deductible', 'vor_formula', 'equipment_costs');

    $payload = validV2AttachedPayload();
    $validated = (new AttachedEstimateContract)->validate(CanonicalJson::encode($payload), $schema);

    expect($validated['estimates'])->toHaveCount(1)
        ->and($validated['estimates'][0]['passport']['unit_scale_rub'])->toBe(1000)
        ->and($validated['estimates'][0]['passport']['reference'])->toBe('Проект 123-ОВ')
        ->and($validated['estimates'][0]['passport']['target'])->toBe('engineering')
        ->and($validated['estimates'][0]['rows'][0]['is_deductible'])->toBeTrue()
        ->and($validated['estimates'][0]['totals'][0]['kind'])->toBe('input_vat_compensation');

    foreach (['USD', 'EUR', 'CNY', 'BYN', 'KZT'] as $isoCurrency) {
        $other = validV2AttachedPayload(['currency' => $isoCurrency]);
        expect((new AttachedEstimateContract)->validate(CanonicalJson::encode($other), $schema)['estimates'][0]['currency'])
            ->toBe($isoCurrency);
    }
});

test('AttachedEstimateContract::validate отклоняет все некорректные значения локальных ограничений v2', function (Closure $mutator, string $expectedMessage): void {
    $contract = new AttachedEstimateContract;
    $schema = new CanonicalSchema(CanonicalJson::decodeObject($contract::snapshot()['attached_schema']));
    $payload = validV2AttachedPayload();
    $mutator($payload);

    expect(fn () => $contract->validate(CanonicalJson::encode($payload), $schema))
        ->toThrow(InvalidArgumentException::class, $expectedMessage);
})->with([
    'пустой список estimates' => [
        static function (array &$p): void {
            $p['estimates'] = [];
        },
        'Список смет не может быть пустым.',
    ],
    'нулевой ordinal' => [
        static function (array &$p): void {
            $p['estimates'][0]['ordinal'] = 0;
        },
        'Некорректный порядковый номер сметы.',
    ],
    'отрицательный ordinal' => [
        static function (array &$p): void {
            $p['estimates'][0]['ordinal'] = -2;
        },
        'Некорректный порядковый номер сметы.',
    ],
    'дубликат ordinal' => [
        static function (array &$p): void {
            $p['estimates'][] = $p['estimates'][0];
        },
        'Некорректный порядковый номер сметы.',
    ],
    'валюта не в формате ISO-4217 (строчные)' => [
        static function (array &$p): void {
            $p['estimates'][0]['currency'] = 'rub';
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'валюта не из 3 букв' => [
        static function (array &$p): void {
            $p['estimates'][0]['currency'] = 'RUBB';
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'валюта ZZZ не входит в ISO 4217' => [
        static function (array &$p): void {
            $p['estimates'][0]['currency'] = 'ZZZ';
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'неверный формат frsn_date' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['frsn_date'] = '15.01.2026';
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'несуществующая календарная frsn_date' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['frsn_date'] = '2026-02-30';
        },
        'Некорректная календарная дата в паспорте.',
    ],
    'неверный формат document_date' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['document_date'] = '2026/02/01';
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'неверный формат contract_date' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['contract_date'] = 'not-a-date';
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'unit_scale_rub вне {1, 1000}' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['unit_scale_rub'] = 500;
        },
        'Структура ответа не соответствует схеме сметы.',
    ],
    'некорректный vat_rate' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['vat_rate'] = '150';
        },
        'Ставка НДС должна быть в диапазоне 0..100.',
    ],
    'некорректный base_year' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['base_year'] = 1800;
        },
        'Некорректный базовый год цен.',
    ],
    'отрицательный rows_expected' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['rows_expected'] = -1;
        },
        'Некорректное ожидаемое количество строк.',
    ],
    'неположительный row_index' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['row_index'] = 0;
        },
        'Некорректная строка сметы.',
    ],
    'неположительный source_page_start' => [
        static function (array &$p): void {
            $p['estimates'][0]['source_page_start'] = 0;
        },
        'Некорректный диапазон страниц.',
    ],
    'source_row_end < source_row_start' => [
        static function (array &$p): void {
            $p['estimates'][0]['source_row_start'] = 10;
            $p['estimates'][0]['source_row_end'] = 5;
        },
        'Некорректный диапазон строк.',
    ],
    'неположительный chapter_number' => [
        static function (array &$p): void {
            $p['estimates'][0]['totals'][0]['chapter_number'] = 0;
        },
        'Некорректный номер главы в итогах.',
    ],
    'некорректный rate в totals' => [
        static function (array &$p): void {
            $p['estimates'][0]['totals'][0]['rate'] = 'abc';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'пустой quality.fields' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['quality']['fields'] = [];
        },
        'Список нечитаемых полей не может быть пустым.',
    ],
    'двойной минус --1 в transport_cost ресурса' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['resources'][0]['transport_cost'] = '--1';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'двойной минус --1 в zsr_cost ресурса' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['resources'][0]['zsr_cost'] = '--1';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'превышение numeric(18,4) в transport_cost ресурса' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['resources'][0]['transport_cost'] = '100000000000000.0000';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'превышение numeric(18,4) в zsr_cost ресурса' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['resources'][0]['zsr_cost'] = '100000000000000.0000';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'двойной минус --1 в total_price_curr' => [
        static function (array &$p): void {
            $p['estimates'][0]['rows'][0]['total_price_curr'] = '--1';
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'неизвестный passport.target' => [
        static function (array &$p): void {
            $p['estimates'][0]['passport']['target'] = 'unknown_target';
        },
        'Структура ответа не соответствует схеме сметы.',
    ],
]);

test('AttachedEstimateContract::snapshot использует PromptComposer с детерминированным sha256 rules_hash, словарями и версионированным attached_user', function (): void {
    $composer = app(PromptComposer::class);
    $composed = $composer->compose(EstimatePromptStep::ExtractionAttachedFull);

    $first = AttachedEstimateContract::snapshot();
    $second = AttachedEstimateContract::snapshot();

    expect($first['attached_system'])->toBe($second['attached_system'])
        ->and($first['attached_system'])->toBe($composed->systemPart)
        ->and($first['rules_hash'])->toBe($second['rules_hash'])
        ->and($first['rules_hash'])->toBe($composed->rulesHash)
        ->and(mb_strlen($first['rules_hash']))->toBe(64)
        ->and($first['rules_hash'])->toBe(hash('sha256', $first['attached_system']))
        ->and($first['attached_system'])->toContain('agelto_attached_estimate_result.v2.schema.json')
        ->and($first['attached_system'])->toContain('425-ФЗ')
        ->and($first['attached_system'])->toContain('estimate_column_headers:')
        ->and($first['attached_system'])->toContain('estimate_resource_types:')
        ->and($first['attached_user'])->toContain('/workspace')
        ->and(glob(resource_path('ai/prompts/contracts/*.txt')) ?: [])->toBe([]);

    // Добавление записи в llm_parsing_dictionaries детерминированно меняет systemPart и SHA-256 rules_hash.
    $dictionary = ParsingDictionary::factory()->create([
        'code' => 'estimate_attached_custom',
        'document_type' => 'estimate',
        'applies_to_steps' => ['extraction:attached_full'],
        'kind' => 'prompt_aliases',
        'title' => 'Тестовый словарь вложения',
        'is_active' => true,
        'sort_order' => 10,
    ]);
    ParsingDictionaryEntry::factory()->create([
        'dictionary_id' => $dictionary->id,
        'canonical_key' => 'custom_field',
        'aliases' => ['Пользовательский столбец'],
        'match_mode' => 'semantic',
        'is_active' => true,
        'sort_order' => 10,
    ]);

    $withDict = AttachedEstimateContract::snapshot();
    expect($withDict['attached_system'])->toContain('estimate_attached_custom:')
        ->and($withDict['attached_system'])->toContain('- custom_field: «Пользовательский столбец»')
        ->and($withDict['rules_hash'])->not->toBe($first['rules_hash'])
        ->and($withDict['rules_hash'])->toBe(hash('sha256', $withDict['attached_system']));

    // Активация новой версии extraction:attached_full обновляет и attached_user без хардкода в PHP.
    $current = Prompt::query()->where('key', 'extraction:attached_full')->where('is_active', true)->sole();
    Prompt::factory()->create([
        'document_type' => $current->document_type,
        'key' => $current->key,
        'step' => $current->step,
        'content' => "Обновлённое правило вложения.\n\n## Инструкция для user-сообщения (`attached_user`)\nВерсионированная user-инструкция v2.",
        'version' => $current->version + 1,
        'priority' => $current->priority,
        'is_active' => true,
        'is_protected' => false,
    ]);

    $updated = AttachedEstimateContract::snapshot();
    expect($updated['attached_user'])->toBe('Версионированная user-инструкция v2.')
        ->and($updated['attached_system'])->toContain('Обновлённое правило вложения.')
        ->and($updated['rules_hash'])->not->toBe($withDict['rules_hash']);

    // Проверяем, что исходящий диалог AgentHubWireCodec использует именно версионированные system и user промпты из БД.
    $accountId = (string) Str::uuid();
    $fileId = (string) Str::uuid();
    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(hash('sha256', 'recipe'), hash('sha256', 'input'), OperationPurpose::Generate, 0, (string) Str::uuid()),
        context: new PinnedLlmContext(
            provider: 'agenthub',
            account: $accountId,
            apiVersion: 'v1',
            model: 'fixture-model',
            routePolicyVersion: 'agenthub/1',
            options: ['remote_account_id' => $accountId, 'failover_policy' => 'none'],
            thinking: ['effort' => 'low'],
        ),
        pricing: new PricingSnapshot('USD', 'catalog/1', OperationPurpose::Generate, 128000, 16384, 0, true, 0, 0, 0, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z'),
        consumerCorrelationId: ProviderOperationIds::allocate()->logicalRequestId,
    );
    $wire = (new AgentHubWireCodec)->compile(
        $plan,
        'https://agenthub.test',
        $updated['attached_system'],
        $updated['attached_user'],
        (new CanonicalSchema(CanonicalJson::decodeObject($updated['attached_schema'])))->object(),
        $fileId,
    );
    $payload = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
    expect($payload['messages'])->toBe([
        ['content' => $updated['attached_system'], 'role' => 'system'],
        ['content' => 'Версионированная user-инструкция v2.', 'role' => 'user'],
    ]);
});

test('AttachedEstimateContract::snapshot извлекает attached_user строго по каноническому ключу extraction:attached_full из одного снимка активных промптов', function (): void {
    // Дополнительное правило с ключом `alpha` (сортируется раньше `extraction:attached_full`) и тем же priority=0
    // и собственным заголовком user-инструкции не должно подменять `attached_user`.
    Prompt::factory()->create([
        'document_type' => 'estimate',
        'key' => 'alpha',
        'step' => EstimatePromptStep::ExtractionAttachedFull->value,
        'content' => "Дополнительное операторское правило.\n\n## Инструкция для user-сообщения (`attached_user`)\nПодменённая user-инструкция из alpha.",
        'version' => 1,
        'priority' => 0,
        'is_active' => true,
        'is_protected' => false,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $snapshot = AttachedEstimateContract::snapshot();
        $promptQueries = array_values(array_filter(
            DB::getQueryLog(),
            static fn (array $entry): bool => str_contains($entry['query'], '"llm_prompts"') || str_contains($entry['query'], 'llm_prompts'),
        ));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($promptQueries)->toHaveCount(1)
        ->and($snapshot['attached_system'])->toContain('Дополнительное операторское правило.')
        ->and($snapshot['attached_user'])->toContain('/workspace')
        ->and($snapshot['attached_user'])->not->toContain('Подменённая user-инструкция из alpha.');
});

test('AttachedEstimateContract сохраняет диапазон 16 целых цифр для unit_price при поддержке 6 знаков после запятой', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = new CanonicalSchema(CanonicalJson::decodeObject($contract::snapshot()['attached_schema']));

    $payload13 = validV2AttachedPayload(
        estimateOverrides: [
            'total_amount' => '1000000000000.00',
            'totals' => [[
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Всего',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '1000000000000.00',
                'chapter_number' => null,
                'source_location' => 'ЛСР!F40',
            ]],
        ],
        passportOverrides: [
            'tax_regime' => 'vat_exempt_no_compensation',
            'vat_rate' => null,
            'input_vat_compensation_amount' => null,
        ],
        rowOverrides: [
            'quantity' => '1.000000',
            'unit_price_base' => '1000000000000.00',
            'unit_price_curr' => '1000000000000.00',
            'index_value' => null,
            'total_price_curr' => '1000000000000.00',
            'equipment_costs' => null,
            'modifiers' => [],
            'resources' => [],
        ],
    );
    $validated13 = $contract->validate(CanonicalJson::encode($payload13), $schema);
    expect($validated13['estimates'][0]['rows'][0]['unit_price_curr'])->toBe('1000000000000.00');

    $payload16 = validV2AttachedPayload(
        estimateOverrides: [
            'total_amount' => '1000000000000000.12',
            'totals' => [[
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Всего',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '1000000000000000.12',
                'chapter_number' => null,
                'source_location' => 'ЛСР!F40',
            ]],
        ],
        passportOverrides: [
            'tax_regime' => 'vat_exempt_no_compensation',
            'vat_rate' => null,
            'input_vat_compensation_amount' => null,
        ],
        rowOverrides: [
            'quantity' => '1.000000',
            'unit_price_curr' => '1000000000000000.123456',
            'index_value' => null,
            'total_price_curr' => '1000000000000000.12',
            'equipment_costs' => null,
            'modifiers' => [],
            'resources' => [],
        ],
    );
    $validated16 = $contract->validate(CanonicalJson::encode($payload16), $schema);
    expect($validated16['estimates'][0]['rows'][0]['unit_price_curr'])->toBe('1000000000000000.123456');

    $payload17 = validV2AttachedPayload(
        rowOverrides: ['unit_price_curr' => '10000000000000000.00'],
    );
    expect(fn () => $contract->validate(CanonicalJson::encode($payload17), $schema))
        ->toThrow(InvalidArgumentException::class, 'Число сметы выходит за пределы допустимой точности.');
});

test('AttachedEstimateContract различает subtotal_no_vat (Итого по смете = 20) и grand_total (Всего = 24.40) по TotalKind', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();
    $payload = validV2AttachedPayload(
        estimateOverrides: ['total_amount' => '24.40'],
        passportOverrides: [
            'tax_regime' => 'osno_vat_22',
            'vat_rate' => '22.00',
            'input_vat_compensation_amount' => null,
        ],
        rowOverrides: [
            'quantity' => '2.000',
            'unit_price_curr' => '10.00',
            'index_value' => null,
            'total_price_curr' => '20.00',
            'vor_formula' => '2',
            'equipment_costs' => null,
            'modifiers' => [],
            'resources' => [],
        ],
    );
    $payload['estimates'][0]['totals'] = [
        [
            'node_id' => 't1',
            'parent_id' => null,
            'label' => 'Итого по смете',
            'kind' => 'subtotal_no_vat',
            'rate' => null,
            'value' => '20.00',
            'chapter_number' => null,
            'source_location' => 'sheet:1:row:10',
        ],
        [
            'node_id' => 't2',
            'parent_id' => null,
            'label' => 'НДС 22%',
            'kind' => 'vat',
            'rate' => '22.00',
            'value' => '4.40',
            'chapter_number' => null,
            'source_location' => 'sheet:1:row:11',
        ],
        [
            'node_id' => 't3',
            'parent_id' => null,
            'label' => 'Всего',
            'kind' => 'grand_total',
            'rate' => null,
            'value' => '24.40',
            'chapter_number' => null,
            'source_location' => 'sheet:1:row:12',
        ],
    ];

    $validated = $contract->validate(CanonicalJson::encode($payload), $schema);
    expect($validated['estimates'][0]['total_amount'])->toBe('24.40');
});

test('AttachedEstimateContract::validateLocalPayload валидирует 1000-строчную смету с длинными именами (>1 MiB даже на 100 строк), а удалённый CanonicalSchemaValidator держит лимит 1 MiB', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();
    $payload = validV2AttachedPayload(
        estimateOverrides: [
            'total_amount' => '100000.00',
            'totals' => [[
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Всего',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '100000.00',
                'chapter_number' => null,
                'source_location' => 'ЛСР!F40',
            ]],
        ],
        passportOverrides: [
            'tax_regime' => 'vat_exempt_no_compensation',
            'vat_rate' => null,
            'input_vat_compensation_amount' => null,
            'rows_expected' => 1000,
        ],
    );

    $templateRow = $payload['estimates'][0]['rows'][0];
    $templateRow['resources'] = [];
    $templateRow['modifiers'] = [];
    $templateRow['index_value'] = null;
    $templateRow['equipment_costs'] = null;
    $templateRow['quantity'] = '1.000';
    $templateRow['unit_price_curr'] = '100.00';
    $templateRow['total_price_curr'] = '100.00';
    // ~11 KiB per row name -> even 100 rows exceed 1 MiB, total > 11 MiB!
    $veryLongPrefix = str_repeat('Очень длинное описание строительно-монтажной позиции с подробными характеристиками. ', 70);

    $rows = [];
    for ($i = 1; $i <= 1000; $i++) {
        $rows[] = [
            ...$templateRow,
            'row_index' => $i,
            'source_position_number' => (string) $i,
            'name' => $veryLongPrefix.' Поз. '.$i,
            'source_location' => 'ЛСР!A'.$i,
        ];
    }
    $payload['estimates'][0]['rows'] = $rows;
    $payload['estimates'][0]['passport']['rows_expected'] = 1000;

    $rawJson = CanonicalJson::encode($payload);
    expect(strlen($rawJson))->toBeGreaterThan(1_048_576);

    $remoteCheck = (new CanonicalSchemaValidator)->validate($rawJson, $schema);
    expect($remoteCheck->valid())->toBeFalse()
        ->and($remoteCheck->splitRequired)->toBeTrue()
        ->and($remoteCheck->errors)->toBe(['response_size_limit']);

    $validated = $contract->validateLocalPayload($payload, $schema);
    expect($validated['estimates'][0]['rows'])->toHaveCount(1000)
        ->and($validated['estimates'][0]['total_amount'])->toBe('100000.00');
});

test('AttachedEstimateContract принимает 7 знаков после запятой для quantity/index_value/modifiers и делегирует ВОР + Уровни 2–4', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = new CanonicalSchema(CanonicalJson::decodeObject($contract::snapshot()['attached_schema']));

    // 7 дробных разрядов (421/пр) в quantity, index_value и modifiers[].value:
    $payload = validV2AttachedPayload(
        estimateOverrides: ['total_amount' => '1439.15'],
        passportOverrides: ['input_vat_compensation_amount' => '247.16'],
        rowOverrides: [
            'quantity' => '1.0000001',
            'is_deductible' => false,
            'index_value' => '1.1234567',
            'modifiers' => [['code' => 'К=1.1234567', 'value' => '1.1234567', 'kind' => 'winter']],
            'equipment_costs' => ['transport_cost' => '0.00', 'zsr_cost' => '0.00'],
            'total_price_curr' => '1123.46',
            'vor_formula' => '1.0000001',
            'resources' => [],
        ],
    );
    $payload['estimates'][0]['totals'] = [
        ['node_id' => 't1', 'parent_id' => null, 'label' => 'Компенсация НДС', 'kind' => 'input_vat_compensation', 'rate' => '22', 'value' => '247.16', 'chapter_number' => null, 'source_location' => 'ЛСР!F38'],
        ['node_id' => 't2', 'parent_id' => null, 'label' => 'Итого без НДС', 'kind' => 'subtotal_no_vat', 'rate' => null, 'value' => '1123.46', 'chapter_number' => null, 'source_location' => 'ЛСР!F39'],
        ['node_id' => 't3', 'parent_id' => null, 'label' => 'НДС 5%', 'kind' => 'vat', 'rate' => '5', 'value' => '68.53', 'chapter_number' => null, 'source_location' => 'ЛСР!F40'],
        ['node_id' => 't4', 'parent_id' => null, 'label' => 'Всего с НДС', 'kind' => 'grand_total', 'rate' => null, 'value' => '1439.15', 'chapter_number' => null, 'source_location' => 'ЛСР!F41'],
    ];
    $payload['estimates'][0]['total_amount'] = '1439.15';

    $structured = $contract->validateStructure(CanonicalJson::encode($payload), $schema);
    $verification = $contract->verifyEstimate($structured['estimates'][0]);
    expect($verification->diagnostics)->toBe([])
        ->and($verification->status->value)->toBe('valid');

    // Полный 4-уровневый прогон НИКОГДА не пропускает ВОР и Уровень 2 (подтверждаем через verifyEstimate):
    $vorBroken = validV2AttachedPayload(
        passportOverrides: ['estimate_type' => 'vor', 'tax_regime' => 'vat_exempt_no_compensation', 'vat_rate' => null, 'input_vat_compensation_amount' => null, 'rows_expected' => 1],
        rowOverrides: ['quantity' => '10.000', 'is_deductible' => false, 'unit_price_curr' => null, 'total_price_curr' => null, 'vor_formula' => '2+3', 'equipment_costs' => ['transport_cost' => '0', 'zsr_cost' => '0'], 'modifiers' => [], 'resources' => []],
    );
    $vorBroken['estimates'][0]['totals'] = [];
    $vorBroken['estimates'][0]['total_amount'] = null;
    $vorRes = $contract->verifyEstimate($vorBroken['estimates'][0]);
    expect($vorRes->hasCode('vor_formula_mismatch'))->toBeTrue();

    // KS-3 прокидывает non_additive_with_estimates в structuredValidationNotes():
    $ks3Payload = validV2AttachedPayload(
        estimateOverrides: ['total_amount' => '1000.00', 'totals' => [
            ['node_id' => 't1', 'parent_id' => null, 'label' => 'Итого без НДС', 'kind' => 'subtotal_no_vat', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'КС3!F5'],
        ]],
        passportOverrides: ['estimate_type' => 'ks3', 'tax_regime' => 'vat_exempt_no_compensation', 'vat_rate' => null, 'input_vat_compensation_amount' => null, 'rows_expected' => 1],
        rowOverrides: ['quantity' => null, 'is_deductible' => false, 'unit_price_curr' => null, 'total_price_curr' => '1000.00', 'vor_formula' => null, 'equipment_costs' => ['transport_cost' => '0', 'zsr_cost' => '0'], 'modifiers' => [], 'resources' => [], 'ks3_amounts' => ['since_start' => '2500.00', 'since_year_start' => '1500.00', 'reporting_period' => '1000.00']],
    );
    $ks3Res = $contract->verifyEstimate($ks3Payload['estimates'][0]);
    expect($ks3Res->structuredValidationNotes()['non_additive_with_estimates'] ?? null)->toBeTrue();
});
