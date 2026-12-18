<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Filament\Pages\CleanupPage;
use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Auth\Access\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Packman\Filament\Contracts\FilamentSurfaceGate;

final class CleanupProbe implements CleanupHandler
{
    public function run(CleanupContext $context): CleanupResult
    {
        return new CleanupResult($context->ttlHours, $context->dryRun ? 0 : $context->limit);
    }
}

final class CleanupFailure implements CleanupHandler
{
    public function run(CleanupContext $context): CleanupResult
    {
        throw new RuntimeException('private payload');
    }
}

beforeEach(function (): void {
    config(['database.connections.cleanup_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
    config(['documents.temporary_directory' => config('testing.temp_root').'/cleanup_'.bin2hex(random_bytes(6))]);
    DB::setDefaultConnection('cleanup_test');
    (require database_path('migrations/2026_08_09_099999_create_prc_settings_table.php'))->up();
    (require database_path('migrations/2026_12_18_100000_create_cleanup_history.php'))->up();

    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant(new DateTimeImmutable('2026-12-18T10:00:00Z')));
    $clock->allows('monotonicNs')->andReturn(100);
    app()->instance(ProcessClock::class, $clock);

    $handlers = config('cleanup.handlers');
    $handlers['test.probe'] = ['class' => CleanupProbe::class] + $handlers['process.outbox'];
    $handlers['test.failure'] = ['class' => CleanupFailure::class] + $handlers['process.outbox'];
    config(['cleanup.handlers' => $handlers]);
});

test('реестр разрешает все адаптеры через контейнер', function (): void {
    $registry = app(CleanupRegistry::class);
    foreach (array_keys($registry->all()) as $key) {
        expect($registry->resolve($key))->toBeInstanceOf(CleanupHandler::class);
    }
});

test('Spatie сохраняет политику одного обработчика, режим и лимит работают без повторного запуска приложения', function (string $mode, int $ttl, int $expected): void {
    $policies = app(CleanupPolicyRepository::class);
    $pipeline = app(CleanupPipeline::class);
    $defaults = $policies->get('test.probe');
    expect($defaults->hours())->toBe(168);
    $policies->save('test.probe', CleanupPolicy::from([
        'retention_mode' => $mode, 'ttl_hours' => $ttl, 'batch_limit' => 3,
    ] + $defaults->toArray()));
    expect(DB::table('prc_settings')->where('group', 'cleanup')->where('name', 'test.probe')->count())->toBe(1)
        ->and($policies->get('process.outbox')->hours())->toBe(168);
    $result = $pipeline->run(['test.probe'], dryRun: false, due: true, limit: 6)['test.probe'];
    expect($result->eligible)->toBe($expected)->and($result->deleted)->toBe(3)
        ->and($pipeline->run(['test.probe'], dryRun: false, due: true)['test.probe']->reason)->toBe('not_due')
        ->and(DB::table('cleanup_runs')->count())->toBe(1);
})->with([['ttl', 12, 12], ['ttl', 0, 0], ['immediate', 12, 0]]);

test('отключение и блокировка не допускают запуска', function (): void {
    $policies = app(CleanupPolicyRepository::class);
    $pipeline = app(CleanupPipeline::class);
    foreach ([['enabled' => false], ['retention_mode' => 'disabled']] as $override) {
        $policies->save('test.probe', CleanupPolicy::from($override + ['enabled' => true] + $policies->get('test.probe')->toArray()));
        expect($pipeline->run(['test.probe'], dryRun: false)['test.probe']->reason)->toBe('disabled');
    }
    Cache::lock('cleanup.pipeline', 5)->get(function () use ($pipeline): void {
        expect($pipeline->run(['test.failure'], dryRun: false)['test.failure']->reason)->toBe('busy');
    });
    expect(DB::table('cleanup_runs')->count())->toBe(0);
});

test('ошибка изолирована, история содержит обе попытки и только класс исключения', function (): void {
    $this->artisan('cleanup:run --handler=test.failure --handler=test.probe --apply --limit=2')->assertFailed();
    $rows = app(CleanupHistory::class)->recent();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->deleted)->toBe(2)
        ->and($rows[0]->status)->toBe('success')
        ->and($rows[1]->reason)->toBe(RuntimeException::class)
        ->and($rows[1]->run_status)->toBe('failed');
});

test('dry-run по умолчанию не меняет файлы и историю, применение ограничено размером партии', function (): void {
    $first = PipelineTemporaryFile::create('cleanup_', 'tmp');
    $second = PipelineTemporaryFile::create('cleanup_', 'tmp');
    touch($first, 1);
    touch($second, 1);
    $this->artisan('cleanup:run --handler=documents.temporary --limit=1')->expectsOutputToContain('eligible=1 deleted=0')->assertSuccessful();
    expect(is_file($first))->toBeTrue()->and(is_file($second))->toBeTrue()
        ->and(DB::table('cleanup_runs')->count())->toBe(0);
    $this->artisan('cleanup:run --handler=documents.temporary --limit=1 --apply')->assertSuccessful();
    expect((int) is_file($first) + (int) is_file($second))->toBe(1);
});

test('ошибочные параметры отклоняются до выполнения', function (): void {
    $this->artisan('cleanup:run --dry-run --apply')->assertExitCode(2);
    $this->artisan('cleanup:run --handler=missing --apply')->assertExitCode(2);
    $this->artisan('cleanup:run --limit=0')->assertExitCode(2);
    expect(fn () => CleanupPolicy::from(['interval_minutes' => 0] + app(CleanupPolicyRepository::class)->get('test.probe')->toArray()))
        ->toThrow(ValidationException::class);
});

test('неизвестный класс адаптера изолирован, некорректная политика не подменяется дефолтами', function (): void {
    $handlers = config('cleanup.handlers');
    $handlers['bad.class'] = ['class' => 'MissingHandler'] + $handlers['test.probe'];
    config(['cleanup.handlers' => $handlers]);
    DB::table('prc_settings')->insert(['group' => 'cleanup', 'name' => 'test.failure', 'payload' => '{"batch_limit":-1}']);

    $results = app(CleanupPipeline::class)->run(['bad.class', 'test.failure', 'test.probe'], dryRun: false);
    expect($results['bad.class']->reason)->toBe(InvalidArgumentException::class)
        ->and($results['test.failure']->reason)->toBe(ValidationException::class)
        ->and($results['test.probe']->status())->toBe('success');
});

test('просроченная история удаляется каскадно, предпросмотр не запускает её очистку', function (): void {
    $pipeline = app(CleanupPipeline::class);
    $pipeline->run(['test.probe'], dryRun: false);
    DB::table('cleanup_runs')->update(['started_at' => '2025-01-01']);
    $pipeline->run(['test.probe']);
    expect(DB::table('cleanup_runs')->count())->toBe(1);
    $pipeline->run(['test.probe'], dryRun: false);
    expect(DB::table('cleanup_runs')->count())->toBe(1)
        ->and(DB::table('cleanup_handler_runs')->count())->toBe(1);
});

test('пакетные адаптеры без предпросмотра пропускают вызов, дрейф выключен до выбора оператора', function (): void {
    $results = app(CleanupPipeline::class)->run(['llm.caches', 'proxyma.retention', 'analysis.drift']);
    expect($results['llm.caches']->reason)->toBe('preview_unavailable')
        ->and($results['proxyma.retention']->reason)->toBe('preview_unavailable')
        ->and($results['analysis.drift']->reason)->toBe('disabled');
});

test('защитный интервал и TTL обработчика применяются к файлам, активный каталог сохраняется', function (): void {
    $policies = app(CleanupPolicyRepository::class);
    $key = 'documents.temporary';
    $file = PipelineTemporaryFile::create('age_', 'tmp');
    $workspace = PipelineTemporaryFile::createDirectory('active_');
    file_put_contents($workspace.'/worker.stopped', '{"stopped":false}');
    $now = app(ProcessClock::class)->dbNow()->value->getTimestamp();
    touch($file, $now - 7200);
    touch($workspace, 1);
    $pipeline = app(CleanupPipeline::class);
    expect($pipeline->run([$key], dryRun: false)[$key]->deleted)->toBe(0);
    $policies->save($key, CleanupPolicy::from(['ttl_hours' => 0] + $policies->get($key)->toArray()));
    expect($pipeline->run([$key], dryRun: false)[$key]->deleted)->toBe(1)
        ->and(is_file($file))->toBeFalse()
        ->and(is_dir($workspace))->toBeTrue();
});

test('периодические чистильщики имеют одно расписание', function (): void {
    $events = collect(app(Schedule::class)->events());
    $cleanup = $events->sole(fn ($event) => str_contains($event->command ?? '', 'cleanup:run --due --apply'));
    expect($cleanup->expression)->toBe('* * * * *')
        ->and($cleanup->onOneServer)->toBeTrue()
        ->and($cleanup->withoutOverlapping)->toBeTrue();
    foreach (['process:retention', 'documents:purge-temp', 'documents:blobs:gc', 'documents:representations:gc', 'proxyma:prune', 'ai:caches prune'] as $old) {
        expect($events->contains(fn ($event): bool => str_contains($event->command ?? '', $old)))->toBeFalse();
    }
});

test('форма Filament отображает историю и сохраняет проверенную политику', function (): void {
    $gate = Mockery::mock(FilamentSurfaceGate::class);
    $gate->allows('authorizePage')->andReturn(Response::allow());
    app()->instance(FilamentSurfaceGate::class, $gate);

    app(CleanupPipeline::class)->run(['test.probe'], dryRun: false);
    Livewire\Livewire::test(CleanupPage::class)
        ->assertSee('Последние запуски')->assertSee('Готово')
        ->call('edit', 'process.outbox')
        ->set('data.batch_limit', 0)->call('save')->assertHasErrors(['data.batch_limit'])
        ->set('data.batch_limit', 42)->call('save')->assertHasNoErrors();

    expect(app(CleanupPolicyRepository::class)->get('process.outbox')->batch_limit)->toBe(42);
});
