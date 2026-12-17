<?php

declare(strict_types=1);

use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\AttachedDocumentExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Database\Factories\Llm\PromptFactory;
use Database\Seeders\ParsingDictionarySeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Procurement\ExtractionFixture;
use Webmozart\Assert\Assert;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PromptSeeder::class)->run();
    app(ParsingDictionarySeeder::class)->run();
});

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

/**
 * @param  array{rows?: list<array<string, mixed>>, totals?: list<array<string, mixed>>, passport?: array<string, mixed>, ...<string, mixed>}  $estimateOverrides
 * @param  array<string, mixed>  $passportOverrides
 * @param  array<string, mixed>  $rowOverrides
 * @param  array<string, mixed>  $totalOverrides
 * @return array{estimates: array{array{rows: list<array<string, mixed>>, passport: array<string, mixed>, totals: list<array<string, mixed>>, ...}}}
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

    expect(ExtractionFixture::field($schemaArr, 'title'))->toBe('Agelto Attached Estimate Extraction Output v2')
        ->and(ExtractionFixture::field($schemaArr, 'properties.estimates.items.required'))->toContain('passport')
        ->and(ExtractionFixture::field($schemaArr, 'properties.estimates.items.properties.rows.items.required'))->toContain('is_deductible', 'vor_formula', 'equipment_costs');

    $payload = validV2AttachedPayload();
    $validated = (new AttachedEstimateContract)->validate(CanonicalJson::encode($payload), $schema);

    expect($validated['estimates'])->toHaveCount(1)
        ->and(ExtractionFixture::field($validated, 'estimates.0.passport.unit_scale_rub'))->toBe(1000)
        ->and(ExtractionFixture::field($validated, 'estimates.0.passport.reference'))->toBe('Проект 123-ОВ')
        ->and(ExtractionFixture::field($validated, 'estimates.0.passport.target'))->toBe('engineering')
        ->and(ExtractionFixture::field($validated, 'estimates.0.rows.0.is_deductible'))->toBeTrue()
        ->and(ExtractionFixture::field($validated, 'estimates.0.totals.0.kind'))->toBe('input_vat_compensation');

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
            data_set($p, 'estimates', []);
        },
        'Список смет не может быть пустым.',
    ],
    'нулевой ordinal' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.ordinal', 0);
        },
        'Некорректный порядковый номер сметы.',
    ],
    'отрицательный ordinal' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.ordinal', -2);
        },
        'Некорректный порядковый номер сметы.',
    ],
    'дубликат ordinal' => [
        static function (array &$p): void {
            data_set($p, 'estimates.1', ExtractionFixture::field($p, 'estimates.0'));
        },
        'Некорректный порядковый номер сметы.',
    ],
    'валюта не в формате ISO-4217 (строчные)' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.currency', 'rub');
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'валюта не из 3 букв' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.currency', 'RUBB');
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'валюта ZZZ не входит в ISO 4217' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.currency', 'ZZZ');
        },
        'Некорректный код валюты ISO 4217.',
    ],
    'неверный формат frsn_date' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.frsn_date', '15.01.2026');
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'несуществующая календарная frsn_date' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.frsn_date', '2026-02-30');
        },
        'Некорректная календарная дата в паспорте.',
    ],
    'неверный формат document_date' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.document_date', '2026/02/01');
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'неверный формат contract_date' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.contract_date', 'not-a-date');
        },
        'Дата паспорта должна быть в формате YYYY-MM-DD.',
    ],
    'unit_scale_rub вне {1, 1000}' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.unit_scale_rub', 500);
        },
        'Структура ответа не соответствует схеме сметы.',
    ],
    'некорректный vat_rate' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.vat_rate', '150');
        },
        'Ставка НДС должна быть в диапазоне 0..100.',
    ],
    'некорректный base_year' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.base_year', 1800);
        },
        'Некорректный базовый год цен.',
    ],
    'отрицательный rows_expected' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.rows_expected', -1);
        },
        'Некорректное ожидаемое количество строк.',
    ],
    'неположительный row_index' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.row_index', 0);
        },
        'Некорректная строка сметы.',
    ],
    'неположительный source_page_start' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.source_page_start', 0);
        },
        'Некорректный диапазон страниц.',
    ],
    'source_row_end < source_row_start' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.source_row_start', 10);
            data_set($p, 'estimates.0.source_row_end', 5);
        },
        'Некорректный диапазон строк.',
    ],
    'неположительный chapter_number' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.totals.0.chapter_number', 0);
        },
        'Некорректный номер главы в итогах.',
    ],
    'некорректный rate в totals' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.totals.0.rate', 'abc');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'пустой quality.fields' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.quality.fields', []);
        },
        'Список нечитаемых полей не может быть пустым.',
    ],
    'двойной минус --1 в transport_cost ресурса' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.resources.0.transport_cost', '--1');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'двойной минус --1 в zsr_cost ресурса' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.resources.0.zsr_cost', '--1');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'превышение numeric(18,4) в transport_cost ресурса' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.resources.0.transport_cost', '100000000000000.0000');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'превышение numeric(18,4) в zsr_cost ресурса' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.resources.0.zsr_cost', '100000000000000.0000');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'двойной минус --1 в total_price_curr' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.rows.0.total_price_curr', '--1');
        },
        'Число сметы выходит за пределы допустимой точности.',
    ],
    'неизвестный passport.target' => [
        static function (array &$p): void {
            data_set($p, 'estimates.0.passport.target', 'unknown_target');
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
    PromptFactory::new()->create([
        'scope_key' => $current->scope_key,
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
    expect(ExtractionFixture::field($payload, 'messages'))->toBe([
        ['content' => $updated['attached_system'], 'role' => 'system'],
        ['content' => 'Версионированная user-инструкция v2.', 'role' => 'user'],
    ]);
});

test('AttachedEstimateContract::snapshot извлекает attached_user строго по каноническому ключу extraction:attached_full из одного снимка активных промптов', function (): void {
    // Дополнительное правило с ключом `alpha` (сортируется раньше `extraction:attached_full`) и тем же priority=0
    // и собственным заголовком user-инструкции не должно подменять `attached_user`.
    PromptFactory::new()->create([
        'scope_key' => 'estimate',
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
    expect(ExtractionFixture::field($validated13, 'estimates.0.rows.0.unit_price_curr'))->toBe('1000000000000.00');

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
    expect(ExtractionFixture::field($validated16, 'estimates.0.rows.0.unit_price_curr'))->toBe('1000000000000000.123456');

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
    expect(ExtractionFixture::field($validated, 'estimates.0.total_amount'))->toBe('24.40');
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

    $templateRow = $payload['estimates'][0]['rows'][0] ?? throw new RuntimeException('Нет строки');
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
        ->and(ExtractionFixture::field($validated, 'estimates.0.total_amount'))->toBe('100000.00');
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
            'quality' => null,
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
    $vorRes = $contract->verifyEstimate(ExtractionFixture::estimate($vorBroken['estimates'][0]));
    expect($vorRes->hasCode('vor_formula_mismatch'))->toBeTrue();

    // KS-3 прокидывает non_additive_with_estimates в structuredValidationNotes():
    $ks3Payload = validV2AttachedPayload(
        estimateOverrides: ['total_amount' => '1000.00', 'totals' => [
            ['node_id' => 't1', 'parent_id' => null, 'label' => 'Итого без НДС', 'kind' => 'subtotal_no_vat', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'КС3!F5'],
        ]],
        passportOverrides: ['estimate_type' => 'ks3', 'tax_regime' => 'vat_exempt_no_compensation', 'vat_rate' => null, 'input_vat_compensation_amount' => null, 'rows_expected' => 1],
        rowOverrides: ['quantity' => null, 'is_deductible' => false, 'unit_price_curr' => null, 'total_price_curr' => '1000.00', 'vor_formula' => null, 'equipment_costs' => ['transport_cost' => '0', 'zsr_cost' => '0'], 'modifiers' => [], 'resources' => [], 'ks3_amounts' => ['since_start' => '2500.00', 'since_year_start' => '1500.00', 'reporting_period' => '1000.00']],
    );
    $ks3Res = $contract->verifyEstimate(ExtractionFixture::estimate($ks3Payload['estimates'][0]));
    expect($ks3Res->structuredValidationNotes()['non_additive_with_estimates'] ?? null)->toBeTrue();
});

test('AttachedEstimateContract допускает разбивку resources в subtotal и summary_row (ССРСС), но запрещает в заголовках разделов', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();

    $breakdownResources = [
        [
            'resource_type' => 'other',
            'code' => null,
            'name' => 'Строительные работы',
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'price_base' => null,
            'price_curr' => '13032.65',
            'index_code' => null,
            'index_value' => null,
            'transport_cost' => null,
            'zsr_cost' => null,
        ],
        [
            'resource_type' => 'equipment',
            'code' => null,
            'name' => 'Оборудование',
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'price_base' => null,
            'price_curr' => '15793.64',
            'index_code' => null,
            'index_value' => null,
            'transport_cost' => null,
            'zsr_cost' => null,
        ],
    ];

    $baseRow = validV2AttachedPayload()['estimates'][0]['rows'][0] ?? throw new RuntimeException('Нет строки');
    $payload = validV2AttachedPayload(
        estimateOverrides: [
            'total_amount' => '28826.29',
            'rows' => [
                [
                    ...$baseRow,
                    'row_index' => 1,
                    'row_type' => 'section_header',
                    'source_position_number' => null,
                    'code' => null,
                    'name' => 'Глава 2. Основные объекты строительства',
                    'unit' => null,
                    'quantity' => null,
                    'is_deductible' => false,
                    'unit_price_curr' => null,
                    'index_code' => null,
                    'index_value' => null,
                    'total_price_curr' => null,
                    'work_type_name' => null,
                    'vor_formula' => null,
                    'vor_project_link' => null,
                    'equipment_costs' => null,
                    'modifiers' => [],
                    'quality' => null,
                    'source_location' => 'sheet:ССРСС:row:25',
                    'resources' => [],
                ],
                [
                    ...$baseRow,
                    'row_index' => 2,
                    'row_type' => 'subtotal',
                    'source_position_number' => null,
                    'code' => null,
                    'name' => 'Итого по Главе 2',
                    'unit' => null,
                    'quantity' => null,
                    'is_deductible' => false,
                    'unit_price_curr' => null,
                    'index_code' => null,
                    'index_value' => null,
                    'total_price_curr' => '28826.29',
                    'work_type_name' => null,
                    'vor_formula' => null,
                    'vor_project_link' => null,
                    'equipment_costs' => null,
                    'modifiers' => [],
                    'quality' => null,
                    'source_location' => 'sheet:ССРСС:row:29',
                    'resources' => $breakdownResources,
                ],
                [
                    ...$baseRow,
                    'row_index' => 3,
                    'row_type' => 'summary_row',
                    'source_position_number' => null,
                    'code' => null,
                    'name' => 'Итого по сводному расчету',
                    'unit' => null,
                    'quantity' => null,
                    'is_deductible' => false,
                    'unit_price_curr' => null,
                    'index_code' => null,
                    'index_value' => null,
                    'total_price_curr' => '28826.29',
                    'work_type_name' => null,
                    'vor_formula' => null,
                    'vor_project_link' => null,
                    'equipment_costs' => null,
                    'modifiers' => [],
                    'quality' => null,
                    'source_location' => 'sheet:ССРСС:row:79',
                    'resources' => $breakdownResources,
                ],
            ],
            'totals' => [[
                'node_id' => 'grand',
                'parent_id' => null,
                'label' => 'Итого по сводному расчету',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '28826.29',
                'chapter_number' => null,
                'source_location' => 'sheet:ССРСС:row:79',
            ]],
        ],
        passportOverrides: [
            'estimate_type' => 'summary_estimate',
            'form_variant' => 'summary_estimate_3_01',
            'tax_regime' => 'transitional_vat_20',
            'vat_rate' => '20',
            'input_vat_compensation_amount' => null,
            'unit_scale_rub' => 1000,
            'rows_expected' => null,
        ],
    );

    $validated = $contract->validateStructure(CanonicalJson::encode($payload), $schema);
    expect($validated['estimates'][0]['rows'])->toHaveCount(3)
        ->and(ExtractionFixture::field($validated, 'estimates.0.rows.1.resources'))->toHaveCount(2)
        ->and(ExtractionFixture::field($validated, 'estimates.0.rows.2.resources'))->toHaveCount(2);

    // Заголовки разделов и подразделов по-прежнему не могут нести ресурсы.
    foreach (['section_header', 'subsection_header'] as $headerType) {
        $bad = $payload;
        $bad['estimates'][0]['rows'][0]['row_type'] = $headerType;
        $bad['estimates'][0]['rows'][0]['resources'] = $breakdownResources;

        expect(fn () => $contract->validateStructure(CanonicalJson::encode($bad), $schema))
            ->toThrow(InvalidArgumentException::class, 'Некорректная строка сметы.');
    }
});

test('AttachedEstimateContract::validateStructure отклоняет пустой каркас сметы без строк, итогов и суммы', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();

    $empty = validV2AttachedPayload(
        estimateOverrides: [
            'rows' => [],
            'totals' => [],
            'total_amount' => null,
        ],
    );

    expect(fn () => $contract->validateStructure(CanonicalJson::encode($empty), $schema))
        ->toThrow(InvalidArgumentException::class, 'Пустой результат разбора сметы: отсутствуют строки, итоги и общая сумма.');

    // При allowEmpty: true (хвостовой/титульный слайс multi-slice PDF без сметных строк) структура принимается до mergeSlices().
    $emptyAllowed = $contract->validateStructure(CanonicalJson::encode($empty), $schema, allowEmpty: true);
    expect($emptyAllowed['estimates'])->toHaveCount(1)
        ->and(ExtractionFixture::field($emptyAllowed, 'estimates.0.rows'))->toBe([]);

    // Наличие хотя бы 1 итога или непустого total_amount считается непустым результатом.
    $withTotalOnly = validV2AttachedPayload(
        estimateOverrides: [
            'rows' => [],
            'totals' => [[
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Всего',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '100.00',
                'chapter_number' => null,
                'source_location' => 'page:1:line:5',
            ]],
            'total_amount' => null,
        ],
    );
    $totalsJson = CanonicalJson::encode($withTotalOnly);
    expect($contract->validateStructure($totalsJson, $schema)['estimates'])->toHaveCount(1)
        ->and(fn () => $contract->validateStructure($totalsJson, $schema, requireNonEmptyRows: true))
        ->toThrow(InvalidArgumentException::class, 'Смета должна содержать хотя бы одну строку.');

    $withAmountOnly = validV2AttachedPayload(
        estimateOverrides: [
            'rows' => [],
            'totals' => [],
            'total_amount' => '100.00',
        ],
    );
    expect($contract->validateStructure(CanonicalJson::encode($withAmountOnly), $schema)['estimates'])->toHaveCount(1);
});

test('AttachedDocumentExtractionHandler::compactStructuredXmlReference сжимает GSFX, GGE и fallback JSON без потери данных', function (): void {
    $gsfx = json_encode([
        'passport' => ['doc_type' => 'sdtSmeta', 'loc_num' => '02-01-01', 'total' => '12345.67', 'object_name' => null],
        'chapters' => [[
            'caption' => 'Раздел 1. Лестницы',
            'positions' => [[
                'number' => '1',
                'code' => 'ГЭСНр61-01-001-09',
                'name' => 'Штукатурка стен',
                'unit' => '100 м2',
                'quantity' => '0,35',
                'price_base' => null,
                'price_curr' => '12345.67',
                'work_type_id' => '10076',
                'index_code' => '_',
                'resources' => [[
                    'resource_type' => 'Mat',
                    'code' => '01.7.03.01-0001',
                    'name' => 'Вода',
                    'unit' => 'м3',
                    'quantity' => '0,5',
                    'price_base' => null,
                    'price_curr' => '28,57',
                ]],
            ]],
            'chapters' => [],
        ]],
        'work_type_groups' => [[
            'caption' => 'Ремонт',
            'work_types' => [
                ['id' => '10076', 'caption' => 'Штукатурные работы', 'nacl_curr' => '89', 'plan_curr' => '44'],
                ['id' => '99999', 'caption' => 'Неиспользуемый вид работ', 'nacl_curr' => '50', 'plan_curr' => '30'],
            ],
        ]],
        'unmapped' => ['NoiseTag' => 400],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $gsfxDigest = AttachedDocumentExtractionHandler::compactStructuredXmlReference($gsfx);
    expect($gsfxDigest)->toContain('# STRUCTURED_XML_DIGEST format=gsfx')
        ->and($gsfxDigest)->toContain('total=12345.67')
        ->and($gsfxDigest)->toContain('10076')
        ->and($gsfxDigest)->not->toContain('Неиспользуемый вид работ')
        ->and($gsfxDigest)->not->toContain('NoiseTag')
        ->and($gsfxDigest)->toContain('ГЭСНр61-01-001-09')
        ->and($gsfxDigest)->toContain('Вода')
        ->and(strlen($gsfxDigest))->toBeLessThan(strlen($gsfx));

    $gge = json_encode([
        'schema_family' => 'gge_rim',
        'schema_version' => '1_01',
        'guid' => null,
        'sections' => [[
            'num' => null,
            'name' => 'Жилые комнаты',
            'section_price' => ['other' => '0', 'total' => '16849185.81'],
        ]],
        'items' => [[
            'kind' => 'item',
            'section_index' => 0,
            'section_num' => null,
            'section_name' => 'Жилые комнаты',
            'num' => '1',
            'prefix' => 'ГЭСНр',
            'code' => '57-01-002-01',
            'name' => 'Разборка покрытий полов',
            'unit' => '100 м2',
            'quantity' => '12.393',
            'quantity_formula' => '(4,25*2,7)/100',
            'quantity_total' => '12.393',
            'price_cur' => null,
            'price_base' => null,
            'overheads_price_cur' => '33935.5',
            'profits_price_cur' => '18683.59',
            'is_deductible' => false,
            'resources' => [[
                'resource_type' => 'material',
                'num' => null,
                'code' => '999-9900',
                'name' => 'Строительный мусор',
                'unit' => 'т',
                'price_cur' => '0',
                'price_per_unit_cur' => '0',
            ]],
        ]],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $ggeDigest = AttachedDocumentExtractionHandler::compactStructuredXmlReference($gge);
    expect($ggeDigest)->toContain('# STRUCTURED_XML_DIGEST format=gge_rim schema_version=1_01')
        ->and($ggeDigest)->toContain('total=16849185.81')
        ->and($ggeDigest)->toContain('ГЭСНр 57-01-002-01')
        ->and($ggeDigest)->toContain('33935.5')
        ->and($ggeDigest)->toContain('Строительный мусор')
        ->and(strlen($ggeDigest))->toBeLessThan(strlen($gge));

    $genericJson = json_encode(['a' => '1', 'empty' => null, 'arr' => [], 'unmapped' => ['x' => 1]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    expect(AttachedDocumentExtractionHandler::compactStructuredXmlReference($genericJson))->toBe('{"a":"1"}')
        ->and(AttachedDocumentExtractionHandler::compactStructuredXmlReference("  обычный текст  \n"))->toBe('обычный текст');
});

test('WireToCanonicalHydrator нормализует составной БИМ index_value в строках и ресурсах, сохраняя сырые индексы в index_code', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();

    // 1. Canonical v2 payload с составными БИМ индексами ОТ/ЭМ/МР и запятой-разделителем:
    $payload = validV2AttachedPayload(
        rowOverrides: [
            'index_code' => 'ОТ-46; ЭМ-46; М-46',
            'index_value' => '32.15; 14.87; 7.94',
            'resources' => [[
                'resource_type' => 'material',
                'code' => 'ФССЦ-01',
                'name' => 'Кабель',
                'unit' => 'м',
                'quantity' => '10.000',
                'is_deductible' => false,
                'price_base' => '10.00',
                'price_curr' => '79.40',
                'index_code' => null,
                'index_value' => '7.94; 8.12',
                'transport_cost' => null,
                'zsr_cost' => null,
            ]],
        ],
    );

    $validated = $contract->validateStructure(CanonicalJson::encode($payload), $schema);
    $row = $validated['estimates'][0]['rows'][0] ?? throw new RuntimeException('Нет строки');
    expect(ExtractionFixture::field($row, 'index_value'))->toBeNull()
        ->and(ExtractionFixture::field($row, 'index_code'))->toBe('ОТ-46; ЭМ-46; М-46 (32.15; 14.87; 7.94)')
        ->and(ExtractionFixture::field($row, 'resources.0.index_value'))->toBeNull()
        ->and(ExtractionFixture::field($row, 'resources.0.index_code'))->toBe('7.94; 8.12');

    // 2. Одиночный числовой индекс с запятой нормализуется в десятичное число с точкой:
    $commaPayload = validV2AttachedPayload(
        rowOverrides: [
            'index_code' => 'И-01',
            'index_value' => '12,345',
        ],
    );
    $validatedComma = $contract->validateStructure(CanonicalJson::encode($commaPayload), $schema);
    expect(ExtractionFixture::field($validatedComma, 'estimates.0.rows.0.index_value'))->toBe('12.345')
        ->and(ExtractionFixture::field($validatedComma, 'estimates.0.rows.0.index_code'))->toBe('И-01');

    // 3. Compact v3 wire format также нормализует составной index_value:
    $compact = json_encode([
        'e' => [[
            'o' => 1,
            'cur' => 'RUB',
            'pg' => 1,
            'ta' => '100.00',
            'r' => [[
                'i' => 1,
                't' => 'P',
                'n' => 'Позиция БИМ',
                'q' => '1',
                'cu' => '100.00',
                'ct' => '100.00',
                'ic' => 'ОТ-01; ЭМ-01; М-01',
                'iv' => '28.44; 16.02; 6.71',
            ]],
            'tt' => [['id' => 't1', 'l' => 'Всего', 'k' => 'gt', 'v' => '100.00']],
        ]],
    ], JSON_THROW_ON_ERROR);
    $validatedCompact = $contract->validateStructure($compact, $schema);
    expect(ExtractionFixture::field($validatedCompact, 'estimates.0.rows.0.index_value'))->toBeNull()
        ->and(ExtractionFixture::field($validatedCompact, 'estimates.0.rows.0.index_code'))->toBe('ОТ-01; ЭМ-01; М-01 (28.44; 16.02; 6.71)');
});

test('multi-slice валидация структуры принимает слайс с коэффициентом (qty * price != total) без InvalidArgumentException и проверяет целостность дерева итогов', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();

    // Строка с коэффициентом (например к=1.15 или индексом), где qty * unit_price_curr = 200 != total_price_curr = 230.00.
    $slicePayload = validV2AttachedPayload(
        estimateOverrides: [
            'total_amount' => '230.00',
            'totals' => [[
                'node_id' => 'g1',
                'parent_id' => null,
                'label' => 'Всего',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '230.00',
                'chapter_number' => null,
                'source_location' => 'page:20:line:15',
            ]],
        ],
        passportOverrides: [
            'tax_regime' => 'vat_exempt_no_compensation',
            'vat_rate' => null,
            'input_vat_compensation_amount' => null,
        ],
        rowOverrides: [
            'quantity' => '2.000',
            'unit_price_curr' => '100.00',
            'index_value' => null,
            'total_price_curr' => '230.00',
            'equipment_costs' => null,
            'modifiers' => [['code' => 'К=1.15', 'value' => '1.15', 'kind' => 'price']],
            'resources' => [],
        ],
    );

    // validateStructure (используемый для multi-slice слайсов) принимает структуру, не падая на расхождении qty*price != total.
    $structured = $contract->validateStructure(CanonicalJson::encode($slicePayload), $schema);
    expect(ExtractionFixture::field($structured, 'estimates.0.rows.0.total_price_curr'))->toBe('230.00');

    // validateEstimateTotals(..., validateArithmetic: false) при склейке слайсов пропускает арифметические расхождения
    // (полная верификация выполняется при публикации), но по-прежнему отклоняет цикл/битого родителя в дереве итогов.
    $contract->validateEstimateTotals($structured['estimates'][0], validateArithmetic: false);

    $brokenTree = $structured['estimates'][0];
    if (! isset($brokenTree['totals'][0])) {
        throw new RuntimeException('Нет итогов');
    }
    $brokenTree['totals'][0]['parent_id'] = 'missing_parent';
    expect(fn () => $contract->validateEstimateTotals($brokenTree, validateArithmetic: false))
        ->toThrow(InvalidArgumentException::class, 'Дерево итогов содержит цикл или неизвестного родителя.');
});

test('AttachedDocumentExtractionHandler::loadPreparedReferenceText подхватывает text_grid с приоритетом text > text_grid > structured_xml', function (): void {
    Storage::fake('local');

    $platformId = DB::table('prc_platforms')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'code' => 'eis',
        'name' => 'ЕИС',
        'is_active' => true,
        'is_public' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $domainId = (string) Str::uuid();
    DB::table('prc_storage_domains')->insert([
        'id' => $domainId,
        'domain_key' => 'local-ref-test',
        'capacity_bytes' => 10_000_000_000,
        'high_watermark_bytes' => 9_000_000_000,
        'accounted_durable_bytes' => 0,
        'policy_version' => 1,
    ]);
    $docBlobId = (string) Str::uuid();
    $docHash = hash('sha256', 'truncated-filename-xls');
    DB::table('prc_document_blobs')->insert([
        'id' => $docBlobId,
        'storage_domain_id' => $domainId,
        'content_hash' => '\\x'.$docHash,
        'disk' => 'local',
        'object_key' => 'documents/truncated',
        'size_bytes' => 1024,
        'verified_at' => now(),
    ]);
    $docId = DB::table('prc_documents')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'platform_id' => $platformId,
        'title' => 'Смета с обрезанным именем',
        'status' => 'downloaded',
        'head_generation' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $verId = DB::table('prc_document_versions')->insertGetId([
        'document_id' => $docId,
        'revision_no' => 1,
        'blob_id' => $docBlobId,
        'first_seen_at' => now(),
        'content_hash' => '\\x'.$docHash,
        'size_bytes' => 1024,
        'filename' => 'Выполнение ремонтных работ без расширения',
        'extension' => '',
        'mime' => 'application/octet-stream',
        'storage_path' => 'documents/truncated',
        'disk' => 'local',
        'downloaded_at' => now(),
        'analysis_generation' => 1,
    ]);

    $prepHash = hash('sha256', 'prep-ref-test');
    $insertRep = static function (string $kind, string $path, string $content) use ($verId, $domainId, $prepHash): void {
        Storage::disk('local')->put($path, $content);
        $repBlobId = (string) Str::uuid();
        $contentHash = hash('sha256', $content);
        DB::table('prc_document_blobs')->insert([
            'id' => $repBlobId,
            'storage_domain_id' => $domainId,
            'content_hash' => '\\x'.$contentHash,
            'disk' => 'local',
            'object_key' => $path,
            'size_bytes' => strlen($content),
            'verified_at' => now(),
        ]);
        DB::table('prc_document_representations')->insert([
            'document_version_id' => $verId,
            'kind' => $kind,
            'blob_id' => $repBlobId,
            'preparation_recipe_hash' => '\\x'.$prepHash,
            'content_hash' => '\\x'.$contentHash,
            'range_key' => 'full',
            'tool_version' => 'prepare/1',
            'coverage_manifest' => json_encode(['source_units' => 1, 'covered' => [[0, 1]], 'missing' => []], JSON_THROW_ON_ERROR),
            'coverage_manifest_schema_version' => 1,
            'storage_path' => $path,
            'disk' => 'local',
            'size_bytes' => strlen($content),
            'mime' => 'text/plain',
            'generated_at' => now(),
        ]);
    };

    // 1. Только structured_xml -> возвращает компактный дайджест.
    $insertRep('structured_xml', 'reps/xml.json', json_encode(['a' => 'xml_only', 'empty' => null], JSON_THROW_ON_ERROR));
    expect(AttachedDocumentExtractionHandler::loadPreparedReferenceText($verId))->toBe('{"a":"xml_only"}');

    // 2. Появился text_grid -> приоритет выше structured_xml (legacy BIFF .xls и обрезанные имена).
    $insertRep('text_grid', 'reps/grid.txt', "## TEXT_GRID_FORMAT: escaped_v1\n[sheet:1:row:1]\n1\tСмета");
    expect(AttachedDocumentExtractionHandler::loadPreparedReferenceText($verId))
        ->toContain('TEXT_GRID_FORMAT: escaped_v1');

    $gridId = DB::table('prc_document_representations')->where('document_version_id', $verId)->where('kind', 'text_grid')->value('id');
    $grid = Assert::string(Storage::disk('local')->get('reps/grid.txt'));
    $hash = hash('sha256', $grid);

    // 3. Появился text -> наивысший приоритет.
    $insertRep('text', 'reps/ocr.txt', 'OCR plain text');
    expect(AttachedDocumentExtractionHandler::loadPreparedReferenceText($verId))->toBe('OCR plain text');
    $read = static fn () => AttachedDocumentExtractionHandler::loadPreparedReferenceText($verId, representationId: Assert::integer($gridId), expectedHash: $hash);
    expect($read())->toContain('TEXT_GRID_FORMAT: escaped_v1');
    Storage::disk('local')->put('reps/grid.txt', str_repeat('x', strlen($grid)));
    expect($read())->toBeNull();
});

test('AttachedDocumentExtractionHandler::sliceOcrTextByPageRange вырезает диапазон страниц по [page:N], --- Page N ---, \\f и безопасно откатывается без маркеров', function (): void {
    // 1. Канонические маркеры [page:N]
    $anchored = "[page:1]\nТитул\n[page:2]\nПозиция 1\n[page:3]\nПозиция 2\n[page:4]\nПодписи\n";
    $sliced = AttachedDocumentExtractionHandler::sliceOcrTextByPageRange($anchored, 2, 3);
    expect($sliced)->toContain('[page:2]')
        ->and($sliced)->toContain('Позиция 1')
        ->and($sliced)->toContain('[page:3]')
        ->and($sliced)->toContain('Позиция 2')
        ->and($sliced)->not->toContain('Титул')
        ->and($sliced)->not->toContain('Подписи');

    // 2. Альтернативные маркеры === Страница N === / --- Page N ---
    $alt = "=== Страница 1 ===\nШапка\n=== Страница 2 ===\nРаздел 1\n=== Страница 3 ===\nИтог\n";
    $altSliced = AttachedDocumentExtractionHandler::sliceOcrTextByPageRange($alt, 2, 2);
    expect($altSliced)->toContain('Раздел 1')
        ->and($altSliced)->not->toContain('Шапка')
        ->and($altSliced)->not->toContain('Итог');

    // 3. Form-feed \f
    $ff = "Стр 1\fСтр 2\fСтр 3\fСтр 4";
    expect(AttachedDocumentExtractionHandler::sliceOcrTextByPageRange($ff, 2, 3))->toBe("Стр 2\fСтр 3");

    // 4. Fallback на весь текст, если маркеров нет или диапазон вне файла
    $plain = "Обычный текст без маркеров страниц\nСтрока 2";
    expect(AttachedDocumentExtractionHandler::sliceOcrTextByPageRange($plain, 1, 2))->toBe($plain)
        ->and(AttachedDocumentExtractionHandler::sliceOcrTextByPageRange($anchored, 10, 20))->toBe($anchored);
});

test('P0.5: AttachedEstimateContract соблюдает режимы full / repair / slice и совпадает с cross-language golden фикстурами validate.rs', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = AttachedEstimateContract::schema();

    $rawGolden = file_get_contents(base_path('tests/Fixtures/Procurement/Extraction/contract-parity-golden.json'));
    expect($rawGolden)->toBeString();
    /** @var array{cases: list<array{id: string, mode: string, expected_valid: bool, payload: array<string, mixed>}>} $golden */
    $golden = json_decode((string) $rawGolden, true, flags: JSON_THROW_ON_ERROR);

    foreach ($golden['cases'] as $case) {
        $json = CanonicalJson::encode($case['payload']);
        $actualValid = true;
        try {
            match ($case['mode']) {
                'full' => $contract->validate($json, $schema),
                'repair' => $contract->validateStructure($json, $schema, allowEmpty: false),
                'slice' => $contract->validateStructure($json, $schema, allowEmpty: true),
                default => throw new InvalidArgumentException('Unknown mode '.$case['mode']),
            };
        } catch (InvalidArgumentException) {
            $actualValid = false;
        }

        expect($actualValid)->toBe($case['expected_valid'], "Golden parity mismatch for case '{$case['id']}' ({$case['mode']})");
    }

    expect($contract->validateStructure('{"estimates":[]}', $schema, allowEmpty: true))->toBe(['estimates' => []]);
});
