<?php

declare(strict_types=1);

use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Services\Procurement\Analyzers\Estimate\Eval\EstimateFieldsAuditor;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function requiredFieldsAuditGoldDirectory(): string
{
    $directory = sys_get_temp_dir().'/required-fields-audit-'.Str::uuid();
    File::ensureDirectoryExists($directory);
    config(['ai.fixtures.gold_dir' => $directory]);

    return $directory;
}

/** @return array<string, array{items: int, fields: array<string, array{filled: int, completeness: float}>}> */
function requiredFieldsGoldTree(): array
{
    $fields = ['source_position_number', 'code', 'name', 'unit', 'quantity'];
    $tree = [];
    $paths = glob(resource_path('corpus/estimates/gold/*.gold.json')) ?: [];
    sort($paths);

    foreach ($paths as $path) {
        $gold = json_decode((string) file_get_contents($path), associative: true, flags: JSON_THROW_ON_ERROR);

        foreach ((array) ($gold['estimates'] ?? []) as $estimate) {
            $type = $estimate['passport']['type'] ?? 'unspecified';

            foreach ((array) ($estimate['rows'] ?? []) as $row) {
                if (($row['row_type'] ?? null) !== 'item') {
                    continue;
                }

                $tree[$type] ??= ['items' => 0, 'fields' => array_fill_keys($fields, ['filled' => 0])];
                $tree[$type]['items']++;

                foreach ($fields as $field) {
                    if (is_string($row[$field] ?? null) && trim($row[$field]) !== '') {
                        $tree[$type]['fields'][$field]['filled']++;
                    }
                }
            }
        }
    }

    foreach ($tree as &$branch) {
        foreach ($branch['fields'] as &$field) {
            $field['completeness'] = $field['filled'] / $branch['items'];
        }
    }

    return $tree;
}

test('ревизия gold-корпуса печатает машинное дерево заполненности', function (): void {
    $directory = requiredFieldsAuditGoldDirectory();

    try {
        file_put_contents("{$directory}/EST-XLSX-AUDIT-001.gold.json", json_encode([
            'estimates' => [[
                'passport' => ['type' => 'act'],
                'rows' => [
                    ['row_type' => 'section_header'],
                    [
                        'row_type' => 'item',
                        'source_position_number' => '1',
                        'code' => '',
                        'name' => 'Позиция',
                        'unit' => 'м2',
                        'quantity' => '2',
                    ],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->artisan('estimate:fields:audit', ['--source' => 'gold', '--json' => true])
            ->expectsOutputToContain('"source": "gold"')
            ->assertExitCode(0);
    } finally {
        File::deleteDirectory($directory);
    }
});

test('ревизия database читает позиции без записи в БД', function (): void {
    $estimate = Estimate::factory()->create(['passport' => ['type' => 'local_estimate']]);
    Item::factory()->for($estimate)->create([
        'source_position_number' => '1',
        'code' => null,
        'name' => 'Позиция',
        'unit' => 'м3',
        'quantity' => '2.000000',
    ]);

    $this->artisan('estimate:fields:audit', ['--source' => 'database', '--json' => true])
        ->expectsOutputToContain('"source": "database"')
        ->assertExitCode(0);

    expect(Item::query()->count())->toBe(1);
});

test('ревизия отклоняет неизвестный источник', function (): void {
    $this->artisan('estimate:fields:audit', ['--source' => 'unknown'])
        ->expectsOutput('Источник должен быть gold или database.')
        ->assertExitCode(1);
});

test('исходные 214 позиций gold-корпуса не опускаются ниже замера от 2026-08-08', function (): void {
    $artifact = json_decode((string) file_get_contents(base_path('tests/Fixtures/ProcessCore/historical/gold-fields-audit.json')), associative: true, flags: JSON_THROW_ON_ERROR);
    // Состав корпуса на момент замера. Позже добавлены документы со своими пропусками.
    $codes = ['EST-GSFX-LSR-001', 'EST-XLS-KS2-001', 'EST-XLSX-KS2-001', 'EST-XLSX-KS2-003', 'EST-XLSX-LSR-001', 'EST-XLSX-VOR-001'];
    $directory = requiredFieldsAuditGoldDirectory();
    try {
        foreach ($codes as $code) {
            File::copy(resource_path("corpus/estimates/gold/{$code}.gold.json"), "{$directory}/{$code}.gold.json");
        }
        $actualTree = app(EstimateFieldsAuditor::class)->audit('gold')['tree'];
    } finally {
        File::deleteDirectory($directory);
    }

    expect($artifact['command'])->toBe('docker compose exec app php artisan estimate:fields:audit --source=gold --json')
        ->and($artifact['measured_at'])->toBe('2026-08-08');

    foreach ($artifact['tree'] as $type => $branch) {
        expect($actualTree[$type]['items'])->toBe($branch['items']);
        foreach ($branch['fields'] as $field => $metrics) {
            expect($actualTree[$type]['fields'][$field]['completeness'])
                ->toBeGreaterThanOrEqual($metrics['completeness']);
        }
    }
});

test('аудит учитывает все новые эталоны и реальные пропуски количества', function (): void {
    config(['ai.fixtures.gold_dir' => resource_path('corpus/estimates/gold')]);
    $tree = app(EstimateFieldsAuditor::class)->audit('gold')['tree'];
    $expected = requiredFieldsGoldTree();

    expect($tree)->toHaveCount(count($expected));
    foreach ($expected as $type => $branch) {
        expect($tree[$type]['items'])->toBe($branch['items']);
        foreach ($branch['fields'] as $field => $metrics) {
            expect($tree[$type]['fields'][$field]['filled'])->toBe($metrics['filled'])
                ->and($tree[$type]['fields'][$field]['completeness'])->toBe(round($metrics['completeness'], 6));
        }
    }

    // EST-GSFX-LSR-002, позиции 63 и 66, не содержат quantity.
    $unspecified = $tree['unspecified'];
    expect($unspecified['items'] - $unspecified['fields']['quantity']['filled'])->toBe(2);
});
