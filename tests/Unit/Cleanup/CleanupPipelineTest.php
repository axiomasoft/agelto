<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Filament\Pages\CleanupPage;
use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Cleanup\CleanupSignals;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Cleanup\CleanupResult;
use App\Services\Cleanup\Handlers\ProxymaRetention;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Auth\Access\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;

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

test('срок documents.blobs зависит от режима хранения и явного переопределения', function (): void {
    $policies = app(CleanupPolicyRepository::class);
    config(['documents.retention.policy' => 'combined', 'documents.retention.after_analysis_hours' => 1]);
    expect($policies->get('documents.blobs', [])->hours())->toBe(0)
        ->and($policies->get('documents.blobs', ['documents.blobs' => ['ttl_hours' => 12]])->hours())->toBe(12);

    config(['documents.retention.policy' => 'after_analysis']);
    expect($policies->get('documents.blobs', [])->hours())->toBe(1);
});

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

test('общая группа имеет одно расписание без старых команд', function (): void {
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

test('outbox получает собственную минутную строку расписания, лимит и блокировку', function (): void {
    $policy = app(CleanupPolicyRepository::class)->get('process.outbox');
    expect([$policy->hours(), $policy->interval_minutes, $policy->batch_limit])->toBe([168, 1, 500]);

    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'cleanup:run'));
    expect($events)->toHaveCount(2);
    foreach ($events as $event) {
        expect($event->expression)->toBe('* * * * *')
            ->and($event->expiresAt)->toBe(3)
            ->and($event->onOneServer && $event->withoutOverlapping && $event->runInBackground)->toBeTrue();
    }
    expect($events->first()->command)->toContain('--handler=process.outbox')
        ->and($events->last()->command)->toContain('--except-outbox');

    $handlers = config('cleanup.handlers');
    $handlers['process.outbox']['class'] = CleanupProbe::class;
    config(['cleanup.handlers' => array_intersect_key($handlers, array_flip(['process.outbox', 'test.probe']))]);
    $pipeline = app(CleanupPipeline::class);
    Cache::lock('cleanup.pipeline', 180)->get(function () use ($pipeline): void {
        $results = $pipeline->run(dryRun: false);
        expect($results['process.outbox']->deleted)->toBe(500)->and($results['test.probe']->reason)->toBe('busy');
    });
    Cache::lock('cleanup.pipeline.process.outbox', 180)->get(function () use ($pipeline): void {
        $results = $pipeline->run(dryRun: false);
        expect($results['process.outbox']->reason)->toBe('busy')->and($results['test.probe']->status())->toBe('success');
    });
    $this->artisan('cleanup:run --due --apply --except-outbox')->doesntExpectOutputToContain('process.outbox')->assertSuccessful();
    $this->artisan('cleanup:run --handler=process.outbox --except-outbox')->assertExitCode(2);
});

test('потерянный токен и истекший бюджет запрещают следующую порцию', function (): void {
    $clock = app(ProcessClock::class);
    $lock = Cache::lock('cleanup.pipeline', 180);
    $lock->get();
    $budget = new CleanupBudget($clock, 50, $lock);
    expect($budget->stopReason())->toBeNull();
    $lock->release();
    $successor = Cache::lock('cleanup.pipeline', 180);
    $successor->get();
    expect($budget->stopReason())->toBe('busy');
    $lock->release();
    expect(Cache::lock('cleanup.pipeline', 180)->get())->toBeFalse();
    $successor->release();

    config(['cleanup.budget_seconds' => 0]);
    $results = app(CleanupPipeline::class)->run(['test.probe'], dryRun: false);
    expect($results['test.probe']->reason)->toBe('partial_budget')
        ->and(DB::table('cleanup_runs')->count())->toBe(0);
});

test('dry-run Proxyma проверяет право, восстанавливает внешнюю область и отклоняет транзакцию', function (): void {
    $maintenance = app(ProxymaMaintenanceContext::class);
    $handler = app(ProxymaRetention::class);
    $context = new CleanupContext(new DateTimeImmutable, 720, 32, true);
    expect($handler->run($context)->reason)->toBe('preview_unavailable')
        ->and($maintenance->context())->toBeNull();
    $maintenance->run($maintenance::RECONCILE, function () use ($maintenance, $handler, $context): void {
        expect(fn () => $handler->run($context))->toThrow(AuthorizationDenied::class)
            ->and($maintenance->isActive($maintenance::RECONCILE))->toBeTrue();
    });
    DB::transaction(function () use ($handler, $context, $maintenance): void {
        expect(fn () => $handler->run($context))->toThrow(DomainException::class)
            ->and($maintenance->context())->toBeNull();
    });
    $maintenance->run($maintenance::PRUNE, function () use ($maintenance): void {
        expect(fn () => $maintenance->run($maintenance::RECONCILE, fn () => null))->toThrow(AuthorizationDenied::class);
        expect(fn () => $maintenance->run($maintenance::PRUNE, fn () => throw new LogicException))->toThrow(LogicException::class);
        expect($maintenance->isActive($maintenance::PRUNE))->toBeTrue();
    });
    expect($maintenance->context())->toBeNull();
    $mode = Mockery::mock(MaintenanceMode::class);
    $mode->expects('active')->andReturnTrue();
    app()->instance(MaintenanceMode::class, $mode);
    expect($handler->run($context)->reason)->toBe('maintenance')->and($maintenance->context())->toBeNull();
});

test('одиннадцать отказов Proxyma не скрываются успехом соседнего обработчика', function (): void {
    $maintenance = app(ProxymaMaintenanceContext::class);
    $pipeline = app(CleanupPipeline::class);
    $signals = app(CleanupSignals::class);
    $key = 'proxyma.retention';
    $policy = app(CleanupPolicyRepository::class)->get($key);
    $now = app(ProcessClock::class)->dbNow()->value->getTimestamp();
    for ($i = 0; $i < 11; $i++) {
        $results = $maintenance->run($maintenance::RECONCILE, fn () => $pipeline->run([$key, 'test.probe'], dryRun: false));
        expect($results[$key]->reason)->toBe('denied')->and($results['test.probe']->status())->toBe('success')
            ->and($maintenance->context())->toBeNull();
    }
    $signal = $signals->read($key, $policy, $now + 15000);
    expect($signal['state'])->toBe('denied')->and($signal['alarm'])->toBeTrue()
        ->and($signal['last_success'])->toBeNull()->and($signal['lag_seconds'])->toBe(14700);

    $handlers = config('cleanup.handlers');
    $handlers[$key]['class'] = CleanupProbe::class;
    config(['cleanup.handlers' => $handlers]);
    foreach ([true, false] as $expected) {
        $pipeline->run([$key], dryRun: false);
        expect($signals->read($key, $policy, $now)['alarm'])->toBe($expected);
    }
});

test('три полные порции отличаются от трёх ошибок и отставания после успеха', function (): void {
    $pipeline = app(CleanupPipeline::class);
    $signals = app(CleanupSignals::class);
    $policy = app(CleanupPolicyRepository::class)->get('test.probe');
    $now = app(ProcessClock::class)->dbNow()->value->getTimestamp();
    for ($i = 0; $i < 3; $i++) {
        $pipeline->run(['test.probe', 'test.failure'], dryRun: false);
    }
    expect($signals->read('test.failure', $policy, $now)['state'])->toBe('failing')
        ->and($signals->read('test.probe', $policy, $now + 241)['alarm'])->toBeTrue();
    $handlers = config('cleanup.handlers');
    $handlers['test.probe']['batch_limit'] = 168;
    config(['cleanup.handlers' => $handlers]);
    for ($i = 0; $i < 3; $i++) {
        $pipeline->run(['test.probe'], dryRun: false);
    }
    expect($signals->read('test.probe', $policy, $now)['state'])->toBe('saturated');
});

test('вложенная команда proxyma:prune и исключение внутри PRUNE не передают права заданию', function (): void {
    $maintenance = app(ProxymaMaintenanceContext::class);
    $maintenance->run($maintenance::PRUNE, function () use ($maintenance): void {
        // Некорректный limit проверяется после resolve, до SQL.
        $this->artisan('proxyma:prune --limit=0')->assertExitCode(2);
        expect($maintenance->isActive($maintenance::PRUNE))->toBeTrue();
        $job = new SyncJob(app(), '{"job":"cleanup-test","data":[]}', 'sync', 'default');
        expect(fn () => event(new JobProcessing('sync', $job)))
            ->toThrow(AuthorizationDenied::class);
    });
    expect($maintenance->context())->toBeNull();
    $this->artisan('proxyma:prune --limit=0')->assertExitCode(2);
    expect($maintenance->context())->toBeNull();
});

test('сбой SQL в реальном pruner оставляет только безопасный отпечаток и закрывает доступ', function (): void {
    $maintenance = app(ProxymaMaintenanceContext::class);
    $this->artisan('cleanup:run --handler=proxyma.retention --dry-run')->expectsOutputToContain('preview_unavailable')->assertSuccessful();
    expect($maintenance->context())->toBeNull();

    // Изолированный PDO позволяет пройти проверку outside transaction. Обрываем до выполнения SQL.
    $connection = app(ConnectionScope::class)->connection;
    $connection->setPdo(new PDO('sqlite::memory:'));
    $connection->beforeExecuting(static function (): never {
        throw new RuntimeException('private payload');
    });
    Log::spy();
    $results = app(CleanupPipeline::class)->run(['proxyma.retention', 'test.probe'], dryRun: false);
    expect($results['proxyma.retention']->reason)->toBe(RuntimeException::class)
        ->and($results['test.probe']->status())->toBe('success')
        ->and($maintenance->context())->toBeNull()
        ->and(fn () => app(RetentionPruner::class)->prune(TenantKey::system()))
        ->toThrow(AuthorizationDenied::class);
    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $data) => $message === 'cleanup.handler_failed'
            && $data['exception_class'] === RuntimeException::class
            && str_contains($data['frame'], 'ProxymaRetention.php')
            && strlen($data['fingerprint']) === 64
            && ! str_contains(json_encode($data), 'private payload'),
    );
});

test('проверка бюджета между объектами сохраняет число уже завершённых удалений', function (): void {
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('monotonicNs')->andReturn(0, 0, 1_000_000_000);
    $context = new CleanupContext(new DateTimeImmutable, 1, 10, false, new CleanupBudget($clock, 1));
    $result = $context->removeIndividually(10, fn () => 1);
    expect($result->deleted)->toBe(1)->and($result->reason)->toBe('partial_budget');
});

test('пропуск из-за чужого lock виден до успешной попытки и не меняет интервал', function (): void {
    $pipeline = app(CleanupPipeline::class);
    $signals = app(CleanupSignals::class);
    $key = 'test.probe';
    $policy = app(CleanupPolicyRepository::class)->get($key);
    $now = app(ProcessClock::class)->dbNow()->value->getTimestamp();
    Cache::lock('cleanup.pipeline', 180)->get(fn () => $pipeline->run([$key], dryRun: false, due: true));
    expect($signals->read($key, $policy, $now))->toMatchArray(['state' => 'busy', 'last_attempt' => null]);
    $pipeline->run([$key], dryRun: false, due: true);
    expect($signals->read($key, $policy, $now))->toMatchArray(['state' => 'ok', 'last_attempt' => $now]);
});
