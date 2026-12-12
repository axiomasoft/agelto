<?php

declare(strict_types=1);

use App\Console\Commands\Procurement\Analyzers\Estimate\EvalRunCommand;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalSplitPlanner;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * `estimate:eval:run`: dry-run/пустой путь без единого LLM-вызова и планирование split tune/holdout.
 */
function evalRunFixturePath(): string
{
    return base_path('tests/Fixtures/Documents/sample-multi-page.pdf');
}

function seedEvalRunDocumentVersion(Document $document, string $salt = ''): DocumentVersion
{
    $content = file_get_contents(evalRunFixturePath()).$salt;
    $hash = hash('sha256', $content);
    $storagePath = "documents/{$hash}";

    Storage::disk('s3')->put($storagePath, $content);

    return DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'content_hash' => $hash,
        'size_bytes' => strlen($content),
        'filename' => 'estimate.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => $storagePath,
        'downloaded_at' => now(),
    ]);
}

/**
 * Заводит эталон (реестр `prc_ai_fixtures`) + пример датасета extraction, привязанный к нему через
 * `fixture_id` ( — фильтр `--split` резолвит подвыборку по коду ЭТОГО эталона).
 */
function evalRunSeedFixtureExample(string $code, string $form = 'KS2', string $sourceFormat = 'xlsx', GoldSource $goldSource = GoldSource::Deterministic): DatasetExample
{
    $fixture = Fixture::factory()->create([
        'code' => $code,
        'source_format' => $sourceFormat,
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => $form,
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => $goldSource->value,
        ],
    ]);

    $document = Document::factory()->create(['procurement_id' => null]);
    $documentVersion = seedEvalRunDocumentVersion($document, $code);

    return DatasetExample::factory()->create([
        'document_version_id' => $documentVersion->id,
        'fixture_id' => $fixture->id,
        'task' => 'extraction',
        'gold' => evalRunGold(),
    ]);
}

/**
 * Файл разбиения `estimates/eval-splits.json` в ИЗОЛИРОВАННОМ временном пути (config-override,
 * ) — тесты не трогают committed-файл корпуса.
 *
 * @param  list<string>  $holdout
 * @param  list<string>  $tune
 */
function evalRunWriteSplitsFile(array $holdout, array $tune = []): void
{
    $path = storage_path('framework/testing/eval-splits-'.uniqid().'.json');

    file_put_contents($path, json_encode([
        'generated_at' => '2026-07-28T00:00:00+00:00',
        'rule' => 'test-fixture',
        'holdout' => $holdout,
        'tune' => $tune,
    ], JSON_UNESCAPED_UNICODE));

    config(['ai.fixtures.splits_path' => $path]);
}

/**
 * @return array<string, mixed>
 */
function evalRunGold(): array
{
    return [
        'estimates' => [
            [
                'estimate_number' => '1',
                'rows' => [
                    [
                        'row_index' => 1,
                        'row_type' => 'item',
                        'name' => 'Позиция 1',
                        'code' => null,
                        'unit' => null,
                        'quantity' => null,
                        'total_price' => null,
                    ],
                ],
            ],
        ],
    ];
}

test('пустой датасет без --dry-run фиксирует insufficient_data и завершается ненулевым кодом без LLM-вызова', function () {
    $this->artisan('estimate:eval:run', ['--task' => 'extraction'])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1);

    $run = EvalRun::query()->firstOrFail();

    expect($run->provider)->toBe('none')
        ->and($run->model)->toBe('none')
        ->and($run->ci_status)->toBe('insufficient_data')
        ->and($run->metrics?->get('insufficient_data'))->toBeTrue();
});

test('--dry-run пропускает реальные LLM-вызовы даже с непустым датасетом, фиксирует dry_run и возвращает код 1', function () {
    // Ни один провайдер не заведён — `--dry-run` прерывает команду ДО обращения к LLM-инфраструктуре.
    DatasetExample::factory()->create(['task' => 'extraction']);

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--dry-run' => true])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1)
        ->and(EvalRun::query()->firstOrFail()->provider)->toBe('dry-run')
        ->and(EvalRun::query()->firstOrFail()->ci_status)->toBe('dry_run')
        ->and(EvalResult::query()->count())->toBe(0);
});

test('--split=tune берёт коды датасета, которых НЕТ в holdout, включая код, отсутствующий в ключе tune файла', function () {
    Storage::fake('s3');

    // Ключ `tune` файла называет только один код — второй tune-код появился в датасете уже ПОСЛЕ
    // генерации файла и в ключе `tune` не значится, но обязан попасть в `--split=tune` по семантике
    // дополнения, а не по буквальному списку.
    evalRunWriteSplitsFile(holdout: ['EST-XLSX-HOLD-002'], tune: ['EST-XLSX-TUNE-002']);

    evalRunSeedFixtureExample('EST-XLSX-HOLD-002');
    evalRunSeedFixtureExample('EST-XLSX-TUNE-002');
    evalRunSeedFixtureExample('EST-XLSX-EXTRA-002');

    $planner = app(EvalSplitPlanner::class);
    $examples = app(DatasetExampleReadRepository::class)->forTask('extraction', 'tune', $planner->loadHoldoutCodes(), null);
    $processedCodes = $examples->map(fn ($example) => $example->fixture?->code)->sort()->values()->all();
    expect($processedCodes)->toBe(['EST-XLSX-EXTRA-002', 'EST-XLSX-TUNE-002']);

});

test('--write-splits: единственный носитель формата уходит в tune, следующий кандидат — в holdout (инвариант source_format)', function () {
    evalRunWriteSplitsFile(holdout: [], tune: []); // задаёт временный splits_path для этого теста

    Fixture::factory()->create([
        'code' => 'EST-GSFX-AAA-001',
        'source_format' => 'gsfx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'AAA',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);
    Fixture::factory()->create([
        'code' => 'EST-XLSX-AAA-002',
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'AAA',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);
    Fixture::factory()->create([
        'code' => 'EST-XLSX-BBB-001',
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'BBB',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);

    $this->artisan('estimate:eval:run', ['--write-splits' => true])->assertExitCode(0);

    $written = json_decode((string) file_get_contents((string) config('ai.fixtures.splits_path')), associative: true);

    expect($written['holdout'])->toBe(['EST-XLSX-AAA-002'])
        ->and($written['tune'])->toBe(['EST-GSFX-AAA-001', 'EST-XLSX-BBB-001']);
});

test('--queue даёт distinct pending exit code при асинхронной постановке, код 1 при --gate и 0 только при sync pass', function () {
    Queue::fake();

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true])
        ->expectsOutputToContain('pending')
        ->assertExitCode(EvalRunCommand::EXIT_PENDING);

    $queued = EvalRun::query()->latest('id')->firstOrFail();
    expect($queued->ci_status)->toBe('queued')
        ->and($queued->finished_at)->toBeNull();
    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->runId === $queued->id);

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true, '--gate' => true])
        ->expectsOutputToContain('режим --gate требует завершённого pass-вердикта')
        ->assertExitCode(1);
});

test('--queue на sync-очереди возвращает 1 при провале и 0 только при pass', function () {
    config(['queue.default' => 'sync']);

    // Пустой датасет -> insufficient_data != pass -> exit code 1.
    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true])
        ->assertExitCode(1);

    $syncFailed = EvalRun::query()->latest('id')->firstOrFail();
    expect($syncFailed->ci_status)->toBe('insufficient_data')
        ->and($syncFailed->finished_at)->not->toBeNull();
});
