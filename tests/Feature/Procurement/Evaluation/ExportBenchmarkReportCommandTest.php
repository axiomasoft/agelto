<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Support\ProcessCore\AiUiFixtures;

use function Pest\Laravel\artisan;

beforeEach(function (): void {
    $this->benchmarkDir = storage_path('framework/testing/benchmark-report-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->benchmarkDir);
});

afterEach(function (): void {
    File::deleteDirectory($this->benchmarkDir);
});

test('отчёт по бенчмарку агрегирует запуски анализа по документам и моделям', function (): void {
    [, $run] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');
    $versionId = (int) $run->document_version_id;
    $selection = $this->benchmarkDir.'/selection.json';
    File::put($selection, json_encode(['items' => [
        ['document_version_id' => $versionId, 'title' => 'Смета'],
        ['document_version_id' => $versionId, 'title' => 'Дубль'],
        ['document_version_id' => 'bad'],
        'not-an-item',
        ['document_version_id' => 987_654_321, 'title' => 'Без запусков'],
    ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    artisan('ai:benchmark:report', ['selection' => $selection])->assertSuccessful();
    $report = json_decode(File::get($this->benchmarkDir.'/summary.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($report['documents_count'])->toBe(2)->and($report['selection_path'])->toBe($selection)
        ->and($report['documents'])->toHaveCount(5);
    [$first, $second, $invalid, $plain, $empty] = $report['documents'];
    expect($first['runs'])->toHaveCount(1)->and($second['runs'])->toHaveCount(1)->and($first['title'])->toBe('Смета')
        ->and($invalid['runs'])->toBe([])->and($plain['runs'])->toBe([])->and($empty['runs'])->toBe([]);

    $entry = $first['runs'][0];
    expect($entry['analysis_run_id'])->toBe($run->id)->and($entry['input_mode'])->toBe($run->input_mode)
        ->and($entry['tokens'])->toHaveKeys(['prompt', 'cached', 'output', 'thinking', 'total'])
        ->and($entry['is_subscription'])->toBeBool()->and($entry['calls'])->toBeInt();

    expect($report['model_aggregates'])->toHaveCount(1);
    $aggregate = array_values($report['model_aggregates'])[0];
    expect($aggregate['runs'])->toBe(1)->and($aggregate['total_tokens'])->toBe($entry['tokens']['total'])
        ->and($aggregate['total_rows'])->toBe($entry['rows_extracted']);
});

test('отчёт пишется в явно заданный путь и допускает выборку без документов', function (): void {
    $selection = $this->benchmarkDir.'/selection.json';
    File::put($selection, json_encode(['items' => []], JSON_THROW_ON_ERROR));
    $out = $this->benchmarkDir.'/custom.json';

    artisan('ai:benchmark:report', ['selection' => $selection, '--out' => " {$out} "])
        ->expectsOutputToContain('0 documents, 0 models')->assertSuccessful();

    expect(json_decode(File::get($out), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['documents_count' => 0, 'documents' => []])
        ->and(is_file($this->benchmarkDir.'/summary.json'))->toBeFalse();
});

test('отчёт отклоняет отсутствующий и повреждённый файл выборки', function (): void {
    artisan('ai:benchmark:report', ['selection' => $this->benchmarkDir.'/missing.json'])
        ->expectsOutputToContain('Selection file not found')->assertFailed();

    $broken = $this->benchmarkDir.'/selection.json';
    File::put($broken, '{"items": "no"}');
    artisan('ai:benchmark:report', ['selection' => $broken])->expectsOutputToContain('Invalid selection.json format.')->assertFailed();

    File::put($broken, '{not json');
    artisan('ai:benchmark:report', ['selection' => $broken])->assertFailed();
});
