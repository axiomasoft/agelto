<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Pipeline\ColumnMapperSemanticValidator;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\StructuredDisposition;

function sampleColumnMapperJson(array $sheetOverrides = []): string
{
    $columns = array_fill_keys(ColumnMapperColumns::FIELDS, null);
    $columns['position_no'] = 0;
    $columns['code'] = 1;
    $columns['name'] = 2;
    $columns['unit'] = 3;
    $columns['qty_per_unit'] = 4;
    $columns['qty_coefficients'] = 5;
    $columns['quantity'] = 6;
    $columns['unit_price_base'] = 7;
    $columns['cost_coefficients'] = 8;
    $columns['total_price_base'] = 9;
    $columns['index_value'] = 10;
    $columns['total_price_curr'] = 11;

    $sheet = array_merge([
        'sheet_name' => 'ЛСР-01',
        'is_estimate_sheet' => true,
        'estimate_type' => EstimateType::LocalEstimate->value,
        'form_variant' => EstimateFormVariant::Bim421_12Col->value,
        'calc_method' => CalcMethod::BaseIndex->value,
        'unit_scale_rub' => 1,
        'header_row_start' => 1,
        'header_row_end' => 3,
        'data_row_start' => 4,
        'data_row_end' => 20,
        'totals_row_start' => 21,
        'columns' => $columns,
        'passport_cells' => [
            ['field' => 'estimate_number', 'value' => 'ЛСР-01-01'],
            ['field' => 'tax_regime', 'value' => 'НДС 22%'],
        ],
    ], $sheetOverrides);

    return json_encode(['sheets' => [$sheet]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

test('ColumnMapperOutput v2 компилируется в строгую OpenAI strict:true и Gemini 4 (<14 KiB) JSON Schema со всеми 21 колонками', function (): void {
    $raw = (new JsonSchemaGenerator)->generate(ColumnMapperOutput::class, canonical: true);
    $canonical = new CanonicalSchema($raw);
    (new CanonicalSchemaValidator)->assertSchema($canonical);

    $provider = (new ProviderSchemaCompiler)->compile($canonical);
    $compiler = new OpenAiStrictSchemaCompiler;
    $strict = $compiler->strictify($provider->definition);
    $metrics = $compiler->audit($strict, OpenAiStrictSchemaCompiler::GEMINI_FSM_WARN_BYTES);

    $sheetSchema = $strict['properties']['sheets']['items'];
    $columnsSchema = $sheetSchema['properties']['columns'];

    expect($metrics['bytes'])->toBeLessThan(OpenAiStrictSchemaCompiler::GEMINI_FSM_WARN_BYTES)
        ->and($metrics['depth'])->toBeLessThanOrEqual(OpenAiStrictSchemaCompiler::MAX_DEPTH)
        ->and($strict['additionalProperties'])->toBeFalse()
        ->and($strict['required'])->toBe(['sheets'])
        ->and($sheetSchema['additionalProperties'])->toBeFalse()
        ->and($sheetSchema['required'])->toHaveCount(13)
        ->and($sheetSchema['properties']['unit_scale_rub']['enum'])->toBe([1, 1000])
        ->and($columnsSchema['additionalProperties'])->toBeFalse()
        ->and($columnsSchema['required'])->toHaveCount(21)
        ->and(array_diff(ColumnMapperColumns::FIELDS, $columnsSchema['required']))->toBe([]);
});

test('ColumnMapperOutput v2 валидирует 12-гр. БИМ, 12-гр. РИМ и 11-гр. МДС 81-35 через StructuredTaskValidator', function (): void {
    $task = new StructuredTask(
        ColumnMapperOutput::class,
        new PromptSnapshot('Map spreadsheet columns.', 1),
        TaskPurpose::ColumnMapper,
        new ColumnMapperSemanticValidator,
        new CanonicalSchema((new JsonSchemaGenerator)->generate(ColumnMapperOutput::class, canonical: true)),
    );
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);

    $bimResult = $validator->validate($task, sampleColumnMapperJson(), 'STOP');
    expect($bimResult->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($bimResult->data)->toBeInstanceOf(ColumnMapperOutput::class)
        ->and($bimResult->data->sheets)->toHaveCount(1)
        ->and($bimResult->data->sheets[0]->form_variant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($bimResult->data->sheets[0]->calc_method)->toBe(CalcMethod::BaseIndex)
        ->and($bimResult->data->sheets[0]->columns->total_price_base)->toBe(9)
        ->and($bimResult->data->sheets[0]->passportMap())->toBe([
            'estimate_number' => 'ЛСР-01-01',
            'tax_regime' => 'НДС 22%',
        ]);

    $rimCols = ColumnMapperColumns::forRim421_12Col()->asMap();
    $rimResult = $validator->validate($task, sampleColumnMapperJson([
        'form_variant' => EstimateFormVariant::Rim421_12Col->value,
        'calc_method' => CalcMethod::ResourceIndex->value,
        'columns' => $rimCols,
    ]), 'STOP');
    expect($rimResult->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($rimResult->data->sheets[0]->form_variant)->toBe(EstimateFormVariant::Rim421_12Col)
        ->and($rimResult->data->sheets[0]->columns->index_value)->toBe(8)
        ->and($rimResult->data->sheets[0]->columns->unit_price_curr)->toBe(9)
        ->and($rimResult->data->sheets[0]->columns->cost_coefficients)->toBe(10);

    $mdsCols = ColumnMapperColumns::forMds8135_11Col()->asMap();
    $mdsResult = $validator->validate($task, sampleColumnMapperJson([
        'form_variant' => EstimateFormVariant::Mds8135_11Col->value,
        'calc_method' => CalcMethod::BaseIndex->value,
        'columns' => $mdsCols,
    ]), 'STOP');
    expect($mdsResult->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($mdsResult->data->sheets[0]->form_variant)->toBe(EstimateFormVariant::Mds8135_11Col)
        ->and($mdsResult->data->sheets[0]->columns->quantity)->toBe(3)
        ->and($mdsResult->data->sheets[0]->columns->unit)->toBe(3)
        ->and($mdsResult->data->sheets[0]->columns->labor_hours)->toBe(10);
});

test('ColumnMapperOutput v2 отклоняет unit_scale_rub вне {1, 1000}, отрицательные индексы и пустой список листов', function (): void {
    $task = new StructuredTask(
        ColumnMapperOutput::class,
        new PromptSnapshot('Map spreadsheet columns.', 1),
        TaskPurpose::ColumnMapper,
        new ColumnMapperSemanticValidator,
        new CanonicalSchema((new JsonSchemaGenerator)->generate(ColumnMapperOutput::class, canonical: true)),
    );
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);

    expect($validator->validate($task, sampleColumnMapperJson(['unit_scale_rub' => 500]), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSchema)
        ->and($validator->validate($task, json_encode(['sheets' => []], JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::Incomplete)
        ->and($validator->validate($task, sampleColumnMapperJson(['header_row_start' => 5, 'header_row_end' => 2]), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSemantics);

    expect(fn () => new ColumnMapperSheet(
        sheet_name: 'ЛСР',
        is_estimate_sheet: true,
        estimate_type: EstimateType::LocalEstimate,
        form_variant: EstimateFormVariant::Bim421_12Col,
        calc_method: CalcMethod::BaseIndex,
        unit_scale_rub: 100,
        header_row_start: 0,
        header_row_end: 1,
        data_row_start: 2,
        data_row_end: 5,
        totals_row_start: 6,
        columns: ColumnMapperColumns::forBim421_12Col(),
        passport_cells: [],
    ))->toThrow(InvalidArgumentException::class);
});

test('ColumnMapperOutput v2 поддерживает каноническую 12-гр. БИМ (гр.9=unit_base, гр.10=index, гр.11=unit_curr, гр.12=total_curr) и отражает её в промпте', function (): void {
    $task = new StructuredTask(
        ColumnMapperOutput::class,
        new PromptSnapshot('Map spreadsheet columns.', 1),
        TaskPurpose::ColumnMapper,
        new ColumnMapperSemanticValidator,
        new CanonicalSchema((new JsonSchemaGenerator)->generate(ColumnMapperOutput::class, canonical: true)),
    );
    $validator = new StructuredTaskValidator(new CanonicalSchemaValidator);

    $canonicalBimCols = ColumnMapperColumns::forBim421_12ColUnitIndexed()->asMap();
    $res = $validator->validate($task, sampleColumnMapperJson([
        'form_variant' => EstimateFormVariant::Bim421_12Col->value,
        'calc_method' => CalcMethod::BaseIndex->value,
        'columns' => $canonicalBimCols,
    ]), 'STOP');

    expect($res->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($res->data->sheets[0]->columns->unit_price_base)->toBe(8)
        ->and($res->data->sheets[0]->columns->index_value)->toBe(9)
        ->and($res->data->sheets[0]->columns->unit_price_curr)->toBe(10)
        ->and($res->data->sheets[0]->columns->total_price_curr)->toBe(11);

    $promptText = (string) file_get_contents(resource_path('estimates/ai/prompts/extraction-column-mapper/0-extraction-column-mapper.md'));
    expect($promptText)->toContain('9-я — `unit_price_base`')
        ->toContain('10-я — `index_value`')
        ->toContain('11-я — `unit_price_curr`');
});
